<?php

namespace App\Actions\Procurement\Receipts;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryMovement;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Services\Procurement\PurchaseOrderLineInvoicing;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-05 T03 (P-28, P-29, Q-05-6): decision on goods a supplier delivery left in quarantine.
 *
 * - release: the goods become sellable — one `supplier_receipt` movement (on_hand +) referencing the goods receipt;
 * - write_off: the loss is recorded in the condition ledger only, no on_hand movement (P-29, as for customer returns);
 *   needs `inventory.adjust`;
 * - return: the goods go back to the supplier — the purchase-order line gets the quantity back (open again), refused when
 *   a supplier invoice (not void) would exceed what remains received.
 * The held balance of the receipt line can never go negative; an operation key makes a retried submit a no-op.
 *
 * Lock order: purchase order → its line → goods receipt → its line → supplier invoice lines → balance → condition rows.
 */
class ResolveSupplierQuarantineAction
{
    use MatchesActorTenant;

    public const DECISIONS = ['release', 'write_off', 'return'];

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly PurchaseOrderLineInvoicing $invoicing,
        private readonly AuditLogger $audit,
        private readonly InventoryCostEngine $costs,
    ) {}

    public function execute(User $actor, GoodsReceiptLine $line, string $decision, mixed $quantity, ?string $reason, string $operationKey): GoodsReceiptLine
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        if (! in_array($decision, self::DECISIONS, true)) {
            throw ValidationException::withMessages(['decision' => 'Décision inconnue.']);
        }
        $receipt = GoodsReceipt::query()->where('organization_id', $line->organization_id)->whereKey($line->goods_receipt_id)->with(['organization', 'store'])->firstOrFail();
        $organization = $receipt->organization;
        abort_unless($this->actorTenantMatches($actor, $organization, $receipt->store)
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $receipt->store_id)->exists()
            && $actor->hasPermission($organization, 'procurement.receive')
            && ($decision !== 'write_off' || $actor->hasPermission($organization, 'inventory.adjust')), 403);
        if (! is_numeric($quantity) || Decimal::compare(Decimal::normalize((string) $quantity), '0') <= 0) {
            throw ValidationException::withMessages(['quantity' => 'La quantité doit être positive.']);
        }
        $quantity = InventoryQuantity::normalize((string) $quantity);
        $reason = $reason === null ? '' : trim(mb_substr($reason, 0, 1000));
        if ($decision !== 'release' && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif.']);
        }
        $operationKey = mb_substr($operationKey, 0, 64);
        $orgId = (int) $organization->getKey();
        $kind = ['release' => 'released', 'write_off' => 'written_off', 'return' => 'returned'][$decision];

        return DB::transaction(function () use ($actor, $organization, $orgId, $receipt, $line, $decision, $kind, $quantity, $reason, $operationKey) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($receipt->purchase_order_id)->with('store')->lockForUpdate()->firstOrFail();
            $orderLine = PurchaseOrderLine::query()->where('organization_id', $orgId)->whereKey($line->purchase_order_line_id)->lockForUpdate()->firstOrFail();
            $receipt = GoodsReceipt::query()->where('organization_id', $orgId)->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();
            $line = GoodsReceiptLine::query()->where('organization_id', $orgId)->whereKey($line->getKey())->lockForUpdate()->firstOrFail();
            if ($receipt->status !== GoodsReceiptStatus::Posted) {
                throw ValidationException::withMessages(['receipt' => 'Cette réception n’est pas (ou plus) enregistrée.']);
            }
            $invoiced = $decision === 'return' ? ($this->invoicing->quantities($orgId, [(int) $orderLine->getKey()], lock: true)[$orderLine->getKey()]['non_void'] ?? '0') : '0';
            $warehouse = Warehouse::query()->where('organization_id', $orgId)->whereKey($receipt->warehouse_id)->firstOrFail();
            $variant = ProductVariant::query()->where('organization_id', $orgId)->whereKey($line->received_variant_id)->firstOrFail();
            $balance = $decision === 'release' ? $this->balances->lock($organization, $warehouse, $variant) : null;

            $rows = DB::table('inventory_condition_movements')->where('organization_id', $orgId)->where('goods_receipt_line_id', $line->getKey())
                ->orderBy('id')->lockForUpdate()->get(['kind', 'operation_key', 'quantity']);
            if ($rows->contains(fn ($row) => $row->kind === $kind && $row->operation_key === $operationKey)) {
                return $line; // retried submit
            }
            $held = $rows->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->quantity), '0');
            if (Decimal::compare($quantity, $held) > 0) {
                $held = InventoryQuantity::normalize($held);
                throw ValidationException::withMessages(['quantity' => "La quantité dépasse la quarantaine restante ({$held})."]);
            }

            $movementId = null;
            if ($decision === 'release') {
                $before = $balance->on_hand;
                $after = InventoryQuantity::add($before, $quantity);
                $movement = new InventoryMovement;
                $movement->organization_id = $orgId;
                $movement->warehouse_id = $warehouse->getKey();
                $movement->product_variant_id = $variant->getKey();
                $movement->movement_type = InventoryMovementType::SupplierReceipt;
                $movement->quantity = $quantity;
                $movement->quantity_before = $before;
                $movement->quantity_after = $after;
                $movement->reference_type = GoodsReceipt::class;
                $movement->reference_id = $receipt->getKey();
                $movement->reference = $receipt->receipt_number;
                $movement->reason = "Sortie de quarantaine {$receipt->receipt_number}".($reason !== '' ? " : {$reason}" : '');
                $movement->occurred_at = now()->toDateString();
                $movement->performed_by_user_id = $actor->getKey();
                $movement->metadata = ['purchase_order_id' => $purchaseOrder->getKey(), 'purchase_order_line_ids' => [(int) $orderLine->getKey()], 'goods_receipt_line_id' => (int) $line->getKey()];
                $movement->save();
                // PUR-06 (P6-4): quarantine enters the valuation only now, at the PO line price; then invoice matching.
                $this->costs->recordMovement($movement, CostBasis::purchase($orderLine->setRelation('purchaseOrder', $purchaseOrder)), $actor);
                $this->costs->matchPurchaseLine($orderLine, $actor, [(int) $variant->getKey()]);
                $balance->on_hand = $after;
                $balance->save();
                $movementId = (int) $movement->getKey();
            }
            if ($decision === 'return') {
                $remaining = Decimal::subtract((string) $orderLine->received_quantity, $quantity);
                if (Decimal::compare($invoiced, $remaining) > 0) {
                    throw ValidationException::withMessages(['quantity' => 'Une facture fournisseur couvre déjà ces quantités. Corrigez d’abord la facture.']);
                }
                $orderLine->received_quantity = $remaining;
                $orderLine->save();
                if (in_array($purchaseOrder->status, [PurchaseOrderStatus::Received, PurchaseOrderStatus::PartiallyReceived], true)) {
                    // The returned quantity is open again; nothing received nor closed any more → ordered.
                    $orderLines = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())->get();
                    $anyReceived = $orderLines->contains(fn (PurchaseOrderLine $other) => Decimal::compare((string) $other->received_quantity, '0') > 0
                        || Decimal::compare((string) $other->closed_quantity, '0') > 0);
                    $purchaseOrder->status = $anyReceived ? PurchaseOrderStatus::PartiallyReceived : PurchaseOrderStatus::Ordered;
                    $purchaseOrder->save();
                }
            }

            DB::table('inventory_condition_movements')->insert([
                'organization_id' => $orgId, 'warehouse_id' => $warehouse->getKey(), 'product_variant_id' => $variant->getKey(),
                'customer_return_line_id' => null, 'goods_receipt_line_id' => $line->getKey(), 'condition' => 'quarantine', 'kind' => $kind,
                'operation_key' => $operationKey, 'quantity' => '-'.$quantity, 'inventory_movement_id' => $movementId,
                'reason' => $reason === '' ? null : $reason, 'performed_by_user_id' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            $this->audit->record('supplier_quarantine.'.['release' => 'released', 'write_off' => 'written_off', 'return' => 'returned'][$decision],
                $actor, $organization, $purchaseOrder->store, $receipt, newValues: [
                    'receipt_number' => $receipt->receipt_number, 'goods_receipt_line_id' => $line->getKey(), 'purchase_order_line_id' => $orderLine->getKey(),
                    'product_variant_id' => $variant->getKey(), 'quantity' => $quantity, 'reason' => $reason === '' ? null : $reason, 'movement_id' => $movementId,
                    'held_after' => InventoryQuantity::normalize(Decimal::subtract($held, $quantity)),
                ]);

            return $line;
        });
    }
}
