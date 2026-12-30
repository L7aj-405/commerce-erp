<?php

namespace App\Actions\Sales;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\CustomerStatus;
use App\Enums\DeliveryNoteStatus;
use App\Enums\InvoiceStatus;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CustomerManager;
use App\Services\Finance\CustomerCreditGuard;
use App\Services\Sales\CustomerAssignmentEligibility;
use App\Services\SalesOrderPaymentCalculator;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ONE way a confirmed anonymous sales order receives its real customer, whether the operator
 * starts from the order or from an invoice draft.
 *
 * One transaction: the customer (created here when new), the order relationship and snapshot, every
 * draft invoice of the order, the empty recipient fields of its draft delivery notes and the audit
 * entry commit together or not at all. Amounts, lines, payments, stock, fulfilment, numbering and
 * issued documents are never written. Replaying the same operation changes nothing.
 */
class AssignSalesOrderCustomerAction
{
    use MatchesActorTenant;

    public const EVENT = 'sales_order.customer_assigned';

    public const SOURCE_ORDER = 'sales_order';

    public const SOURCE_INVOICE = 'invoice';

    public function __construct(
        private readonly CustomerAssignmentEligibility $eligibility,
        private readonly CustomerManager $customers,
        private readonly CustomerCreditGuard $credit,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{operation_id: string, reason: string, source: string, invoice_id?: ?int, customer_id?: ?int, customer?: ?array<string, mixed>}  $data
     *                                                                                                                                                      `customer` holds validated attributes for a NEW customer (CustomerManager shape).
     */
    public function execute(User $actor, SalesOrder $order, array $data): SalesOrder
    {
        $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;
        $attributes = $data['customer'] ?? null;
        if (($customerId === null) === ($attributes === null)) {
            throw ValidationException::withMessages(['customer_id' => 'Sélectionnez un client existant ou saisissez un nouveau client.']);
        }
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de la correction.']);
        }
        $this->authorize($actor, $order, [
            'sales_orders.view', 'sales_orders.assign_customer',
            $customerId !== null ? 'customers.view' : 'customers.create',
            ...($data['source'] === self::SOURCE_INVOICE ? ['invoices.update_draft'] : []),
        ]);

        return DB::transaction(function () use ($actor, $order, $data, $customerId, $attributes, $reason) {
            // ERP lock order (FIX-01): sales order -> customer credit terms -> invoices (by primary key) -> payments. It is the
            // order invoice issuance, order confirmation, POS additions, payment reversal / correction and settlement use;
            // the former terms -> invoices -> order sequence deadlocked against issuance (order -> invoice).
            $order = SalesOrder::query()->where('organization_id', $order->organization_id)->where('store_id', $order->store_id)
                ->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            // The customer lock comes BEFORE any consistent read (eager loads included): on MySQL REPEATABLE READ the first plain
            // read fixes the snapshot, and the credit exposure must include a concurrent assignment that held this lock.
            if ($customerId !== null) {
                $this->credit->lockCustomer($this->as($order, $customerId));
            }
            $order->load(['organization', 'store']);
            // Every invoice creator locks the order first, so no invoice of this order can appear while it is held: its ids are
            // read here and the rows locked by primary key. A locking scan by sales_order_id may run on invoice_org_id_unique
            // and next-key-lock the organization's other invoices (deadlock with another order's issuance, captured on MySQL).
            $invoiceIds = Invoice::query()->where('organization_id', $order->organization_id)->where('store_id', $order->store_id)
                ->where('sales_order_id', $order->getKey())->orderBy('id')->pluck('id');
            $invoices = Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();

            if ($order->customer_id !== null && $this->isReplay($order, $data['operation_id'], $customerId)) {
                return $order;
            }
            $blockers = $this->eligibility->blockers($order);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['order' => array_values($blockers)]);
            }

            if ($data['source'] === self::SOURCE_INVOICE
                && ! $invoices->contains(fn (Invoice $invoice) => $invoice->getKey() === (int) ($data['invoice_id'] ?? 0)
                    && $invoice->status === InvoiceStatus::Draft)) {
                throw ValidationException::withMessages(['invoice' => 'Cette facture n’est plus un brouillon de la commande.']);
            }
            $drafts = $invoices->filter(fn (Invoice $invoice) => $invoice->status === InvoiceStatus::Draft)->values();
            if ($drafts->isNotEmpty()) {
                abort_unless($actor->hasPermission($order->organization_id, 'invoices.update_draft'), 403);
            }

            $customer = $customerId !== null
                ? $this->existingCustomer($order, $customerId)
                : $this->customers->create($actor, $order->organization, $attributes);
            $this->assertCredit($actor, $order, $customer);

            $previousName = $order->customer_name;
            $order->customer_id = $customer->getKey();
            $order->customer_name = $customer->display_name;
            $order->customer_company = $customer->company_name;
            $order->customer_email = $customer->email;
            $order->customer_phone = $customer->phone;
            $order->customer_whatsapp_username = $customer->whatsapp_username;
            $order->save();

            $this->synchronizeInvoiceDrafts($drafts, $order, $customer);
            $noteIds = $this->completeDeliveryNoteDrafts($order, $customer);

            $this->audit->record(self::EVENT, $actor, $order->organization, $order->store, $order, oldValues: [
                'customer_id' => null, 'customer_name' => $previousName,
            ], newValues: [
                'order_number' => $order->order_number,
                'sales_order_id' => $order->getKey(),
                'customer_id' => $customer->getKey(),
                'customer_name' => $customer->display_name,
                'customer_created' => $customerId === null,
                'reason' => $reason,
                'source' => $data['source'],
                'source_invoice_id' => $data['source'] === self::SOURCE_INVOICE ? (int) $data['invoice_id'] : null,
                'invoice_ids' => $drafts->modelKeys(),
                'delivery_note_ids' => $noteIds,
                'operation_id' => $data['operation_id'],
            ]);

            return $order;
        }, 3);
    }

    /** @param list<string> $permissions */
    private function authorize(User $actor, SalesOrder $order, array $permissions): void
    {
        abort_unless((string) $order->sandbox_id === (string) app(SandboxContext::class)->id(), 404);
        $organization = $order->organization;
        $store = $order->store;
        abort_unless(
            $this->actorTenantMatches($actor, $organization, $store)
            && $organization->status === 'active'
            && $store->organization_id === $organization->getKey()
            && $store->status === 'active'
            && $store->memberships()->where('user_id', $actor->getKey())->exists()
            && collect($permissions)->every(fn (string $permission) => $actor->hasPermission($organization, $permission)),
            403,
        );
    }

    /**
     * A resubmission of an association that already happened: the same operation, or the same
     * existing customer. Anything else falls through to the "already identified" refusal.
     */
    private function isReplay(SalesOrder $order, string $operationId, ?int $customerId): bool
    {
        if ($customerId !== null) {
            return (int) $order->customer_id === $customerId;
        }

        return AuditLog::query()->where('organization_id', $order->organization_id)
            ->where('auditable_type', $order->getMorphClass())->where('auditable_id', $order->getKey())
            ->where('event', self::EVENT)->latest('id')->first()?->new_values['operation_id'] === $operationId;
    }

    private function existingCustomer(SalesOrder $order, int $customerId): Customer
    {
        $customer = Customer::query()->where('organization_id', $order->organization_id)->whereKey($customerId)->first();
        if (! $customer) {
            throw ValidationException::withMessages(['customer_id' => 'Client introuvable dans cette organisation.']);
        }
        if ($customer->status !== CustomerStatus::Active) {
            throw ValidationException::withMessages(['customer_id' => 'Seul un client actif peut être associé à une commande.']);
        }

        return $customer;
    }

    /**
     * An unpaid balance becomes this customer's exposure: the credit policy that guards order
     * confirmation applies to it (it is a no-op when enforcement is off or nothing is due).
     */
    private function assertCredit(User $actor, SalesOrder $order, Customer $customer): void
    {
        $due = $this->payments->remainingAmount($order);
        if (Decimal::compare($due, '0') <= 0) {
            return;
        }
        try {
            $this->credit->assertCanIncrease($actor, $this->as($order, $customer->getKey()), $due, 'customer_assignment');
        } catch (ValidationException) {
            throw ValidationException::withMessages(['customer_id' => "Association refusée par le contrôle de crédit : le solde restant dû de {$due} "
                .'dépasserait le plafond de ce client ou celui-ci est bloqué. Une dérogation de crédit est nécessaire.']);
        }
    }

    /** An in-memory view of the order carrying the future customer; never saved. */
    private function as(SalesOrder $order, int $customerId): SalesOrder
    {
        $view = clone $order;
        $view->customer_id = $customerId;

        return $view;
    }

    /** @param Collection<int, Invoice> $drafts */
    private function synchronizeInvoiceDrafts(Collection $drafts, SalesOrder $order, Customer $customer): void
    {
        foreach ($drafts as $invoice) {
            // Same mapping as CreateFullInvoiceFromSalesOrderAction.
            $invoice->customer_id = $customer->getKey();
            $invoice->customer_name = $order->customer_name;
            $invoice->customer_company = $order->customer_company;
            $invoice->customer_email = $order->customer_email;
            $invoice->customer_phone = $order->customer_phone;
            $invoice->customer_whatsapp_username = $order->customer_whatsapp_username;
            $invoice->customer_tax_identifier = $customer->tax_identifier;
            $invoice->billing_address = $customer->billing_address;
            $invoice->save();
        }
    }

    /**
     * Recipient fields are the operator's to edit: only the ones still empty are filled. Issued
     * delivery notes keep their snapshot.
     *
     * @return list<int>
     */
    private function completeDeliveryNoteDrafts(SalesOrder $order, Customer $customer): array
    {
        $changed = [];
        $notes = DeliveryNote::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())
            ->where('status', DeliveryNoteStatus::Draft->value)->orderBy('id')->lockForUpdate()->get();
        foreach ($notes as $note) {
            foreach ([
                'recipient_name' => $order->customer_name,
                'recipient_company' => $order->customer_company,
                'recipient_phone' => $order->customer_phone,
                'delivery_address' => $customer->billing_address,
            ] as $field => $value) {
                if (blank($note->{$field}) && filled($value)) {
                    $note->{$field} = $value;
                }
            }
            if ($note->isDirty()) {
                $note->save();
                $changed[] = $note->getKey();
            }
        }

        return $changed;
    }
}
