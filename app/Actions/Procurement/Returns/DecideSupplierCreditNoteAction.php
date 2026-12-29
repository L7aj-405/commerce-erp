<?php

namespace App\Actions\Procurement\Returns;

use App\Actions\Procurement\Returns\Concerns\AuthorizesSupplierReturn;
use App\Enums\SupplierCreditNoteLineKind;
use App\Enums\SupplierCreditNoteStatus;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\SupplierCreditNoteLine;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\SupplierInvoices\SupplierInvoiceSettings;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-07 T03: approve or void a supplier credit note.
 *
 * Approve (supplier_credit_notes.approve; never the person who entered it when the supplier-invoice setting asks for a
 * distinct approver): return lines raise the credited quantity of their return line (≤ returned), price lines revalue
 * stock through the cost engine (D-C2), a foreign-currency note needs its exchange rate (P7-7). The credit then reduces
 * payables only through allocations (P7-4).
 * Void (supplier_credit_notes.manage): a draft, or an approved note with no active allocation (P7-6); credited quantities
 * go back and the price adjustments are compensated.
 *
 * Lock order: PO lines (ascending) → supplier-return lines → the credit note → supplier → cost states → allocations.
 */
class DecideSupplierCreditNoteAction
{
    use AuthorizesSupplierReturn;

    public function __construct(
        private readonly InventoryCostEngine $costs,
        private readonly SupplierInvoiceSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function approve(User $actor, SupplierCreditNote $note, ?int $rowVersion = null): SupplierCreditNote
    {
        $note->loadMissing(['organization', 'store']);
        $organization = $note->organization;
        $this->authorizeSupplierDocument($actor, $organization, $note->store, 'supplier_credit_notes.approve');
        // Approving a draft creates a new supplier credit: refused while supplier invoices are disabled (Block C closure).
        if (! app(SupplierInvoiceSettings::class)->enabledFor($organization)) {
            throw ValidationException::withMessages(['status' => 'Les factures fournisseurs sont désactivées : un avoir en brouillon ne peut pas être approuvé.']);
        }
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $note, $rowVersion) {
            [$returnLines] = $this->lockReferences($orgId, (int) $note->getKey());
            $note = SupplierCreditNote::query()->where('organization_id', $orgId)->whereKey($note->getKey())->with('store')->lockForUpdate()->firstOrFail();
            if ($note->status !== SupplierCreditNoteStatus::Draft) {
                throw ValidationException::withMessages(['credit_note' => 'Seul un brouillon peut être approuvé.']);
            }
            if ($rowVersion !== null && $rowVersion !== (int) $note->row_version) {
                throw ValidationException::withMessages(['credit_note' => 'L’avoir a été modifié entre-temps : rechargez la page.']);
            }
            if ($this->settings->requireDistinctApprover()
                && in_array((int) $actor->getKey(), [(int) $note->created_by_user_id, (int) $note->last_saved_by_user_id], true)) {
                throw ValidationException::withMessages(['credit_note' => 'L’approbation doit être faite par une personne différente de celle qui a saisi l’avoir.']);
            }
            if (strtoupper((string) $note->currency_code) !== InventoryCostEngine::baseCurrency()
                && ($note->exchange_rate === null || ValuationMath::cmp((string) $note->exchange_rate, '0') <= 0)) {
                throw ValidationException::withMessages(['exchange_rate' => 'Indiquez le taux de change de l’avoir avant de l’approuver.']);
            }
            if (Decimal::compare((string) $note->total_ttc, '0') <= 0) {
                throw ValidationException::withMessages(['credit_note' => 'Le montant de l’avoir doit être positif.']);
            }
            $supplier = Supplier::query()->where('organization_id', $orgId)->whereKey($note->supplier_id)->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active) {
                throw ValidationException::withMessages(['credit_note' => 'Le fournisseur est inactif : réactivez-le avant d’approuver cet avoir.']);
            }

            $lines = SupplierCreditNoteLine::query()->where('organization_id', $orgId)->where('supplier_credit_note_id', $note->getKey())->orderBy('position')->get();
            // A draft saved between the reference read and the note lock may name lines not locked above: start again.
            if ($lines->pluck('supplier_return_line_id')->filter()->contains(fn ($id) => ! $returnLines->has((int) $id))) {
                throw ValidationException::withMessages(['credit_note' => 'L’avoir a été modifié entre-temps : rechargez la page.']);
            }
            foreach ($lines->where('kind', SupplierCreditNoteLineKind::Return)->groupBy('supplier_return_line_id') as $returnLineId => $group) {
                /** @var SupplierReturnLine $returnLine */
                $returnLine = $returnLines->get((int) $returnLineId);
                $quantity = $group->reduce(fn (string $sum, SupplierCreditNoteLine $line) => Decimal::add($sum, (string) $line->quantity), '0');
                $open = Decimal::subtract((string) $returnLine->quantity, (string) $returnLine->credited_quantity);
                if (Decimal::compare($quantity, $open) > 0) {
                    $open = InventoryQuantity::normalize(Decimal::compare($open, '0') > 0 ? $open : '0');
                    throw ValidationException::withMessages(['credit_note' => "Ligne {$group->first()->position} : il ne reste que {$open} à créditer sur la ligne de retour (un autre avoir l’a déjà créditée)."]);
                }
                $returnLine->credited_quantity = Decimal::add((string) $returnLine->credited_quantity, $quantity);
                $returnLine->save();
            }

            $this->costs->lockStates($organization, $this->costs->variantsForCreditNote($note)); // level 11, ascending
            $entries = $this->costs->recordCreditNote($note, $actor);

            $note->status = SupplierCreditNoteStatus::Approved;
            $note->approved_at = now();
            $note->approved_by_user_id = $actor->getKey();
            $note->row_version = (int) $note->row_version + 1;
            $note->save();

            $this->audit->record('supplier_credit_note.approved', $actor, $organization, $note->store, $note,
                oldValues: ['status' => SupplierCreditNoteStatus::Draft->value],
                newValues: ['internal_number' => $note->internal_number, 'credit_note_number' => $note->credit_note_number, 'total_ttc' => (string) $note->total_ttc,
                    'currency_code' => $note->currency_code, 'exchange_rate' => $note->exchange_rate === null ? null : (string) $note->exchange_rate,
                    'valuation_entry_ids' => array_map(fn ($entry) => (int) $entry->getKey(), $entries)]);
            if ($entries !== []) {
                $this->audit->record('inventory_cost.revalued', $actor, $organization, $note->store, $note, newValues: [
                    'source' => 'supplier_credit_note', 'internal_number' => $note->internal_number,
                    'entries' => array_map(fn ($entry) => ['id' => (int) $entry->getKey(), 'product_variant_id' => (int) $entry->product_variant_id,
                        'value_delta' => (string) $entry->value_delta, 'expense_amount' => (string) $entry->expense_amount], $entries),
                ]);
            }

            return $note->refresh();
        });
    }

    public function void(User $actor, SupplierCreditNote $note, string $reason): SupplierCreditNote
    {
        $note->loadMissing(['organization', 'store']);
        $organization = $note->organization;
        $this->authorizeSupplierDocument($actor, $organization, $note->store, 'supplier_credit_notes.manage');
        $reason = trim(mb_substr($reason, 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de l’annulation.']);
        }
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $note, $reason) {
            [$returnLines] = $this->lockReferences($orgId, (int) $note->getKey());
            $note = SupplierCreditNote::query()->where('organization_id', $orgId)->whereKey($note->getKey())->with('store')->lockForUpdate()->firstOrFail();
            if ($note->status === SupplierCreditNoteStatus::Void) {
                throw ValidationException::withMessages(['credit_note' => 'Cet avoir est déjà annulé.']);
            }
            $wasApproved = $note->status === SupplierCreditNoteStatus::Approved;
            $entries = [];
            if ($wasApproved) {
                $this->costs->lockStates($organization, $this->costs->variantsForCreditNote($note));
                $allocated = DB::table('supplier_credit_allocations')->where('organization_id', $orgId)->where('supplier_credit_note_id', $note->getKey())
                    ->whereNull('reversed_at')->lockForUpdate()->exists();
                if ($allocated) {
                    throw ValidationException::withMessages(['credit_note' => 'Cet avoir est imputé sur des échéances : annulez d’abord ses imputations.']);
                }
                $lines = SupplierCreditNoteLine::query()->where('organization_id', $orgId)->where('supplier_credit_note_id', $note->getKey())
                    ->where('kind', SupplierCreditNoteLineKind::Return->value)->get();
                foreach ($lines->groupBy('supplier_return_line_id') as $returnLineId => $group) {
                    $returnLine = $returnLines->get((int) $returnLineId);
                    $quantity = $group->reduce(fn (string $sum, SupplierCreditNoteLine $line) => Decimal::add($sum, (string) $line->quantity), '0');
                    $returnLine->credited_quantity = Decimal::subtract((string) $returnLine->credited_quantity, $quantity);
                    $returnLine->save();
                }
                $entries = $this->costs->reverseCreditNote($note, $actor);
            }
            $old = $note->status->value;
            $note->status = SupplierCreditNoteStatus::Void;
            $note->voided_at = now();
            $note->voided_by_user_id = $actor->getKey();
            $note->void_reason = $reason;
            $note->dedupe_key = null; // the supplier's number may be entered again (as for voided invoices)
            $note->row_version = (int) $note->row_version + 1;
            $note->save();

            $this->audit->record('supplier_credit_note.voided', $actor, $organization, $note->store, $note,
                oldValues: ['status' => $old],
                newValues: ['internal_number' => $note->internal_number, 'reason' => $reason, 'valuation_entry_ids' => array_map(fn ($entry) => (int) $entry->getKey(), $entries)]);
            if ($entries !== []) {
                $this->audit->record('inventory_cost.revalued', $actor, $organization, $note->store, $note, newValues: [
                    'source' => 'supplier_credit_note_void', 'internal_number' => $note->internal_number,
                    'entries' => array_map(fn ($entry) => ['id' => (int) $entry->getKey(), 'product_variant_id' => (int) $entry->product_variant_id,
                        'value_delta' => (string) $entry->value_delta, 'expense_amount' => (string) $entry->expense_amount], $entries),
                ]);
            }

            return $note->refresh();
        });
    }

    /**
     * Lock the PO lines (level 5, ascending) and the supplier-return lines a credit note refers to, before the note itself.
     * Plain id reads first (they only choose what to lock; the locked rows are re-read).
     *
     * @return array{0: Collection<int, SupplierReturnLine>}
     */
    private function lockReferences(int $orgId, int $noteId): array
    {
        $refs = SupplierCreditNoteLine::query()->where('organization_id', $orgId)->where('supplier_credit_note_id', $noteId)
            ->get(['purchase_order_line_id', 'supplier_return_line_id']);
        $orderLineIds = $refs->pluck('purchase_order_line_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if ($orderLineIds !== []) {
            PurchaseOrderLine::query()->where('organization_id', $orgId)->whereKey($orderLineIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $returnLineIds = $refs->pluck('supplier_return_line_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $returnLines = $returnLineIds === [] ? collect()
            : SupplierReturnLine::query()->where('organization_id', $orgId)->whereKey($returnLineIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$returnLines];
    }
}
