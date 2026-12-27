<?php

namespace App\Services\Inventory\Valuation;

use App\Enums\InventoryCostSource;
use App\Enums\InventoryValuationEntryType;
use App\Enums\SupplierCreditNoteLineKind;
use App\Enums\SupplierInvoiceCostNature;
use App\Enums\SupplierInvoiceStatus;
use App\Models\InventoryCostState;
use App\Models\InventoryMovement;
use App\Models\InventoryOpeningValuation;
use App\Models\InventoryOpeningValuationLine;
use App\Models\InventoryValuationEntry;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SupplierCreditNote;
use App\Models\SupplierCreditNoteLine;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * PUR-06: the single writer of `inventory_cost_states` and `inventory_valuation_entries` (architecture test).
 *
 * Perpetual weighted average per organisation and variant (D-C1). Every movement created after deployment gets exactly
 * one immutable entry (V-4); the state is the running sum of the entries that affect it (V-2). Unknown cost is tracked as
 * unvalued quantity, never as zero (D-C4). Live only: a no-op in Test Mode (P6-5).
 *
 * Locking: cost states are lock level 11, after inventory balances (9) and reservations (10), before finance (13) and
 * number sequences (14). Multi-variant writers call lockStates() right after locking their balances and BEFORE changing
 * any of them (ascending variant id, so no two writers wait on each other in opposite orders). Cost-state locks never
 * conflict with reservation rows because every reservation operation first locks the balance of the same
 * (warehouse, variant), which the writer already holds.
 *
 * Lazy L1 initialisation: a variant without a state gets one whose unvalued quantity is its current stock — from
 * lockStates() (Σ on_hand before any change) or, for a single movement, from the other warehouses' on_hand plus the
 * movement's own quantity_before. Concurrent first writers serialise on the unique (organisation, variant) index
 * (insertOrIgnore, then FOR UPDATE).
 */
class InventoryCostEngine
{
    public function __construct(
        private readonly SandboxContext $sandbox,
        private readonly FinanceClosedPeriodGuard $periods,
    ) {}

    public static function baseCurrency(): string
    {
        return strtoupper((string) config('platform.currency_code', 'MAD'));
    }

    public function active(): bool
    {
        return ! $this->sandbox->isSandbox();
    }

    /**
     * Lock (creating when missing) the cost states of the given variants, ascending. Call before changing any balance of
     * these variants in the current transaction.
     *
     * @param  iterable<int|string>  $variantIds
     * @return Collection<int, InventoryCostState> keyed by variant id
     */
    public function lockStates(Organization|int $organization, iterable $variantIds): Collection
    {
        if (! $this->active()) {
            return collect();
        }
        $this->assertTransaction();
        $organizationId = $organization instanceof Organization ? (int) $organization->getKey() : (int) $organization;
        $ids = collect($variantIds)->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values()->all();
        if ($ids === []) {
            return collect();
        }

        $existing = DB::table('inventory_cost_states')->where('organization_id', $organizationId)->whereIn('product_variant_id', $ids)
            ->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $missing = array_values(array_diff($ids, $existing));
        if ($missing !== []) {
            $onHand = $this->onHandByVariant($organizationId, $missing);
            $this->insertStates($organizationId, collect($missing)->mapWithKeys(fn (int $id) => [$id => $onHand[$id] ?? ValuationMath::ZERO])->all());
        }

        return InventoryCostState::query()->where('organization_id', $organizationId)->whereIn('product_variant_id', $ids)
            ->orderBy('product_variant_id')->lockForUpdate()->get()->keyBy(fn (InventoryCostState $state) => (int) $state->product_variant_id);
    }

    /** Value one movement (§2.3). Called by every movement writer right after saving the movement. */
    public function recordMovement(InventoryMovement $movement, CostBasis $basis, ?User $actor = null): ?InventoryValuationEntry
    {
        if (! $this->active() || str_starts_with($movement->getTable(), 'sandbox_')) {
            return null;
        }
        $this->assertTransaction();
        $this->assertNotValued($movement);
        $state = $this->stateForMovements([$movement]);
        $quantity = $this->normalized($movement->quantity);
        $base = $this->movementAttributes($movement, $quantity, $actor);

        if (ValuationMath::isPositive($quantity)) {
            return $this->inbound($state, $quantity, $basis, $base);
        }
        if (ValuationMath::isZero($quantity)) {
            return $this->write($state, $base + ['cost_source' => InventoryCostSource::Average], ValuationMath::ZERO, ValuationMath::ZERO, ValuationMath::ZERO);
        }

        return $this->outbound($state, ValuationMath::abs($quantity), $basis, $base);
    }

    /**
     * A supplier receipt split over several purchase-order lines (sales-order receipt, one movement for several
     * procurement_receipts rows): one inbound entry per portion, each at its own line price (null line → unvalued).
     *
     * @param  list<array{line: ?PurchaseOrderLine, quantity: string}>  $portions  Σ quantity = movement quantity
     * @return list<InventoryValuationEntry>
     */
    public function recordPurchaseReceipt(InventoryMovement $movement, array $portions, ?User $actor = null): array
    {
        if (! $this->active() || str_starts_with($movement->getTable(), 'sandbox_')) {
            return [];
        }
        $this->assertTransaction();
        $this->assertNotValued($movement);
        $total = collect($portions)->reduce(fn (string $carry, array $portion) => ValuationMath::add($carry, $this->normalized($portion['quantity'])), ValuationMath::ZERO);
        if (! ValuationMath::isPositive($total) || ValuationMath::cmp($total, $this->normalized($movement->quantity)) !== 0) {
            throw new LogicException('The receipt portions must add up to the inbound movement quantity.');
        }
        $state = $this->stateForMovements([$movement]);
        $written = [];
        foreach ($portions as $portion) {
            $quantity = $this->normalized($portion['quantity']);
            if (! ValuationMath::isPositive($quantity)) {
                continue;
            }
            $written[] = $this->inbound($state, $quantity, CostBasis::purchase($portion['line']), $this->movementAttributes($movement, $quantity, $actor));
        }

        return $written;
    }

    /**
     * A transfer pair keeps its cost (D-C1): both legs are valued at the average with the same split, net zero, and the
     * organisation state does not change (affects_state = false).
     *
     * @return array{0: ?InventoryValuationEntry, 1: ?InventoryValuationEntry}
     */
    public function recordTransfer(InventoryMovement $out, InventoryMovement $in, ?User $actor = null): array
    {
        if (! $this->active() || str_starts_with($out->getTable(), 'sandbox_')) {
            return [null, null];
        }
        $this->assertTransaction();
        $this->assertNotValued($out);
        $this->assertNotValued($in);
        if ((int) $out->product_variant_id !== (int) $in->product_variant_id || ValuationMath::cmp($this->normalized($out->quantity), ValuationMath::neg($this->normalized($in->quantity))) !== 0) {
            throw new LogicException('A transfer pair must move the same quantity of the same variant.');
        }
        $state = $this->stateForMovements([$out, $in]);
        $quantity = ValuationMath::abs($this->normalized($in->quantity));
        [$fromUnvalued, $fromValued, $value, $unit] = $this->split($state, $quantity, valuedFirst: false);

        $entries = [];
        foreach ([[$out, -1], [$in, 1]] as [$movement, $sign]) {
            $signed = fn (string $amount) => $sign < 0 ? ValuationMath::neg($amount) : $amount;
            $entries[] = $this->insertEntry($state, $this->movementAttributes($movement, $this->normalized($movement->quantity), $actor) + [
                'cost_source' => InventoryCostSource::Transfer,
                'affects_state' => false,
                'unit_cost' => $unit,
                'unvalued_reason' => ValuationMath::isPositive($fromUnvalued) ? 'unvalued_stock' : null,
            ], $signed($fromValued), $signed($fromUnvalued), $signed($value));
        }

        return [$entries[0], $entries[1]];
    }

    /**
     * Price-difference matching of one PO line (§2.4, D-C2): pairs approved, tracked invoice quantity with valued received
     * quantity (FIFO by approval), per received variant. The caller holds the PO line lock (level 5) and the cost states
     * of the variants concerned (level 11).
     *
     * @param  list<int>|null  $onlyVariantIds  restrict to these received variants (receipt-side matching)
     * @return list<InventoryValuationEntry>
     */
    public function matchPurchaseLine(PurchaseOrderLine $line, ?User $actor = null, ?array $onlyVariantIds = null, bool $failOnClosedPeriod = false): array
    {
        if (! $this->active()) {
            return [];
        }
        $this->assertTransaction();
        $organizationId = (int) $line->organization_id;
        $today = now()->toDateString();
        if ($this->periods->isClosed($organizationId, substr($today, 0, 7))) {
            if ($failOnClosedPeriod) {
                $this->periods->assertOpen($organizationId, $today, 'invoice');
            }

            return []; // matched later, at the next receipt or approval in an open period
        }

        $invoiceLines = DB::table('supplier_invoice_lines as l')
            ->join('supplier_invoices as i', fn ($join) => $join->on('i.id', '=', 'l.supplier_invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $organizationId)->where('l.purchase_order_line_id', $line->getKey())
            ->where('l.cost_nature', SupplierInvoiceCostNature::Inventory->value)
            ->where('i.status', SupplierInvoiceStatus::Approved->value)->whereNotNull('i.valuation_tracked_at')
            ->orderBy('i.approved_at')->orderBy('l.id')
            // Locking read (see receivedByVariant): the callers serialise on the PO lines (level 5), so this never waits on them.
            ->sharedLock()
            ->get(['l.id', 'l.quantity', 'l.unit_price_ht', 'i.currency_code', 'i.exchange_rate', 'i.exchange_rate_date']);
        if ($invoiceLines->isEmpty()) {
            return [];
        }

        $written = [];
        foreach ($this->receivedByVariant($organizationId, (int) $line->getKey()) as $variantId => $received) {
            if ($onlyVariantIds !== null && ! in_array($variantId, $onlyVariantIds, true)) {
                continue;
            }
            $available = ValuationMath::sub($received['quantity'], $this->matchedFor($organizationId, 'purchase_order_line_id', (int) $line->getKey(), $variantId));
            foreach ($invoiceLines as $invoiceLine) {
                if (! ValuationMath::isPositive($available)) {
                    break;
                }
                $open = ValuationMath::sub($this->normalized($invoiceLine->quantity), $this->matchedFor($organizationId, 'supplier_invoice_line_id', (int) $invoiceLine->id));
                if (! ValuationMath::isPositive($open)) {
                    continue;
                }
                $invoiceUnit = $this->toBase($this->normalized($invoiceLine->unit_price_ht), (string) $invoiceLine->currency_code, $invoiceLine->exchange_rate === null ? null : (string) $invoiceLine->exchange_rate);
                if ($invoiceUnit === null) {
                    continue; // foreign-currency invoice without a rate: never guessed (D-C5)
                }
                $quantity = ValuationMath::min($open, $available);
                $state = $this->lockedState($organizationId, $variantId);
                $written[] = $this->priceAdjustment($state, $quantity, $received['unit'], $invoiceUnit, [
                    'entry_type' => InventoryValuationEntryType::PriceAdjustment,
                    'purchase_order_line_id' => $line->getKey(),
                    'supplier_invoice_line_id' => $invoiceLine->id,
                    'currency_code' => strtoupper((string) $invoiceLine->currency_code),
                    'original_unit_cost' => $this->normalized($invoiceLine->unit_price_ht),
                    'exchange_rate' => $invoiceLine->exchange_rate,
                    'exchange_rate_date' => $invoiceLine->exchange_rate_date,
                    'created_by_user_id' => $actor?->getKey(),
                ]);
                $available = ValuationMath::sub($available, $quantity);
            }
        }

        return $written;
    }

    /**
     * Variants whose cost state an invoice approval / void will touch (lock them first, ascending).
     *
     * @return list<int>
     */
    public function variantsForInvoice(SupplierInvoice $invoice): array
    {
        $lineIds = DB::table('supplier_invoice_lines')->where('organization_id', $invoice->organization_id)->where('supplier_invoice_id', $invoice->getKey())
            ->where('cost_nature', SupplierInvoiceCostNature::Inventory->value)->whereNotNull('purchase_order_line_id')->sharedLock()->pluck('purchase_order_line_id');
        if ($lineIds->isEmpty()) {
            return [];
        }

        // Locking read (latest committed receipts, see receivedByVariant); the caller holds the PO line locks.
        return DB::table('inventory_valuation_entries')->where('organization_id', $invoice->organization_id)->whereIn('purchase_order_line_id', $lineIds)
            ->distinct()->sharedLock()->pluck('product_variant_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    /**
     * At approval (after the status swap): mark the invoice as tracked and match its PO lines (D-C2).
     *
     * @return list<InventoryValuationEntry>
     */
    public function matchInvoice(SupplierInvoice $invoice, ?User $actor = null): array
    {
        if (! $this->active()) {
            return [];
        }
        $this->assertTransaction();
        DB::table('supplier_invoices')
            ->where('organization_id', $invoice->organization_id)
            ->where('id', $invoice->getKey())
            ->update(['valuation_tracked_at' => now()]);

        $written = [];
        foreach ($this->purchaseOrderLinesOf($invoice) as $line) {
            array_push($written, ...$this->matchPurchaseLine($line, $actor, failOnClosedPeriod: true));
        }

        return $written;
    }

    /**
     * Void of an approved invoice: reverse each of its price adjustments (coverage recomputed now), then re-match the PO
     * lines so another approved invoice can take the freed quantities.
     *
     * @return list<InventoryValuationEntry>
     */
    public function unmatchInvoice(SupplierInvoice $invoice, ?User $actor = null): array
    {
        if (! $this->active()) {
            return [];
        }
        $this->assertTransaction();
        $organizationId = (int) $invoice->organization_id;
        $lineIds = DB::table('supplier_invoice_lines')->where('organization_id', $organizationId)->where('supplier_invoice_id', $invoice->getKey())->pluck('id');
        $adjustments = InventoryValuationEntry::query()->where('organization_id', $organizationId)
            ->where('entry_type', InventoryValuationEntryType::PriceAdjustment->value)->whereIn('supplier_invoice_line_id', $lineIds)
            ->whereNotExists(fn ($query) => $query->from('inventory_valuation_entries as r')->whereColumn('r.reverses_entry_id', 'inventory_valuation_entries.id')->whereColumn('r.organization_id', 'inventory_valuation_entries.organization_id'))
            ->orderBy('id')->sharedLock()->get();
        if ($adjustments->isNotEmpty()) {
            $this->periods->assertOpen($organizationId, now()->toDateString(), 'invoice');
        }

        $written = [];
        foreach ($adjustments as $adjustment) {
            $state = $this->lockedState($organizationId, (int) $adjustment->product_variant_id);
            $difference = ValuationMath::neg(ValuationMath::add((string) $adjustment->value_delta, (string) $adjustment->expense_amount));
            $written[] = $this->splitDifference($state, (string) $adjustment->matched_quantity, $difference, [
                'entry_type' => InventoryValuationEntryType::PriceAdjustmentReversal,
                'cost_source' => InventoryCostSource::InvoicePrice,
                'effective_date' => now()->toDateString(),
                'unit_cost' => $adjustment->unit_cost,
                'received_unit_cost' => $adjustment->received_unit_cost,
                'matched_quantity' => ValuationMath::neg((string) $adjustment->matched_quantity),
                'purchase_order_line_id' => $adjustment->purchase_order_line_id,
                'supplier_invoice_line_id' => $adjustment->supplier_invoice_line_id,
                'currency_code' => $adjustment->currency_code,
                'original_unit_cost' => $adjustment->original_unit_cost,
                'exchange_rate' => $adjustment->exchange_rate,
                'exchange_rate_date' => $adjustment->exchange_rate_date,
                'reverses_entry_id' => $adjustment->getKey(),
                'created_by_user_id' => $actor?->getKey(),
            ]);
        }
        DB::table('supplier_invoices')->where('organization_id', $organizationId)->whereKey($invoice->getKey())->update(['valuation_tracked_at' => null]);
        DB::table('supplier_invoices')->where('organization_id', $organizationId)->where('id', $invoice->getKey())->update(['valuation_tracked_at' => null]);
        foreach ($this->purchaseOrderLinesOf($invoice) as $line) {
            array_push($written, ...$this->matchPurchaseLine($line, $actor));
        }

        return $written;
    }

    /**
     * Variants whose cost state an approved credit note's price lines touch (lock them first, ascending).
     *
     * @return list<int>
     */
    public function variantsForCreditNote(SupplierCreditNote $note): array
    {
        return DB::table('supplier_credit_note_lines')->where('organization_id', $note->organization_id)->where('supplier_credit_note_id', $note->getKey())
            ->where('kind', SupplierCreditNoteLineKind::Price->value)->whereNotNull('product_variant_id')
            ->distinct()->pluck('product_variant_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    /**
     * PUR-07 P7-3: approved credit note — each `price` line is a negative price difference on its PO line, split between
     * stock and expense by the coverage rule (D-C2). Return lines are not valued here (the goods left at the average when
     * the return shipped); `other` lines never touch stock. The caller locked the states (variantsForCreditNote).
     *
     * @return list<InventoryValuationEntry>
     */
    public function recordCreditNote(SupplierCreditNote $note, ?User $actor = null): array
    {
        if (! $this->active()) {
            return [];
        }
        $this->assertTransaction();
        $organizationId = (int) $note->organization_id;
        $lines = SupplierCreditNoteLine::query()->where('organization_id', $organizationId)->where('supplier_credit_note_id', $note->getKey())
            ->where('kind', SupplierCreditNoteLineKind::Price->value)->whereNotNull('product_variant_id')->orderBy('position')->get();
        if ($lines->isEmpty()) {
            return [];
        }
        $this->periods->assertOpen($organizationId, now()->toDateString(), 'invoice');
        $rate = $note->exchange_rate === null ? null : (string) $note->exchange_rate;

        $written = [];
        foreach ($lines as $line) {
            $quantity = $this->normalized($line->quantity);
            $unit = $this->toBase($this->normalized($line->unit_price_ht), (string) $note->currency_code, $rate);
            if ($unit === null) {
                throw new LogicException("Credit note {$note->internal_number} in {$note->currency_code} has no exchange rate: approval must refuse it (P7-7).");
            }
            $state = $this->lockedState($organizationId, (int) $line->product_variant_id);
            $written[] = $this->splitDifference($state, $quantity, ValuationMath::neg(ValuationMath::mul($quantity, $unit)), [
                'entry_type' => InventoryValuationEntryType::CreditAdjustment,
                'cost_source' => InventoryCostSource::InvoicePrice,
                'effective_date' => now()->toDateString(),
                'unit_cost' => ValuationMath::neg($unit),
                'matched_quantity' => $quantity,
                'purchase_order_line_id' => $line->purchase_order_line_id,
                'supplier_credit_note_line_id' => $line->getKey(),
                'currency_code' => strtoupper((string) $note->currency_code),
                'original_unit_cost' => $this->normalized($line->unit_price_ht),
                'exchange_rate' => $note->exchange_rate,
                'exchange_rate_date' => $note->exchange_rate_date,
                'created_by_user_id' => $actor?->getKey(),
            ]);
        }

        return $written;
    }

    /**
     * Void of an approved credit note (P7-6): compensate each credit adjustment, coverage recomputed now.
     *
     * @return list<InventoryValuationEntry>
     */
    public function reverseCreditNote(SupplierCreditNote $note, ?User $actor = null): array
    {
        if (! $this->active()) {
            return [];
        }
        $this->assertTransaction();
        $organizationId = (int) $note->organization_id;
        $lineIds = DB::table('supplier_credit_note_lines')->where('organization_id', $organizationId)->where('supplier_credit_note_id', $note->getKey())->pluck('id');
        $adjustments = InventoryValuationEntry::query()->where('organization_id', $organizationId)
            ->where('entry_type', InventoryValuationEntryType::CreditAdjustment->value)->whereIn('supplier_credit_note_line_id', $lineIds)
            ->whereNotExists(fn ($query) => $query->from('inventory_valuation_entries as r')->whereColumn('r.reverses_entry_id', 'inventory_valuation_entries.id')->whereColumn('r.organization_id', 'inventory_valuation_entries.organization_id'))
            ->orderBy('id')->sharedLock()->get();
        if ($adjustments->isNotEmpty()) {
            $this->periods->assertOpen($organizationId, now()->toDateString(), 'invoice');
        }

        $written = [];
        foreach ($adjustments as $adjustment) {
            $state = $this->lockedState($organizationId, (int) $adjustment->product_variant_id);
            $written[] = $this->splitDifference($state, (string) $adjustment->matched_quantity, ValuationMath::neg(ValuationMath::add((string) $adjustment->value_delta, (string) $adjustment->expense_amount)), [
                'entry_type' => InventoryValuationEntryType::CreditAdjustmentReversal,
                'cost_source' => InventoryCostSource::InvoicePrice,
                'effective_date' => now()->toDateString(),
                'unit_cost' => $adjustment->unit_cost,
                'matched_quantity' => ValuationMath::neg((string) $adjustment->matched_quantity),
                'purchase_order_line_id' => $adjustment->purchase_order_line_id,
                'supplier_credit_note_line_id' => $adjustment->supplier_credit_note_line_id,
                'currency_code' => $adjustment->currency_code,
                'original_unit_cost' => $adjustment->original_unit_cost,
                'exchange_rate' => $adjustment->exchange_rate,
                'exchange_rate_date' => $adjustment->exchange_rate_date,
                'reverses_entry_id' => $adjustment->getKey(),
                'created_by_user_id' => $actor?->getKey(),
            ]);
        }

        return $written;
    }

    /**
     * L2 opening declaration (D-C4, P6-3): converts unvalued quantity into valued quantity at the declared unit cost.
     * The caller locked the valuation header; states are locked here, ascending.
     *
     * @return list<InventoryValuationEntry>
     */
    public function postOpeningValuation(InventoryOpeningValuation $valuation, User $actor): array
    {
        $this->assertActive();
        $this->assertTransaction();
        $organizationId = (int) $valuation->organization_id;
        $lines = $valuation->lines()->get();
        $states = $this->lockStates($organizationId, $lines->pluck('product_variant_id'));
        $today = now()->toDateString();
        $this->periods->assertOpen($organizationId, $today, 'valuation');

        $written = [];
        foreach ($lines->sortBy('product_variant_id') as $line) {
            /** @var InventoryOpeningValuationLine $line */
            $state = $states[(int) $line->product_variant_id];
            $quantity = $this->normalized($line->quantity);
            $unit = $this->normalized($line->unit_cost);
            if (ValuationMath::cmp($quantity, (string) $state->unvalued_quantity) > 0) {
                throw ValidationException::withMessages(['lines' => "La quantité déclarée ({$quantity}) dépasse le stock non valorisé ({$state->unvalued_quantity}) d’un article : rechargez la valorisation."]);
            }
            if (ValuationMath::isZero($unit) && ! $line->zero_declared) {
                throw ValidationException::withMessages(['lines' => 'Un coût nul doit être déclaré explicitement (case « coût nul déclaré »).']);
            }
            $written[] = $this->write($state, [
                'entry_type' => InventoryValuationEntryType::OpeningDeclaration,
                'cost_source' => $line->zero_declared ? InventoryCostSource::ZeroDeclared : InventoryCostSource::DeclaredOpening,
                'effective_date' => $today,
                'unit_cost' => $unit,
                'inventory_opening_valuation_line_id' => $line->getKey(),
                'created_by_user_id' => $actor->getKey(),
            ], $quantity, ValuationMath::neg($quantity), ValuationMath::mul($quantity, $unit));
        }

        return $written;
    }

    /**
     * Reverse a posted opening declaration, only while no later entry changed the state of its variants (P6-3).
     *
     * @return list<InventoryValuationEntry>
     */
    public function reverseOpeningValuation(InventoryOpeningValuation $valuation, User $actor): array
    {
        $this->assertActive();
        $this->assertTransaction();
        $organizationId = (int) $valuation->organization_id;
        $lineIds = $valuation->lines()->pluck('id');
        $declarations = InventoryValuationEntry::query()->where('organization_id', $organizationId)
            ->where('entry_type', InventoryValuationEntryType::OpeningDeclaration->value)->whereIn('inventory_opening_valuation_line_id', $lineIds)
            ->orderBy('product_variant_id')->get();
        $states = $this->lockStates($organizationId, $declarations->pluck('product_variant_id'));
        $this->periods->assertOpen($organizationId, now()->toDateString(), 'valuation');

        $written = [];
        foreach ($declarations as $declaration) {
            $later = InventoryValuationEntry::query()->where('organization_id', $organizationId)->where('product_variant_id', $declaration->product_variant_id)
                ->where('id', '>', $declaration->getKey())->where('affects_state', true)->sharedLock()->exists();
            if ($later) {
                throw ValidationException::withMessages(['valuation' => 'Impossible d’annuler cette valorisation : du stock a bougé depuis pour au moins un article. Déclarez une nouvelle valorisation corrective.']);
            }
            $state = $states[(int) $declaration->product_variant_id];
            $written[] = $this->write($state, [
                'entry_type' => InventoryValuationEntryType::OpeningReversal,
                'cost_source' => $declaration->cost_source,
                'effective_date' => now()->toDateString(),
                'unit_cost' => $declaration->unit_cost,
                'inventory_opening_valuation_line_id' => $declaration->inventory_opening_valuation_line_id,
                'reverses_entry_id' => $declaration->getKey(),
                'created_by_user_id' => $actor->getKey(),
                // The cancelled cost must not survive as the "last known average" (P6-2): back to the one before it.
                'restore_average' => InventoryValuationEntry::query()->where('organization_id', $organizationId)->where('product_variant_id', $declaration->product_variant_id)
                    ->where('id', '<', $declaration->getKey())->where('affects_state', true)->orderByDesc('id')->sharedLock()->value('average_after'),
            ], ValuationMath::neg((string) $declaration->valued_quantity_delta), ValuationMath::neg((string) $declaration->unvalued_quantity_delta), ValuationMath::neg((string) $declaration->value_delta));
        }

        return $written;
    }

    /**
     * PO line net unit cost in the base currency (D-C5, D-C6: price only, VAT and freight excluded).
     *
     * @return array{unit: ?string, reason: ?string, currency: string, original: ?string, rate: ?string, rate_date: ?string}
     */
    public function purchaseUnitCost(PurchaseOrderLine $line): array
    {
        /** @var PurchaseOrder $order */
        $order = $line->relationLoaded('purchaseOrder') ? $line->purchaseOrder : $line->purchaseOrder()->first();
        $currency = strtoupper((string) ($order?->currency_code ?? self::baseCurrency()));
        $rate = $order?->exchange_rate === null ? null : (string) $order->exchange_rate;
        $result = ['unit' => null, 'reason' => null, 'currency' => $currency, 'original' => null, 'rate' => $rate, 'rate_date' => $order?->exchange_rate_date?->toDateString()];
        if ($line->unit_price === null) {
            return ['reason' => 'missing_price'] + $result;
        }
        $net = ValuationMath::discounted($this->normalized($line->unit_price), $line->discount_rate === null ? null : (string) $line->discount_rate);
        $unit = $this->toBase($net, $currency, $rate);

        return ['unit' => $unit, 'reason' => $unit === null ? 'missing_exchange_rate' : null, 'original' => $net] + $result;
    }

    private function inbound(InventoryCostState $state, string $quantity, CostBasis $basis, array $base): InventoryValuationEntry
    {
        if ($basis->kind === CostBasis::PURCHASE) {
            $line = $basis->purchaseOrderLine;
            $cost = $this->purchaseUnitCost($line);
            $attributes = $base + [
                'purchase_order_line_id' => $line->getKey(),
                'currency_code' => $cost['currency'],
                'original_unit_cost' => $cost['original'],
                'exchange_rate' => $cost['rate'],
                'exchange_rate_date' => $cost['rate_date'],
            ];
            if ($cost['unit'] === null) {
                return $this->write($state, $attributes + ['cost_source' => InventoryCostSource::Unvalued, 'unvalued_reason' => $cost['reason']], ValuationMath::ZERO, $quantity, ValuationMath::ZERO);
            }
            $entry = $this->write($state, $attributes + ['cost_source' => InventoryCostSource::PoPrice, 'unit_cost' => $cost['unit'], 'received_unit_cost' => $cost['unit']], $quantity, ValuationMath::ZERO, ValuationMath::mul($quantity, $cost['unit']));

            return $entry;
        }
        if ($basis->kind === CostBasis::DECLARED) {
            $unit = $this->normalized($basis->unitCost);
            if (ValuationMath::cmp($unit, '0') < 0) {
                throw ValidationException::withMessages(['unit_cost' => 'Le coût unitaire ne peut pas être négatif.']);
            }
            if (ValuationMath::isZero($unit) && ! $basis->zeroDeclared) {
                throw ValidationException::withMessages(['unit_cost' => 'Un coût nul doit être déclaré explicitement (coût nul déclaré) : un coût inconnu se laisse vide.']);
            }

            return $this->write($state, $base + [
                'cost_source' => $basis->zeroDeclared && ValuationMath::isZero($unit) ? InventoryCostSource::ZeroDeclared : InventoryCostSource::DeclaredOpening,
                'unit_cost' => $unit,
                'currency_code' => self::baseCurrency(),
                'original_unit_cost' => $unit,
            ], $quantity, ValuationMath::ZERO, ValuationMath::mul($quantity, $unit));
        }
        if ($basis->kind === CostBasis::AVERAGE) {
            $average = $this->average($state);
            if ($average === null) {
                return $this->write($state, $base + ['cost_source' => InventoryCostSource::Unvalued, 'unvalued_reason' => 'no_average'], ValuationMath::ZERO, $quantity, ValuationMath::ZERO);
            }

            return $this->write($state, $base + ['cost_source' => InventoryCostSource::Average, 'unit_cost' => $average], $quantity, ValuationMath::ZERO, ValuationMath::mul($quantity, $average));
        }
        if ($basis->kind === CostBasis::UNVALUED) {
            return $this->write($state, $base + ['cost_source' => InventoryCostSource::Unvalued, 'unvalued_reason' => $basis->unvaluedReason], ValuationMath::ZERO, $quantity, ValuationMath::ZERO);
        }

        throw new LogicException("Cost basis {$basis->kind} cannot value an inbound movement.");
    }

    private function outbound(InventoryCostState $state, string $quantity, CostBasis $basis, array $base): InventoryValuationEntry
    {
        if (! in_array($basis->kind, [CostBasis::AVERAGE, CostBasis::REVERSAL], true)) {
            throw new LogicException("Cost basis {$basis->kind} cannot value an outbound movement.");
        }
        $receivedUnit = null;
        $attributes = $base;
        if ($basis->kind === CostBasis::REVERSAL && $basis->purchaseOrderLine !== null) {
            $receivedUnit = $this->receivedUnitCost((int) $state->organization_id, (int) $basis->purchaseOrderLine->getKey(), (int) $state->product_variant_id);
            $attributes['purchase_order_line_id'] = $basis->purchaseOrderLine->getKey();
            $attributes['received_unit_cost'] = $receivedUnit;
        }
        // A reversal of a valued receipt takes valued units first; everything else drains unvalued (legacy) stock first (P6-1).
        [$fromUnvalued, $fromValued, $value, $unit] = $this->split($state, $quantity, valuedFirst: $receivedUnit !== null);
        $expense = $receivedUnit === null ? ValuationMath::ZERO : ValuationMath::sub(ValuationMath::mul($fromValued, $receivedUnit), $value);

        return $this->write($state, $attributes + [
            'cost_source' => ValuationMath::isPositive($fromValued) ? InventoryCostSource::Average : InventoryCostSource::Unvalued,
            'unit_cost' => ValuationMath::isPositive($fromValued) ? $unit : null,
            'unvalued_reason' => ValuationMath::isPositive($fromUnvalued) ? 'unvalued_stock' : null,
            'expense_amount' => $expense,
        ], ValuationMath::neg($fromValued), ValuationMath::neg($fromUnvalued), ValuationMath::neg($value));
    }

    /**
     * Split an outbound quantity between unvalued and valued stock and value the valued part at the average; emptying the
     * valued quantity takes the whole remaining value (P6-6).
     *
     * @return array{0: string, 1: string, 2: string, 3: ?string} unvalued part, valued part, value, unit
     */
    private function split(InventoryCostState $state, string $quantity, bool $valuedFirst): array
    {
        $valued = $this->normalized($state->valued_quantity);
        $unvalued = $this->normalized($state->unvalued_quantity);
        if ($valuedFirst) {
            $fromValued = ValuationMath::min($quantity, $valued);
            $fromUnvalued = ValuationMath::sub($quantity, $fromValued);
        } else {
            $fromUnvalued = ValuationMath::min($quantity, $unvalued);
            $fromValued = ValuationMath::sub($quantity, $fromUnvalued);
        }
        if (ValuationMath::cmp($fromValued, $valued) > 0 || ValuationMath::cmp($fromUnvalued, $unvalued) > 0) {
            throw new LogicException("Cost state of variant {$state->product_variant_id} holds less stock ({$valued} valued + {$unvalued} unvalued) than the outbound movement ({$quantity}). The valuation is out of step with the balances.");
        }
        $total = $this->normalized($state->total_value);
        $unit = $this->average($state);
        if (! ValuationMath::isPositive($fromValued)) {
            return [$fromUnvalued, ValuationMath::ZERO, ValuationMath::ZERO, $unit];
        }
        $value = ValuationMath::cmp($fromValued, $valued) === 0 ? $total : ValuationMath::mulDiv($total, $fromValued, $valued);

        return [$fromUnvalued, $fromValued, $value, $unit];
    }

    /** One price adjustment: D = q × (invoice unit − received unit), split between stock and expense. */
    private function priceAdjustment(InventoryCostState $state, string $quantity, string $receivedUnit, string $invoiceUnit, array $attributes): InventoryValuationEntry
    {
        $difference = ValuationMath::mul($quantity, ValuationMath::sub($invoiceUnit, $receivedUnit));

        return $this->splitDifference($state, $quantity, $difference, $attributes + [
            'cost_source' => InventoryCostSource::InvoicePrice,
            'effective_date' => now()->toDateString(),
            'unit_cost' => $invoiceUnit,
            'received_unit_cost' => $receivedUnit,
            'matched_quantity' => $quantity,
        ]);
    }

    /**
     * Coverage rule (D-C2): stock portion = D × min(valued stock, q) / q, bounded so the stock value stays ≥ 0; the rest
     * is the consumed portion (expense).
     */
    private function splitDifference(InventoryCostState $state, string $quantity, string $difference, array $attributes): InventoryValuationEntry
    {
        $quantity = ValuationMath::abs($quantity);
        $valued = $this->normalized($state->valued_quantity);
        $stock = ValuationMath::isPositive($quantity) && ValuationMath::isPositive($valued)
            ? ValuationMath::mulDiv($difference, ValuationMath::min($valued, $quantity), $quantity)
            : ValuationMath::ZERO;
        $total = $this->normalized($state->total_value);
        if (ValuationMath::cmp(ValuationMath::add($total, $stock), '0') < 0) {
            $stock = ValuationMath::neg($total);
        }

        return $this->write($state, $attributes + ['expense_amount' => ValuationMath::sub($difference, $stock)], ValuationMath::ZERO, ValuationMath::ZERO, $stock);
    }

    /** Apply deltas to the locked state and write the entry with the state snapshot after it. */
    private function write(InventoryCostState $state, array $attributes, string $valuedDelta, string $unvaluedDelta, string $valueDelta): InventoryValuationEntry
    {
        $valued = ValuationMath::add($this->normalized($state->valued_quantity), $valuedDelta);
        $unvalued = ValuationMath::add($this->normalized($state->unvalued_quantity), $unvaluedDelta);
        $total = ValuationMath::add($this->normalized($state->total_value), $valueDelta);
        if (ValuationMath::cmp($valued, '0') < 0 || ValuationMath::cmp($unvalued, '0') < 0 || ValuationMath::cmp($total, '0') < 0) {
            throw new LogicException("Cost state of variant {$state->product_variant_id} would become negative (valued {$valued}, unvalued {$unvalued}, value {$total}).");
        }
        if (ValuationMath::isZero($valued) && ! ValuationMath::isZero($total)) {
            throw new LogicException("Cost state of variant {$state->product_variant_id} would keep a value ({$total}) without valued quantity.");
        }
        $state->valued_quantity = $valued;
        $state->unvalued_quantity = $unvalued;
        $state->total_value = $total;
        if (ValuationMath::isPositive($valued)) {
            $state->average_cost = ValuationMath::div($total, $valued);
        } elseif (array_key_exists('restore_average', $attributes)) {
            $state->average_cost = $attributes['restore_average'];
        }
        $entry = $this->insertEntry($state, $attributes, $valuedDelta, $unvaluedDelta, $valueDelta);
        $state->last_entry_id = $entry->getKey();
        $state->row_version = (int) $state->row_version + 1;
        $state->save();

        return $entry;
    }

    private function insertEntry(InventoryCostState $state, array $attributes, string $valuedDelta, string $unvaluedDelta, string $valueDelta): InventoryValuationEntry
    {
        $entry = new InventoryValuationEntry;
        $entry->organization_id = $state->organization_id;
        $entry->product_variant_id = $state->product_variant_id;
        $entry->entry_type = $attributes['entry_type'] ?? InventoryValuationEntryType::Movement;
        $entry->effective_date = $attributes['effective_date'] ?? now()->toDateString();
        $entry->cost_component = 'purchase_price';
        $entry->affects_state = $attributes['affects_state'] ?? true;
        $entry->quantity = $attributes['quantity'] ?? ValuationMath::ZERO;
        $entry->valued_quantity_delta = $valuedDelta;
        $entry->unvalued_quantity_delta = $unvaluedDelta;
        $entry->value_delta = $valueDelta;
        $entry->expense_amount = $attributes['expense_amount'] ?? ValuationMath::ZERO;
        $entry->base_currency_code = self::baseCurrency();
        foreach (['warehouse_id', 'inventory_movement_id', 'cost_source', 'unit_cost', 'currency_code', 'original_unit_cost', 'exchange_rate', 'exchange_rate_date',
            'unvalued_reason', 'matched_quantity', 'received_unit_cost', 'purchase_order_line_id', 'supplier_invoice_line_id',
            'inventory_opening_valuation_line_id', 'supplier_credit_note_line_id', 'reverses_entry_id', 'created_by_user_id'] as $key) {
            if (array_key_exists($key, $attributes)) {
                $entry->{$key} = $attributes[$key];
            }
        }
        $entry->valued_quantity_after = $state->valued_quantity;
        $entry->unvalued_quantity_after = $state->unvalued_quantity;
        $entry->value_after = $state->total_value;
        $entry->average_after = $state->average_cost;
        $entry->save();

        return $entry;
    }

    /** @param list<InventoryMovement> $movements of one variant, saved in the current transaction */
    private function stateForMovements(array $movements): InventoryCostState
    {
        $first = $movements[0];
        $organizationId = (int) $first->organization_id;
        $variantId = (int) $first->product_variant_id;
        $exists = DB::table('inventory_cost_states')->where('organization_id', $organizationId)->where('product_variant_id', $variantId)->exists();
        if (! $exists) {
            // Stock before these movements: their own quantity_before, plus every other warehouse (untouched by them).
            $before = collect($movements)->mapWithKeys(fn (InventoryMovement $movement) => [(int) $movement->warehouse_id => $this->normalized($movement->quantity_before)]);
            $others = DB::table('inventory_balances')->where('organization_id', $organizationId)->where('product_variant_id', $variantId)
                ->whereNotIn('warehouse_id', $before->keys()->all())->pluck('on_hand');
            $total = $before->values()->merge($others)->reduce(fn (string $carry, $quantity) => ValuationMath::add($carry, $this->normalized($quantity)), ValuationMath::ZERO);
            $this->insertStates($organizationId, [$variantId => $total]);
        }

        return $this->lockedState($organizationId, $variantId);
    }

    private function lockedState(int $organizationId, int $variantId): InventoryCostState
    {
        $state = InventoryCostState::query()->where('organization_id', $organizationId)->where('product_variant_id', $variantId)->lockForUpdate()->first();
        if (! $state) {
            throw new LogicException("Cost state of variant {$variantId} is missing: lockStates() must run before valuing it.");
        }

        return $state;
    }

    /**
     * Create missing states; each state actually created with stock records an `initialisation` entry (L1 legacy stock,
     * unvalued) so that the state stays the sum of its entries (V-2).
     *
     * @param  array<int, string>  $unvaluedByVariant
     */
    private function insertStates(int $organizationId, array $unvaluedByVariant): void
    {
        $now = now();
        foreach ($unvaluedByVariant as $variantId => $quantity) {
            $inserted = DB::table('inventory_cost_states')->insertOrIgnore([
                'organization_id' => $organizationId,
                'product_variant_id' => $variantId,
                'valued_quantity' => ValuationMath::ZERO,
                'unvalued_quantity' => ValuationMath::ZERO,
                'total_value' => ValuationMath::ZERO,
                'average_cost' => null,
                'row_version' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($inserted !== 1 || ValuationMath::isZero($quantity)) {
                continue;
            }
            $state = $this->lockedState($organizationId, (int) $variantId);
            if (ValuationMath::cmp($quantity, '0') < 0) {
                throw new LogicException("Variant {$variantId} has a negative stock ({$quantity}): its valuation cannot start.");
            }
            $this->write($state, [
                'entry_type' => InventoryValuationEntryType::Initialisation,
                'cost_source' => InventoryCostSource::Unvalued,
                'unvalued_reason' => 'legacy',
                'effective_date' => $now->toDateString(),
            ], ValuationMath::ZERO, $quantity, ValuationMath::ZERO);
        }
    }

    /** @return array<int, string> */
    private function onHandByVariant(int $organizationId, array $variantIds): array
    {
        $totals = [];
        DB::table('inventory_balances')->where('organization_id', $organizationId)->whereIn('product_variant_id', $variantIds)
            ->get(['product_variant_id', 'on_hand'])
            ->each(function (object $row) use (&$totals) {
                $id = (int) $row->product_variant_id;
                $totals[$id] = ValuationMath::add($totals[$id] ?? ValuationMath::ZERO, $this->normalized($row->on_hand));
            });

        return $totals;
    }

    /**
     * Valued received quantity and unit cost of a PO line per received variant, net of reversals (§2.4).
     *
     * @return array<int, array{quantity: string, unit: string}>
     */
    private function receivedByVariant(int $organizationId, int $lineId): array
    {
        $rows = DB::table('inventory_valuation_entries')->where('organization_id', $organizationId)->where('purchase_order_line_id', $lineId)
            ->where('entry_type', InventoryValuationEntryType::Movement->value)->whereNotNull('received_unit_cost')
            // Locking read: under InnoDB REPEATABLE READ a plain read returns the transaction snapshot, which may predate a
            // receipt or approval committed while this transaction waited for its locks; a locking read sees the latest
            // committed rows. Writers of these rows hold the PO line and cost-state locks already held here.
            ->orderBy('id')->sharedLock()->get(['product_variant_id', 'quantity', 'received_unit_cost']);
        $byVariant = [];
        foreach ($rows as $row) {
            $id = (int) $row->product_variant_id;
            $byVariant[$id] ??= ['quantity' => ValuationMath::ZERO, 'value' => ValuationMath::ZERO];
            $byVariant[$id]['quantity'] = ValuationMath::add($byVariant[$id]['quantity'], $this->normalized($row->quantity));
            $byVariant[$id]['value'] = ValuationMath::add($byVariant[$id]['value'], ValuationMath::mul($this->normalized($row->quantity), (string) $row->received_unit_cost));
        }

        return collect($byVariant)->filter(fn (array $row) => ValuationMath::isPositive($row['quantity']))
            ->map(fn (array $row) => ['quantity' => $row['quantity'], 'unit' => ValuationMath::div($row['value'], $row['quantity'])])->all();
    }

    private function receivedUnitCost(int $organizationId, int $lineId, int $variantId): ?string
    {
        return $this->receivedByVariant($organizationId, $lineId)[$variantId]['unit'] ?? null;
    }

    private function matchedFor(int $organizationId, string $column, int $id, ?int $variantId = null): string
    {
        $query = DB::table('inventory_valuation_entries')->where('organization_id', $organizationId)->where($column, $id)
            ->whereIn('entry_type', [InventoryValuationEntryType::PriceAdjustment->value, InventoryValuationEntryType::PriceAdjustmentReversal->value]);
        if ($variantId !== null) {
            $query->where('product_variant_id', $variantId);
        }

        return $query->sharedLock()->pluck('matched_quantity')->reduce(fn (string $carry, $quantity) => ValuationMath::add($carry, $this->normalized($quantity)), ValuationMath::ZERO);
    }

    /** @return Collection<int, PurchaseOrderLine> */
    private function purchaseOrderLinesOf(SupplierInvoice $invoice): Collection
    {
        $ids = DB::table('supplier_invoice_lines')->where('organization_id', $invoice->organization_id)->where('supplier_invoice_id', $invoice->getKey())
            ->where('cost_nature', SupplierInvoiceCostNature::Inventory->value)->whereNotNull('purchase_order_line_id')
            ->distinct()->pluck('purchase_order_line_id');

        return $ids->isEmpty() ? collect() : PurchaseOrderLine::query()->where('organization_id', $invoice->organization_id)->whereKey($ids)->orderBy('id')->get();
    }

    private function average(InventoryCostState $state): ?string
    {
        if (ValuationMath::isPositive($this->normalized($state->valued_quantity))) {
            return ValuationMath::div($this->normalized($state->total_value), $this->normalized($state->valued_quantity));
        }

        return $state->average_cost === null ? null : $this->normalized($state->average_cost);
    }

    private function toBase(string $amount, string $currency, ?string $rate): ?string
    {
        if (strtoupper($currency) === self::baseCurrency()) {
            return $amount;
        }
        if ($rate === null || ValuationMath::cmp($rate, '0') <= 0) {
            return null;
        }

        return ValuationMath::mul($amount, $rate);
    }

    private function movementAttributes(InventoryMovement $movement, string $quantity, ?User $actor): array
    {
        return [
            'entry_type' => InventoryValuationEntryType::Movement,
            'inventory_movement_id' => $movement->getKey(),
            'warehouse_id' => $movement->warehouse_id,
            'effective_date' => $movement->occurred_at?->toDateString() ?? ($movement->created_at?->toDateString() ?? now()->toDateString()),
            'quantity' => $quantity,
            'created_by_user_id' => $actor?->getKey() ?? $movement->performed_by_user_id,
        ];
    }

    private function normalized(mixed $value): string
    {
        return ValuationMath::round4((string) ($value ?? '0'));
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Inventory valuation may only be written inside a database transaction.');
        }
    }

    private function assertNotValued(InventoryMovement $movement): void
    {
        if (DB::table('inventory_valuation_entries')->where('organization_id', $movement->organization_id)->where('inventory_movement_id', $movement->getKey())->exists()) {
            throw new LogicException("Inventory movement {$movement->getKey()} is already valued.");
        }
    }

    private function assertActive(): void
    {
        if (! $this->active()) {
            abort(404);
        }
    }
}
