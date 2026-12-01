<?php

namespace App\Services\Sales;

use App\Enums\InvoiceStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Support\BusinessTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether an anonymous ("Client comptoir") sales order can safely receive its real customer.
 *
 * An anonymous order is one whose `customer_id` is NULL. Receivables, statements and refunds of an
 * order are attributed THROUGH that column, and invoices carry their own `customer_id`, so a first
 * identification is safe only while no official or customer-bound record exists. Payment and
 * fulfilment status are deliberately not blockers.
 */
class CustomerAssignmentEligibility
{
    public const NOT_CONFIRMED = 'not_confirmed';

    public const TEST_MODE = 'test_mode';

    public const ALREADY_IDENTIFIED = 'already_identified';

    public const OFFICIAL_INVOICE = 'official_invoice';

    public const CUSTOMER_RECORDS = 'customer_records';

    public const CLOSED_PERIOD = 'closed_period';

    public function __construct(private readonly FinanceClosedPeriodGuard $periods) {}

    /**
     * Every reason that forbids the association, empty when it is allowed. Inside a transaction the
     * closed-period reads take their shared lock, so a concurrent month closing serializes.
     *
     * @return array<string, string> code => message shown to the operator
     */
    public function blockers(SalesOrder $order): array
    {
        $blockers = [];
        if ($order->sandbox_id !== null) {
            return [self::TEST_MODE => 'Mode Test : les clients ne sont pas isolés, l’association est indisponible.'];
        }
        if ($order->status !== SalesOrderStatus::Confirmed) {
            return [self::NOT_CONFIRMED => 'Seule une commande confirmée peut être associée à un client par cette action. Un brouillon se modifie directement.'];
        }
        if ($order->customer_id !== null) {
            return [self::ALREADY_IDENTIFIED => 'Cette commande est déjà associée à un client. Le remplacement d’un client identifié n’est pas pris en charge.'];
        }
        if ($this->hasOfficialInvoice($order)) {
            $blockers[self::OFFICIAL_INVOICE] = 'Une facture officielle a déjà été émise pour cette commande. Elle ne peut pas être modifiée. '
                .($order->fulfillment_status === SalesOrderFulfillmentStatus::Unfulfilled
                    ? 'La commande n’étant pas livrée, le client se renseigne par la correction commerciale de la commande (« Corriger la commande »), qui produit une nouvelle version de la facture.'
                    : 'La commande est livrée : aucune correction documentaire n’est prévue. Une décision comptable est nécessaire.');
        }
        if ($this->hasCustomerBoundRecords($order)) {
            $blockers[self::CUSTOMER_RECORDS] = 'Des écritures liées à un compte client (avance, échéancier, promesse, effet ou dérogation de crédit) '
                .'font déjà référence à cette commande. Elle doit être contrôlée par la finance.';
        }
        if (($month = $this->closedMonth($order)) !== null) {
            $blockers[self::CLOSED_PERIOD] = "La période {$month} est clôturée : la commande ou l’un de ses mouvements y est rattaché. "
                .'Réouvrez le mois dans « Situation fin de mois » avant d’associer le client.';
        }

        return $blockers;
    }

    /** Issued or superseded invoices are immutable fiscal documents (credit notes only exist on top of them). */
    public function hasOfficialInvoice(SalesOrder $order): bool
    {
        return Invoice::query()->withoutGlobalScopes()
            ->where('organization_id', $order->organization_id)
            ->where('sales_order_id', $order->getKey())
            ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::Superseded->value])
            ->exists();
    }

    private function hasCustomerBoundRecords(SalesOrder $order): bool
    {
        $organizationId = $order->organization_id;
        foreach (['payment_allocations', 'payment_allocation_releases'] as $table) {
            $advance = DB::table("{$table} as a")
                ->join('payments as p', 'p.id', '=', 'a.payment_id')
                ->where('a.organization_id', $organizationId)
                ->where('a.sales_order_id', $order->getKey())
                ->whereNotNull('p.customer_id')
                ->exists();
            if ($advance) {
                return true;
            }
        }
        foreach (['customer_payment_installments', 'customer_payment_promises', 'customer_payment_instruments', 'customer_credit_exceptions'] as $table) {
            if (DB::table($table)->where('organization_id', $organizationId)->where('sales_order_id', $order->getKey())->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Label of the first closed month holding the sale or one of its money / goods movements. */
    private function closedMonth(SalesOrder $order): ?string
    {
        $organizationId = (int) $order->organization_id;
        $dates = collect([$order->sale_date?->toDateString()]);
        $dates = $dates->merge(DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->where('a.organization_id', $organizationId)->where('a.sales_order_id', $order->getKey())->where('p.status', 'posted')
            ->pluck('p.payment_date'));
        $dates = $dates->merge(DB::table('payment_refunds')->where('organization_id', $organizationId)
            ->where('sales_order_id', $order->getKey())->where('status', 'posted')->pluck('refund_date'));
        $dates = $dates->merge(DB::table('customer_returns')->where('organization_id', $organizationId)
            ->where('sales_order_id', $order->getKey())->whereNotNull('received_at')->pluck('received_at')
            ->map(fn ($at) => BusinessTime::toLocal($order->organization, Carbon::parse((string) $at, 'UTC'))->toDateString()));

        $months = $dates->filter()->map(fn ($date) => substr((string) $date, 0, 7))->unique()->sort()->values();
        foreach ($months as $month) {
            if ($this->periods->isClosed($organizationId, $month)) {
                return Carbon::parse($month.'-01')->format('m/Y');
            }
        }

        return null;
    }
}
