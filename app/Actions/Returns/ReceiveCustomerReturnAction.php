<?php

namespace App\Actions\Returns;

use App\Actions\Commissions\CreateReturnCommissionReversalsAction;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\WarehouseStatus;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\InventoryMovement;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CreditNoteNumberGenerator;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\InventoryBalanceLocker;
use App\Services\Returns\CreditNoteDrafter;
use App\Services\SalesOrderPaymentCalculator;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceiveCustomerReturnAction
{
    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly CreditNoteNumberGenerator $numbers,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly CreateReturnCommissionReversalsAction $commissionReversals,
        private readonly AuditLogger $audit,
        private readonly FinanceClosedPeriodGuard $periods,
        private readonly CreditNoteDrafter $creditNotes,
    ) {}

    public function execute(User $actor, CustomerReturn $customerReturn): CustomerReturn
    {
        app(SandboxContext::class)->assertSameEnvironment($customerReturn->sandbox_id);
        abort_unless($actor->active_organization_id === $customerReturn->organization_id && $actor->active_store_id === $customerReturn->store_id, 404);
        abort_unless($customerReturn->store()->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))->exists(), 404);
        abort_unless($actor->hasPermission($customerReturn->organization_id, 'sales_returns.receive'), 403);

        return DB::transaction(function () use ($actor, $customerReturn) {
            // The Sales Order is locked FIRST: reception serializes with invoice drafting and issuance (FC033-D01) and
            // with refunds of the same order. It is the first read of the transaction, so later reads see committed data.
            $order = SalesOrder::query()->where('organization_id', $customerReturn->organization_id)
                ->whereKey($customerReturn->sales_order_id)->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            $customerReturn = CustomerReturn::query()->where('organization_id', $customerReturn->organization_id)->where('store_id', $customerReturn->store_id)
                ->whereKey($customerReturn->id)->lockForUpdate()->with(['organization', 'store', 'warehouse', 'lines.productVariant', 'lines.warehouse', 'creditNotes.lines', 'creditNotes.invoice'])->firstOrFail();
            if ($customerReturn->status === 'received') {
                return $customerReturn;
            }
            if ($customerReturn->status !== 'draft') {
                throw ValidationException::withMessages(['return' => 'Seul un retour brouillon peut être réceptionné.']);
            }
            // An invoice issued after this return was opened (nothing was received yet, so that was legitimate) has no
            // credit note drafted for it: it is drafted here and issued below with the others.
            if ($this->creditNotes->draftMissing($actor, $customerReturn, $order) > 0) {
                $customerReturn->load(['creditNotes.lines', 'creditNotes.invoice']);
            }
            if ($customerReturn->creditNotes->isNotEmpty()) {
                abort_unless($actor->hasPermission($customerReturn->organization_id, 'credit_notes.issue'), 403);
            }
            if ($customerReturn->creditNotes->contains(fn (CreditNote $note) => $note->invoice?->status !== InvoiceStatus::Issued)) {
                throw ValidationException::withMessages([
                    'credit_note' => 'La facture ciblée par cet avoir n’est plus la version officielle courante. Annulez ce retour brouillon et recréez-le depuis la facture actuelle.',
                ]);
            }

            // F-03: the credit notes issued below are dated today (business date). Refuse BEFORE stock moves so a
            // closed month rejects the whole reception with no partial write (the transaction also rolls back).
            if ($customerReturn->creditNotes->isNotEmpty()) {
                $this->periods->assertOpen($customerReturn->organization, BusinessTime::today($customerReturn->organization), 'credit_note_date');
            }

            if ($customerReturn->disposition === 'restock') {
                // Non-stock items never move inventory. Lines recorded before per-line destinations use the header.
                // Balances are locked in (warehouse, variant) order so two receptions cannot deadlock each other.
                $stockLines = $customerReturn->lines->whereNotNull('product_variant_id')
                    ->sortBy(fn ($line) => sprintf('%020d-%020d', $line->warehouse_id ?? $customerReturn->warehouse_id, $line->product_variant_id));
                foreach ($stockLines as $line) {
                    $warehouse = $line->warehouse_id !== null ? $line->warehouse : $customerReturn->warehouse;
                    if (! $warehouse || (int) $warehouse->organization_id !== (int) $customerReturn->organization_id || $warehouse->status !== WarehouseStatus::Active) {
                        throw ValidationException::withMessages(['return' => __('returns.destination_inactive', ['product' => $line->product_name])]);
                    }
                    $balance = $this->balances->lock($customerReturn->organization, $warehouse, $line->productVariant);
                    $before = $balance->on_hand;
                    $after = Decimal::add($before, $line->quantity);
                    $movement = new InventoryMovement;
                    $movement->organization_id = $customerReturn->organization_id;
                    $movement->warehouse_id = $warehouse->getKey();
                    $movement->product_variant_id = $line->product_variant_id;
                    $movement->movement_type = InventoryMovementType::CustomerReturn;
                    $movement->quantity = $line->quantity;
                    $movement->quantity_before = $before;
                    $movement->quantity_after = $after;
                    $movement->reference_type = CustomerReturn::class;
                    $movement->reference_id = $customerReturn->id;
                    $movement->reference = $customerReturn->return_number;
                    $movement->reason = $customerReturn->reason;
                    $movement->metadata = ['customer_return_line_id' => $line->id, 'disposition' => 'restock'];
                    $movement->performed_by_user_id = $actor->id;
                    $movement->save();
                    $balance->on_hand = $after;
                    $balance->save();
                }
            }

            $customerReturn->status = 'received';
            $customerReturn->received_at = now();
            $customerReturn->received_by_user_id = $actor->id;
            $customerReturn->save();
            $this->commissionReversals->execute($actor, $customerReturn);
            $this->payments->recalculate($customerReturn->salesOrder);
            $this->audit->record('sales_return.received', $actor, $customerReturn->organization, $customerReturn->store, $customerReturn, oldValues: ['status' => 'draft'], newValues: ['status' => 'received', 'disposition' => $customerReturn->disposition, 'stock_reintroduced' => $customerReturn->disposition === 'restock']);

            foreach ($customerReturn->creditNotes as $note) {
                $this->issueCreditNote($actor, $note, $customerReturn);
            }

            return $customerReturn->fresh(['lines', 'creditNotes.lines', 'refunds']);
        }, 3);
    }

    private function issueCreditNote(User $actor, CreditNote $note, CustomerReturn $customerReturn): void
    {
        $note = CreditNote::query()->where('organization_id', $customerReturn->organization_id)->whereKey($note->id)->lockForUpdate()->with(['organization', 'invoice'])->firstOrFail();
        if ($note->status === 'issued') {
            return;
        }
        if ($note->status !== 'draft') {
            throw ValidationException::withMessages(['credit_note' => 'Seul un avoir brouillon peut être émis.']);
        }
        // Document date = business date of the organization; the sequence year below follows it (never the UTC year).
        $note->credit_note_date = BusinessTime::today($note->organization);
        $this->periods->assertOpen($note->organization, $note->credit_note_date, 'credit_note_date');
        $note->credit_note_number = $this->numbers->next($note->organization, (int) $note->credit_note_date->format('Y'));
        $note->status = 'issued';
        $note->issued_at = now();
        $note->issued_by_user_id = $actor->id;
        $note->save();
        $this->audit->record('credit_note.issued', $actor, $customerReturn->organization, $customerReturn->store, $note, newValues: [
            'credit_note_number' => $note->credit_note_number,
            'credit_note_date' => $note->credit_note_date->toDateString(),
            'invoice_id' => $note->invoice_id,
            'invoice_number' => $note->invoice->invoice_number,
            'invoice_version' => $note->invoice->version,
            'order_number' => $customerReturn->salesOrder->order_number,
            'return_number' => $customerReturn->return_number,
            'total_incl_tax' => $note->total_incl_tax,
        ]);
    }
}
