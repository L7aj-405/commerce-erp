<?php

namespace App\Actions\Procurement\Returns;

use App\Actions\Procurement\Returns\Concerns\AuthorizesSupplierReturn;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierReturnLineSource;
use App\Enums\SupplierReturnResolution;
use App\Enums\SupplierReturnStatus;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryMovement;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Services\Procurement\PurchaseOrderLineInvoicing;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-07 T02 (R-17, D-C3): ship a supplier-return draft. Nothing in the original purchase is rewritten.
 *
 * - stock line: one `supplier_return` movement (on_hand −) valued at the current average; the entry keeps the PO line and
 *   its receipt cost, the variance is the entry's expense (as a GRN reversal);
 * - quarantine line: a `returned` condition row on the goods-receipt line (no stock value: P6-4);
 * - resolution `replacement` reopens the PO line (received −= q); `credit` keeps it received and waits for a credit note.
 *
 * Guards (P7-2): Σ quantities ≤ what the PO line still has to return (received − credit-resolution returns already
 * shipped); stock ≤ on_hand − reserved; quarantine ≤ what the receipt line still holds; a replacement may not leave a
 * supplier invoice covering more than what remains received.
 *
 * Lock order: purchase order → its lines → goods-receipt lines (quarantine) → the return → its lines → supplier invoice
 * lines → balances (canonical pairs) → cost states → condition rows.
 */
class ShipSupplierReturnAction
{
    use AuthorizesSupplierReturn;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly PurchaseOrderLineInvoicing $invoicing,
        private readonly InventoryCostEngine $costs,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $actor, SupplierReturn $return): SupplierReturn
    {
        $return->loadMissing(['organization', 'store']);
        $organization = $return->organization;
        $this->authorizeSupplierDocument($actor, $organization, $return->store, 'procurement.returns.manage');
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $return) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($return->purchase_order_id)->with('store')->lockForUpdate()->firstOrFail();
            $orderLines = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $grnLineIds = SupplierReturnLine::query()->where('organization_id', $orgId)->where('supplier_return_id', $return->getKey())
                ->whereNotNull('goods_receipt_line_id')->pluck('goods_receipt_line_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($grnLineIds !== []) {
                GoodsReceiptLine::query()->where('organization_id', $orgId)->whereKey($grnLineIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $return = SupplierReturn::query()->where('organization_id', $orgId)->whereKey($return->getKey())->lockForUpdate()->firstOrFail();
            if ($return->status !== SupplierReturnStatus::Draft) {
                throw ValidationException::withMessages(['supplier_return' => 'Ce retour a déjà été expédié ou abandonné.']);
            }
            $lines = SupplierReturnLine::query()->where('organization_id', $orgId)->where('supplier_return_id', $return->getKey())
                ->orderBy('position')->lockForUpdate()->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['supplier_return' => 'Ce retour n’a aucune ligne.']);
            }
            if ($lines->contains(fn (SupplierReturnLine $line) => ! $orderLines->has((int) $line->purchase_order_line_id))) {
                throw ValidationException::withMessages(['supplier_return' => 'Une ligne ne correspond plus à la commande.']);
            }

            // P7-2 per PO line. Share-locked read: the snapshot of a plain read may predate a return shipped while we waited.
            $lineIds = $orderLines->keys()->map(fn ($id) => (int) $id)->all();
            $creditShipped = DB::table('supplier_return_lines as l')
                ->join('supplier_returns as r', fn ($join) => $join->on('r.id', '=', 'l.supplier_return_id')->on('r.organization_id', '=', 'l.organization_id'))
                ->where('l.organization_id', $orgId)->whereIn('l.purchase_order_line_id', $lineIds)
                ->where('r.status', SupplierReturnStatus::Shipped->value)->where('l.resolution', SupplierReturnResolution::Credit->value)
                ->sharedLock()->get(['l.purchase_order_line_id', 'l.quantity'])
                ->groupBy('purchase_order_line_id')->map(fn ($rows) => $rows->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->quantity), '0'));
            $invoiced = $this->invoicing->quantities($orgId, $lines->pluck('purchase_order_line_id')->unique()->map(fn ($id) => (int) $id)->values()->all(), lock: true);
            $perLine = [];
            $replacementPerLine = [];
            foreach ($lines as $line) {
                $id = (int) $line->purchase_order_line_id;
                $perLine[$id] = Decimal::add($perLine[$id] ?? '0', (string) $line->quantity);
                if ($line->resolution === SupplierReturnResolution::Replacement) {
                    $replacementPerLine[$id] = Decimal::add($replacementPerLine[$id] ?? '0', (string) $line->quantity);
                }
            }
            foreach ($perLine as $id => $quantity) {
                $orderLine = $orderLines->get($id);
                $returnable = Decimal::subtract((string) $orderLine->received_quantity, (string) ($creditShipped->get($id) ?? '0'));
                if (Decimal::compare($quantity, $returnable) > 0) {
                    $returnable = InventoryQuantity::normalize(Decimal::compare($returnable, '0') > 0 ? $returnable : '0');
                    throw ValidationException::withMessages(['supplier_return' => "Ligne de commande {$orderLine->position} : on ne peut retourner que {$returnable} (quantité reçue, déduction faite des retours déjà expédiés)."]);
                }
                if (isset($replacementPerLine[$id])) {
                    $remaining = Decimal::subtract((string) $orderLine->received_quantity, $replacementPerLine[$id]);
                    if (Decimal::compare($invoiced[$id]['non_void'] ?? '0', $remaining) > 0) {
                        throw ValidationException::withMessages(['supplier_return' => "Ligne de commande {$orderLine->position} : une facture fournisseur couvre déjà ces quantités ; choisissez un avoir plutôt qu’un remplacement, ou corrigez la facture."]);
                    }
                }
            }

            $warehouse = Warehouse::query()->where('organization_id', $orgId)->whereKey($return->warehouse_id)->firstOrFail();
            $stockLines = $lines->filter(fn (SupplierReturnLine $line) => $line->source === SupplierReturnLineSource::Stock);
            $variants = ProductVariant::query()->where('organization_id', $orgId)->whereKey($stockLines->pluck('product_variant_id')->unique()->values()->all())->get()->keyBy('id');
            $balances = $stockLines->isEmpty() ? [] : $this->balances->lockMany($organization, $stockLines->map(fn (SupplierReturnLine $line) => [$warehouse, $variants->get((int) $line->product_variant_id)])->values()->all());
            $this->costs->lockStates($organization, $stockLines->pluck('product_variant_id')); // level 11, ascending
            foreach ($stockLines->groupBy('product_variant_id') as $variantId => $group) {
                $balance = $balances[$warehouse->getKey().':'.$variantId];
                $needed = $group->reduce(fn (string $sum, SupplierReturnLine $line) => Decimal::add($sum, (string) $line->quantity), '0');
                if (InventoryQuantity::compare(InventoryQuantity::subtract($balance->on_hand, $balance->reserved), InventoryQuantity::normalize($needed)) < 0) {
                    $sku = $variants->get((int) $variantId)?->sku;
                    throw ValidationException::withMessages(['supplier_return' => "Article {$sku} : le stock disponible de l’entrepôt (hors réservations) ne couvre pas la quantité à retourner."]);
                }
            }

            $conditions = $grnLineIds === [] ? collect() : DB::table('inventory_condition_movements')->where('organization_id', $orgId)->whereIn('goods_receipt_line_id', $grnLineIds)
                ->orderBy('id')->lockForUpdate()->get(['goods_receipt_line_id', 'quantity']);
            foreach ($lines->where('source', SupplierReturnLineSource::Quarantine)->groupBy('goods_receipt_line_id') as $grnLineId => $group) {
                $held = $conditions->where('goods_receipt_line_id', (int) $grnLineId)->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->quantity), '0');
                $needed = $group->reduce(fn (string $sum, SupplierReturnLine $line) => Decimal::add($sum, (string) $line->quantity), '0');
                if (Decimal::compare($needed, $held) > 0) {
                    $held = InventoryQuantity::normalize(Decimal::compare($held, '0') > 0 ? $held : '0');
                    throw ValidationException::withMessages(['supplier_return' => "Ligne {$group->first()->position} : la quarantaine de cette réception ne contient plus que {$held}."]);
                }
            }

            $summary = [];
            foreach ($lines as $line) {
                $orderLine = $orderLines->get((int) $line->purchase_order_line_id);
                $quantity = InventoryQuantity::normalize((string) $line->quantity);
                $movementId = null;
                if ($line->source === SupplierReturnLineSource::Stock) {
                    $balance = $balances[$warehouse->getKey().':'.$line->product_variant_id];
                    $before = $balance->on_hand;
                    $after = InventoryQuantity::subtract($before, $quantity);
                    $movement = new InventoryMovement;
                    $movement->organization_id = $orgId;
                    $movement->warehouse_id = $warehouse->getKey();
                    $movement->product_variant_id = $line->product_variant_id;
                    $movement->movement_type = InventoryMovementType::SupplierReturn;
                    $movement->quantity = '-'.$quantity;
                    $movement->quantity_before = $before;
                    $movement->quantity_after = $after;
                    $movement->reference_type = SupplierReturn::class;
                    $movement->reference_id = $return->getKey();
                    $movement->reference = $return->return_number;
                    $movement->reason = "Retour fournisseur {$return->return_number} : {$return->reason}";
                    $movement->occurred_at = now()->toDateString();
                    $movement->performed_by_user_id = $actor->getKey();
                    $movement->metadata = ['purchase_order_id' => $purchaseOrder->getKey(), 'purchase_order_line_ids' => [(int) $orderLine->getKey()],
                        'supplier_return_line_id' => (int) $line->getKey(), 'resolution' => $line->resolution->value];
                    $movement->save();
                    // D-C3: out at the current average; receipt cost of the PO line kept, variance recorded as expense.
                    $this->costs->recordMovement($movement, CostBasis::reversalOf($orderLine), $actor);
                    $balance->on_hand = $after;
                    $balance->save();
                    $movementId = (int) $movement->getKey();
                    $line->inventory_movement_id = $movementId;
                    $line->save();
                } else {
                    DB::table('inventory_condition_movements')->insert([
                        'organization_id' => $orgId, 'warehouse_id' => $warehouse->getKey(), 'product_variant_id' => $line->product_variant_id,
                        'customer_return_line_id' => null, 'goods_receipt_line_id' => $line->goods_receipt_line_id, 'supplier_return_line_id' => $line->getKey(),
                        'condition' => 'quarantine', 'kind' => 'returned', 'operation_key' => 'srt:'.$line->getKey(), 'quantity' => '-'.$quantity,
                        'inventory_movement_id' => null, 'reason' => "Retour fournisseur {$return->return_number}", 'performed_by_user_id' => $actor->getKey(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if ($line->resolution === SupplierReturnResolution::Replacement) {
                    $orderLine->received_quantity = Decimal::subtract((string) $orderLine->received_quantity, $quantity);
                    $orderLine->save();
                }
                $summary[] = ['line_id' => (int) $line->getKey(), 'purchase_order_line_id' => (int) $orderLine->getKey(), 'product_variant_id' => (int) $line->product_variant_id,
                    'source' => $line->source->value, 'resolution' => $line->resolution->value, 'quantity' => $quantity, 'movement_id' => $movementId];
            }

            $oldStatus = $purchaseOrder->status;
            if ($replacementPerLine !== [] && in_array($purchaseOrder->status, [PurchaseOrderStatus::Received, PurchaseOrderStatus::PartiallyReceived], true)) {
                // Replaced quantities are open again; nothing received nor closed any more → ordered.
                $fresh = $orderLines->values();
                $anyReceived = $fresh->contains(fn (PurchaseOrderLine $other) => Decimal::compare((string) $other->received_quantity, '0') > 0
                    || Decimal::compare((string) $other->closed_quantity, '0') > 0);
                $complete = $fresh->every(fn (PurchaseOrderLine $other) => Decimal::compare($other->openQuantity(), '0') <= 0);
                $purchaseOrder->status = $complete ? PurchaseOrderStatus::Received : ($anyReceived ? PurchaseOrderStatus::PartiallyReceived : PurchaseOrderStatus::Ordered);
                $purchaseOrder->save();
            }

            $return->status = SupplierReturnStatus::Shipped;
            $return->shipped_at = now();
            $return->shipped_by_user_id = $actor->getKey();
            $return->row_version = (int) $return->row_version + 1;
            $return->save();

            $this->audit->record('supplier_return.shipped', $actor, $organization, $purchaseOrder->store, $return,
                oldValues: ['status' => SupplierReturnStatus::Draft->value, 'purchase_order_status' => $oldStatus->value],
                newValues: ['return_number' => $return->return_number, 'purchase_order_number' => $purchaseOrder->purchase_order_number,
                    'purchase_order_status' => $purchaseOrder->status->value, 'lines' => $summary]);

            return $return->refresh();
        });
    }
}
