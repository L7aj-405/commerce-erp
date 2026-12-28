<?php

namespace App\Actions\Procurement\Receipts;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\RefreshesPurchaseOrderReceiptStatus;
use App\Actions\Procurement\ReceiveProcurementAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Enums\CatalogStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseSubstitutionStatus;
use App\Enums\WarehouseStatus;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\ProcurementReceipt;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseSubstitution;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Services\Procurement\GoodsReceiptNumberGenerator;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PUR-05 T02 (R-10, R-11; Q-05-1..Q-05-3): one supplier delivery = one numbered goods receipt (BR-000001), posted
 * atomically.
 *
 * Per line: the accepted quantity goes through the existing per-line receipt (stock line → free stock; sales-order line →
 * stock reserved for the order), so every invariant of PUR-02/PUR-03 still holds; the quarantine quantity (stock lines
 * only) counts as received but stays OUTSIDE on_hand in the condition ledger; the rejected quantity is recorded only and
 * stays open on the purchase-order line. accepted + quarantine never exceeds the open quantity (no tolerance, Q-05-3).
 *
 * Canonical lock order: sales orders → their lines → requirements → purchase orders → their lines → goods receipt →
 * balances (canonical pairs) → reservations (inside the per-line receipt) → condition rows → sequence. The parents' ids
 * are read plainly first, then re-verified under lock. One failing line posts nothing.
 */
class PostGoodsReceiptAction
{
    use MatchesActorTenant;
    use RefreshesPurchaseOrderReceiptStatus;

    public const MAX_LINES = 200;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly GoodsReceiptNumberGenerator $numbers,
        private readonly ReceivePurchaseOrderStockLineAction $stockReceipts,
        private readonly ReceiveProcurementAction $salesReceipts,
        private readonly AuditLogger $audit,
        private readonly InventoryCostEngine $costs,
    ) {}

    /**
     * @param  array{received_on?: ?string, supplier_delivery_reference?: ?string, notes?: ?string, client_operation_id?: ?string,
     *     lines: list<array{purchase_order_line_id: int|string, accepted_quantity?: mixed, quarantine_quantity?: mixed,
     *     rejected_quantity?: mixed, rejection_reason?: ?string, note?: ?string, expected_received_quantity?: mixed}>}  $data
     */
    public function execute(User $actor, PurchaseOrder $purchaseOrder, Warehouse $warehouse, array $data): GoodsReceipt
    {
        abort_if(app(SandboxContext::class)->isSandbox() || $purchaseOrder->isSandboxInventory(), 404); // live-only (PUR-05 §3)
        $purchaseOrder->loadMissing(['organization', 'store']);
        $organization = $purchaseOrder->organization;
        abort_unless($this->actorTenantMatches($actor, $organization, $purchaseOrder->store)
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
            && $actor->hasPermission($organization, 'procurement.receive'), 403);
        abort_unless((int) $warehouse->organization_id === (int) $organization->getKey(), 404);

        $input = $this->normalizeLines($data['lines'] ?? null);
        $orgId = (int) $organization->getKey();

        $run = fn (): GoodsReceipt => DB::transaction(function () use ($actor, $organization, $orgId, $purchaseOrder, $warehouse, $data, $input) {
            // Plain read of the sales parents of the lines, re-verified under lock below.
            $plain = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())
                ->whereKey(array_keys($input))->get(['id', 'sales_order_procurement_id']);
            $requirementIds = $plain->pluck('sales_order_procurement_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $requirementParents = SalesOrderProcurement::query()->where('organization_id', $orgId)->whereKey($requirementIds)
                ->get(['id', 'sales_order_id', 'sales_order_line_id']);
            SalesOrder::query()->where('organization_id', $orgId)->whereKey($requirementParents->pluck('sales_order_id')->unique()->sort()->values()->all())
                ->orderBy('id')->lockForUpdate()->get(['id']);
            SalesOrderLine::query()->where('organization_id', $orgId)->whereKey($requirementParents->pluck('sales_order_line_id')->unique()->sort()->values()->all())
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $requirements = SalesOrderProcurement::query()->where('organization_id', $orgId)->whereKey($requirementIds)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // Every purchase order and line a requirement's receipt may touch (its FIFO slots), then this order and its lines.
            $relatedOrderIds = PurchaseOrderLine::query()->where('organization_id', $orgId)->whereIn('sales_order_procurement_id', $requirementIds)
                ->distinct()->pluck('purchase_order_id')->push($purchaseOrder->getKey())->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $orders = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($relatedOrderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $purchaseOrder = $orders->get((int) $purchaseOrder->getKey());
            PurchaseOrderLine::query()->where('organization_id', $orgId)
                ->where(fn ($query) => $query->where('purchase_order_id', $purchaseOrder->getKey())->orWhereIn('sales_order_procurement_id', $requirementIds))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $lines = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())
                ->whereKey(array_keys($input))->get()->keyBy('id');

            $operationId = $data['client_operation_id'] ?? null;
            // CONCURRENCY-FIX-01: a missing operation id was looked up FOR UPDATE: on MySQL that locks the gap of the
            // (organization_id, client_operation_id) unique index, and two first submits with different ids both held that
            // gap and then blocked each other's insert (deadlock). The lookup is now a plain fast path; a retry that
            // commits meanwhile is caught by the unique index and resolved after the rollback (below).
            if ($operationId !== null && ($done = GoodsReceipt::query()->where('organization_id', $orgId)
                ->where('client_operation_id', $operationId)->first()) !== null) {
                if ((int) $done->purchase_order_id !== (int) $purchaseOrder->getKey()) {
                    throw ValidationException::withMessages(['client_operation_id' => 'Cet identifiant d’opération a déjà servi pour une autre commande.']);
                }

                return $done; // retried submit
            }
            if (! $purchaseOrder->status->isReceivable()) {
                throw ValidationException::withMessages(['purchase_order' => 'Cette commande fournisseur n’est pas ouverte à la réception.']);
            }
            $warehouse = Warehouse::query()->where('organization_id', $orgId)->whereKey($warehouse->getKey())->firstOrFail();
            if ($warehouse->status !== WarehouseStatus::Active) {
                throw ValidationException::withMessages(['warehouse_id' => 'Entrepôt de réception inactif.']);
            }
            $receivedOn = ($data['received_on'] ?? null) ?: BusinessTime::today($organization);
            if ($receivedOn > BusinessTime::today($organization)) {
                throw ValidationException::withMessages(['received_on' => 'La date de réception ne peut pas être dans le futur.']);
            }
            $this->validateLines($input, $lines, $requirements);
            // PUR-05 T04: another article is received only through an approved substitution of that line (Q-05-4).
            $substitutions = PurchaseSubstitution::query()->where('organization_id', $orgId)
                ->whereKey(collect($input)->pluck('substitution_id')->filter()->unique()->sort()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $receivedVariant = [];
            foreach ($input as $lineId => $row) {
                $receivedVariant[$lineId] = (int) $lines->get($lineId)->product_variant_id;
                if ($row['substitution_id'] === null) {
                    continue;
                }
                $substitution = $substitutions->get($row['substitution_id']);
                if ($substitution === null || (int) $substitution->purchase_order_line_id !== (int) $lineId || $substitution->status !== PurchaseSubstitutionStatus::Approved) {
                    throw ValidationException::withMessages(["lines.{$row['index']}.purchase_substitution_id" => 'Substitution absente, non validée ou d’une autre ligne.']);
                }
                $remaining = ManagePurchaseSubstitutionAction::remaining($substitution);
                if (Decimal::compare(Decimal::add($row['accepted'], $row['quarantine']), $remaining) > 0) {
                    throw ValidationException::withMessages(["lines.{$row['index']}.accepted_quantity" => "La quantité dépasse la substitution validée ({$remaining})."]);
                }
                $receivedVariant[$lineId] = (int) $substitution->substitute_variant_id;
            }
            // Quarantine does not go through the per-line receipt: same article check (a new article is validated first).
            foreach ($input as $lineId => $row) {
                if (Decimal::compare($row['quarantine'], '0') > 0) {
                    $article = ProductVariant::query()->where('organization_id', $orgId)->whereKey($receivedVariant[$lineId])->with('product')->firstOrFail();
                    if ($article->status !== CatalogStatus::Active || ($article->product !== null && $article->product->status !== CatalogStatus::Active)) {
                        throw ValidationException::withMessages(["lines.{$row['index']}.quarantine_quantity" => 'Validez d’abord l’article (fiche produit active) avant de réceptionner cette ligne.']);
                    }
                }
            }

            $receipt = new GoodsReceipt;
            $receipt->organization_id = $orgId;
            $receipt->store_id = $purchaseOrder->store_id;
            $receipt->purchase_order_id = $purchaseOrder->getKey();
            $receipt->supplier_id = $purchaseOrder->supplier_id;
            $receipt->warehouse_id = $warehouse->getKey();
            $receipt->receipt_number = 'TMP-'.Str::lower(Str::random(28)); // numbered last (sequence lock comes last)
            $receipt->status = GoodsReceiptStatus::Draft;
            $receipt->received_on = $receivedOn;
            $receipt->supplier_delivery_reference = $data['supplier_delivery_reference'] ?? null;
            $receipt->notes = $data['notes'] ?? null;
            $receipt->client_operation_id = $operationId;
            $receipt->created_by_user_id = $actor->getKey();
            $receipt->save();

            // Balances of every accepted article, in canonical order, before any per-line receipt.
            $variants = ProductVariant::query()->where('organization_id', $orgId)->whereKey(array_values(array_unique($receivedVariant)))->get()->keyBy('id');
            $this->balances->lockMany($organization, collect($input)->filter(fn (array $row) => Decimal::compare($row['accepted'], '0') > 0)
                ->map(fn (array $row, int $lineId) => [$warehouse, $variants->get($receivedVariant[$lineId])])->values()->all());
            // PUR-06: cost states of the same articles (level 11), ascending, before any balance changes.
            $this->costs->lockStates($organization, collect($input)->filter(fn (array $row) => Decimal::compare($row['accepted'], '0') > 0)
                ->map(fn (array $row, int $lineId) => $receivedVariant[$lineId])->values());

            $position = 0;
            $summary = [];
            foreach ($input as $lineId => $row) {
                $line = $lines->get($lineId);
                $grnLine = new GoodsReceiptLine;
                $grnLine->organization_id = $orgId;
                $grnLine->goods_receipt_id = $receipt->getKey();
                $grnLine->position = ++$position;
                $grnLine->purchase_order_line_id = $line->getKey();
                $grnLine->ordered_variant_id = $line->product_variant_id;
                $grnLine->received_variant_id = $receivedVariant[$lineId];
                $grnLine->purchase_substitution_id = $row['substitution_id'];
                $grnLine->accepted_quantity = $row['accepted'];
                $grnLine->quarantine_quantity = $row['quarantine'];
                $grnLine->rejected_quantity = $row['rejected'];
                $grnLine->rejection_reason = $row['rejection_reason'];
                $grnLine->note = $row['note'];
                $grnLine->save();

                if (Decimal::compare($row['accepted'], '0') > 0) {
                    $key = 'grn'.$receipt->getKey().'-l'.$line->getKey();
                    $lineData = ['quantity' => $row['accepted'], 'received_on' => $receivedOn, 'client_operation_id' => $key,
                        'supplier_delivery_reference' => $receipt->supplier_delivery_reference, 'notes' => $row['note'] ?? $receipt->notes];
                    if ($line->isForSalesOrder()) {
                        $this->salesReceipts->execute($actor, $requirements->get((int) $line->sales_order_procurement_id), $warehouse,
                            $lineData + ['purchase_order_line_id' => (int) $line->getKey()]);
                    } else {
                        $this->stockReceipts->execute($actor, $purchaseOrder, (int) $line->getKey(), $warehouse, $lineData,
                            $row['substitution_id'] === null ? null : $receivedVariant[$lineId]);
                    }
                    $created = ProcurementReceipt::query()->where('organization_id', $orgId)->where('client_operation_id', $key)->firstOrFail();
                    ProcurementReceipt::query()->where('organization_id', $orgId)->where('inventory_movement_id', $created->inventory_movement_id)
                        ->where('purchase_order_line_id', $line->getKey())->whereNull('goods_receipt_line_id')
                        ->update(['goods_receipt_line_id' => $grnLine->getKey()]);
                }
                if (Decimal::compare($row['quarantine'], '0') > 0) {
                    // Received (the supplier delivered it) but not sellable: outside on_hand until released or written off.
                    $fresh = PurchaseOrderLine::query()->where('organization_id', $orgId)->whereKey($line->getKey())->firstOrFail();
                    $fresh->received_quantity = Decimal::add((string) $fresh->received_quantity, $row['quarantine']);
                    $fresh->save();
                    DB::table('inventory_condition_movements')->insert([
                        'organization_id' => $orgId, 'warehouse_id' => $warehouse->getKey(), 'product_variant_id' => $receivedVariant[$lineId],
                        'customer_return_line_id' => null, 'goods_receipt_line_id' => $grnLine->getKey(), 'condition' => 'quarantine', 'kind' => 'received',
                        'operation_key' => 'grn', 'quantity' => $row['quarantine'], 'inventory_movement_id' => null,
                        'reason' => $row['note'] ?? 'Réception fournisseur en quarantaine', 'performed_by_user_id' => $actor->getKey(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $summary[] = ['line_id' => (int) $line->getKey(), 'position' => (int) $line->position, 'product_variant_id' => $receivedVariant[$lineId], 'purchase_substitution_id' => $row['substitution_id'],
                    'accepted' => $row['accepted'], 'quarantine' => $row['quarantine'], 'rejected' => $row['rejected'], 'rejection_reason' => $row['rejection_reason']];
            }
            // A delivery made only of refused goods receives nothing: the order keeps its status.
            if (collect($input)->contains(fn (array $row) => Decimal::compare(Decimal::add($row['accepted'], $row['quarantine']), '0') > 0)) {
                $this->refreshPurchaseOrderStatus($actor, $orgId, (int) $purchaseOrder->getKey());
            }

            $receipt->receipt_number = $this->numbers->next($organization);
            $receipt->status = GoodsReceiptStatus::Posted;
            $receipt->posted_at = now();
            $receipt->posted_by_user_id = $actor->getKey();
            $receipt->save();

            $this->audit->record('goods_receipt.posted', $actor, $organization, $purchaseOrder->store, $receipt, newValues: [
                'receipt_number' => $receipt->receipt_number, 'purchase_order_id' => $purchaseOrder->getKey(),
                'purchase_order_number' => $purchaseOrder->purchase_order_number, 'warehouse_id' => $warehouse->getKey(),
                'received_on' => $receivedOn, 'supplier_delivery_reference' => $receipt->supplier_delivery_reference, 'lines' => $summary,
            ]);

            return $receipt->refresh();
        });

        try {
            return $run();
        } catch (UniqueConstraintViolationException $exception) {
            // The same operation committed by a concurrent submit: return it, as the fast path does. Any other
            // unique violation is not a retry and is rethrown.
            $operationId = $data['client_operation_id'] ?? null;
            $done = $operationId === null ? null : GoodsReceipt::query()->where('organization_id', $orgId)->where('client_operation_id', $operationId)->first();
            if ($done === null) {
                throw $exception;
            }
            if ((int) $done->purchase_order_id !== (int) $purchaseOrder->getKey()) {
                throw ValidationException::withMessages(['client_operation_id' => 'Cet identifiant d’opération a déjà servi pour une autre commande.']);
            }

            return $done;
        }
    }

    /** @return array<int, array{accepted: string, quarantine: string, rejected: string, rejection_reason: ?string, note: ?string, expected: ?string}> */
    private function normalizeLines(mixed $rows): array
    {
        if (! is_array($rows) || $rows === [] || count($rows) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'Indiquez entre 1 et '.self::MAX_LINES.' lignes reçues.']);
        }
        $input = [];
        foreach (array_values($rows) as $index => $row) {
            $lineId = (int) ($row['purchase_order_line_id'] ?? 0);
            if ($lineId <= 0 || isset($input[$lineId])) {
                throw ValidationException::withMessages(["lines.{$index}.purchase_order_line_id" => 'Ligne de commande absente ou en double.']);
            }
            $quantities = [];
            foreach (['accepted', 'quarantine', 'rejected'] as $field) {
                $raw = $row[$field.'_quantity'] ?? null;
                if ($raw !== null && $raw !== '' && (! is_numeric($raw) || Decimal::compare(Decimal::normalize((string) $raw), '0') < 0)) {
                    throw ValidationException::withMessages(["lines.{$index}.{$field}_quantity" => 'Quantité invalide.']);
                }
                $quantities[$field] = $raw === null || $raw === '' ? '0.0000' : InventoryQuantity::normalize((string) $raw);
            }
            $reason = isset($row['rejection_reason']) ? trim(mb_substr((string) $row['rejection_reason'], 0, 1000)) : '';
            if (Decimal::compare($quantities['rejected'], '0') > 0 && $reason === '') {
                throw ValidationException::withMessages(["lines.{$index}.rejection_reason" => 'Indiquez le motif du refus.']);
            }
            $note = isset($row['note']) ? trim(mb_substr((string) $row['note'], 0, 1000)) : '';
            $expected = isset($row['expected_received_quantity']) && $row['expected_received_quantity'] !== '' ? Decimal::normalize((string) $row['expected_received_quantity']) : null;
            $substitutionId = isset($row['purchase_substitution_id']) && $row['purchase_substitution_id'] !== '' ? (int) $row['purchase_substitution_id'] : null;
            $input[$lineId] = $quantities + ['index' => $index, 'rejection_reason' => $reason === '' ? null : $reason, 'note' => $note === '' ? null : $note,
                'expected' => $expected, 'substitution_id' => $substitutionId];
        }
        if (collect($input)->every(fn (array $row) => Decimal::compare(Decimal::add(Decimal::add($row['accepted'], $row['quarantine']), $row['rejected']), '0') === 0)) {
            throw ValidationException::withMessages(['lines' => 'La réception ne contient aucune quantité.']);
        }

        return $input;
    }

    private function validateLines(array $input, $lines, $requirements): void
    {
        foreach ($input as $lineId => $row) {
            $index = $row['index'];
            $line = $lines->get($lineId);
            if ($line === null) {
                throw ValidationException::withMessages(["lines.{$index}.purchase_order_line_id" => 'Cette ligne n’appartient pas à la commande fournisseur.']);
            }
            if ($line->isForSalesOrder() && ! $requirements->has((int) $line->sales_order_procurement_id)) {
                throw ValidationException::withMessages(['lines' => 'La commande a changé entre-temps. Rechargez la page avant de réceptionner.']);
            }
            if ($row['expected'] !== null && Decimal::compare($row['expected'], (string) $line->received_quantity) !== 0) {
                throw ValidationException::withMessages(["lines.{$index}.accepted_quantity" => 'Une autre réception a été enregistrée entre-temps. Rechargez la page avant de réceptionner.']);
            }
            if ($line->isForSalesOrder() && Decimal::compare($row['quarantine'], '0') > 0) {
                throw ValidationException::withMessages(["lines.{$index}.quarantine_quantity" => 'Une ligne liée à une commande client est acceptée ou refusée, pas mise en quarantaine.']);
            }
            $received = Decimal::add($row['accepted'], $row['quarantine']);
            $open = $line->openQuantity();
            if (Decimal::compare($received, $open) > 0) {
                throw ValidationException::withMessages(["lines.{$index}.accepted_quantity" => "La quantité reçue dépasse la quantité attendue ({$open})."]);
            }
        }
    }
}
