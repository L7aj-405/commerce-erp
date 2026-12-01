<?php

namespace App\Services\Payments;

use App\Enums\PaymentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

/**
 * Which payments can be corrected by reversal and replacement. The scope is deliberately narrow: a
 * posted collection of sales orders that nothing else has built upon.
 */
class PaymentCorrectionEligibility
{
    public function __construct(private readonly FinanceClosedPeriodGuard $periods) {}

    /**
     * Every reason that forbids the correction, empty when it is allowed. Inside a transaction the
     * closed-period reads take their shared lock.
     *
     * @return array<string, string> code => message shown to the operator
     */
    public function blockers(Payment $payment): array
    {
        if (app(SandboxContext::class)->isSandbox()) {
            return ['test_mode' => 'Mode Test : la correction de paiement est indisponible.'];
        }
        if ($payment->status !== PaymentStatus::Posted) {
            return ['status' => 'Seul un paiement comptabilisé peut être corrigé.'];
        }

        $organizationId = (int) $payment->organization_id;
        $id = $payment->getKey();
        $exists = fn (string $table, string $column = 'payment_id') => DB::table($table)
            ->where('organization_id', $organizationId)->where($column, $id)->exists();
        $blockers = [];

        if ($payment->customer_id !== null) {
            $blockers['customer_account'] = 'Ce règlement appartient à un compte client (avance ou règlement client) : sa correction n’est pas prise en charge ici.';
        }
        $orderIds = DB::table('payment_allocations')->where('organization_id', $organizationId)->where('payment_id', $id)->pluck('sales_order_id');
        if ($orderIds->isEmpty()) {
            $blockers['unallocated'] = 'Ce paiement n’est affecté à aucune commande.';
        } elseif (SalesOrder::query()->where('organization_id', $organizationId)->whereIn('id', $orderIds)
            ->where(fn ($query) => $query->where('status', '!=', SalesOrderStatus::Confirmed->value)->orWhere('store_id', '!=', $payment->store_id))->exists()) {
            $blockers['order'] = 'La commande liée n’est plus une commande confirmée de ce magasin (par exemple en correction ou annulée).';
        }
        if ($exists('payment_refunds')) {
            $blockers['refunded'] = 'Ce paiement a été remboursé : les deux mouvements financiers restent historiques.';
        }
        if ($exists('payment_allocation_releases') || $exists('customer_opening_balance_settlements')) {
            $blockers['allocation_history'] = 'L’affectation de ce paiement a été modifiée (retrait ou solde d’ouverture) : il doit être traité par la finance.';
        }
        if ($exists('customer_payment_instruments', 'cleared_payment_id')) {
            $blockers['instrument'] = 'Ce paiement provient de l’encaissement d’un chèque ou d’un effet : corrigez-le depuis le suivi des effets.';
        }
        if (DB::table('finance_expected_collection_matches as m')->join('payment_allocations as a', 'a.id', '=', 'm.payment_allocation_id')
            ->where('m.organization_id', $organizationId)->where('a.organization_id', $organizationId)->where('a.payment_id', $id)->exists()) {
            $blockers['reconciled'] = 'Ce paiement est rapproché d’un encaissement prévisionnel : retirez d’abord le rapprochement.';
        }

        $today = BusinessTime::today($payment->organization);
        foreach (array_unique([$payment->payment_date->toDateString(), $today]) as $date) {
            if ($this->periods->isClosed($organizationId, substr($date, 0, 7))) {
                $blockers['closed_period'] = 'La période du '.date('d/m/Y', strtotime($date)).' est clôturée : la correction est refusée. '
                    .'Le mois doit d’abord être réouvert dans « Situation fin de mois » (motif obligatoire, tracé).';
                break;
            }
        }

        return $blockers;
    }
}
