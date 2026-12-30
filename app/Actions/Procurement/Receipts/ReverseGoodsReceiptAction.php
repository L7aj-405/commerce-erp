<?php

namespace App\Actions\Procurement\Receipts;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierReturnStatus;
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
 * PUR-05 T05 (R-13, Q-05-5): reversal of a whole posted goods receipt by compensating entries; history is never rewritten.
 *
 * Accepted stock goes out with one `supplier_receipt_reversal` movement per line (negative, referencing the receipt), the
 * quarantine it held is cancelled with a `reversed` condition row, and the purchase-order lines get their quantities back
 * (open again). Refused when: a supplier invoice (not void) covers more than what would remain received; the accepted
 * goods are no longer available (on_hand − reserved); part of the quarantine was already released, written off or returned;
 * or the receipt holds an accepted sales-order line (its goods are reserved for the customer: reverse it from the order —
 * not supported in PUR-05, documented limitation).
 *
 * Lock order: purchase order → its lines → goods receipt → its lines → supplier invoice lines → balances (canonical pairs)
 * → condition rows.
 */
class ReverseGoodsReceiptAction
{
    use MatchesActorTenant;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly PurchaseOrderLineInvoicing $invoicing,
        private readonly AuditLogger $audit,
        private readonly InventoryCostEngine $costs,
    ) {}

    public function execute(User $actor, GoodsReceipt $receipt, string $reason): GoodsReceipt
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $receipt->loadMissing(['organization', 'store']);
        $organization = $receipt->organization;
        abort_unless($this->actorTenantMatches($actor, $organization, $receipt->store)
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $receipt->store_id)->exists()
            && $actor->hasPermission($organization, 'procurement.receipts.reverse'), 403);
        $reason = trim(mb_substr($reason, 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de l’annulation.']);
        }
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $receipt, $reason) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($receipt->purchase_order_id)->with('store')->lockForUpdate()->firstOrFail();
            $orderLines = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $receipt = GoodsReceipt::query()->where('organization_id', $orgId)->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();
            if ($receipt->status !== GoodsReceiptStatus::Posted) {
                throw ValidationException::withMessages(['receipt' => 'Seule une réception enregistrée peut être annulée.']);
            }
            $lines = GoodsReceiptLine::query()->where('organization_id', $orgId)->where('goods_receipt_id', $receipt->getKey())
                ->orderBy('id')->lockForUpdate()->get();
            $invoiced = $this->invoicing->quantities($orgId, $lines->pluck('purchase_order_line_id')->unique()->map(fn ($id) => (int) $id)->values()->all(), lock: true);

            // Quantity to give back per purchase-order line (several receipt lines may share one).
            $giveBack = [];
            foreach ($lines as $line) {
                $orderLine = $orderLines->get((int) $line->purchase_order_line_id);
                if ($orderLine->isForSalesOrder() && Decimal::compare((string) $line->accepted_quantity, '0') > 0) {
                    throw ValidationException::withMessages(['receipt' => "Ligne {$line->position} : les articles reçus sont réservés pour une commande client ; l’annulation de cette réception n’est pas prise en charge."]);
                }
                $id = (int) $orderLine->getKey();
                $giveBack[$id] = Decimal::add($giveBack[$id] ?? '0', Decimal::add((string) $line->accepted_quantity, (string) $line->quarantine_quantity));
            }
            // PUR-07: goods already sent back to the supplier from this order line cannot leave stock a second time; returns are
            // serialised with this reversal on the PO line locks, the share-locked read sees the latest shipped ones.
            $returned = DB::table('supplier_return_lines as l')
                ->join('supplier_returns as r', fn ($join) => $join->on('r.id', '=', 'l.supplier_return_id')->on('r.organization_id', '=', 'l.organization_id'))
                ->where('l.organization_id', $orgId)->whereIn('l.purchase_order_line_id', array_keys($giveBack))
                ->where('r.status', SupplierReturnStatus::Shipped->value)->sharedLock()->value('r.return_number');
            if ($returned !== null) {
                throw ValidationException::withMessages(['receipt' => "Le retour fournisseur {$returned} a été expédié sur cette commande : la réception ne peut plus être annulée. Corrigez par un retour ou un ajustement."]);
            }
            foreach ($giveBack as $id => $quantity) {
                $remaining = Decimal::subtract((string) $orderLines->get($id)->received_quantity, $quantity);
                if (Decimal::compare($invoiced[$id]['non_void'] ?? '0', $remaining) > 0) {
                    throw ValidationException::withMessages(['receipt' => "Ligne de commande {$orderLines->get($id)->position} : une facture fournisseur couvre déjà ces quantités. Annulez ou corrigez d’abord la facture."]);
                }
            }

            $warehouse = Warehouse::query()->where('organization_id', $orgId)->whereKey($receipt->warehouse_id)->firstOrFail();
            $accepted = $lines->filter(fn (GoodsReceiptLine $line) => Decimal::compare((string) $line->accepted_quantity, '0') > 0);
            $variants = ProductVariant::query()->where('organization_id', $orgId)->whereKey($accepted->pluck('received_variant_id')->unique()->values()->all())->get()->keyBy('id');
            $balances = $this->balances->lockMany($organization, $accepted->map(fn (GoodsReceiptLine $line) => [$warehouse, $variants->get((int) $line->received_variant_id)])->values()->all());
            $this->costs->lockStates($organization, $accepted->pluck('received_variant_id')); // PUR-06: level 11, ascending

            $conditions = DB::table('inventory_condition_movements')->where('organization_id', $orgId)->whereIn('goods_receipt_line_id', $lines->pluck('id')->all())
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($lines as $line) {
                $rows = $conditions->where('goods_receipt_line_id', $line->id);
                if ($rows->contains(fn ($row) => $row->kind !== 'received')) {
                    throw ValidationException::withMessages(['receipt' => "Ligne {$line->position} : une partie de la quarantaine a déjà été traitée (remise en stock, perte ou retour) ; l’annulation est impossible."]);
                }
            }

            $summary = [];
            foreach ($lines as $line) {
                $acceptedQty = InventoryQuantity::normalize((string) $line->accepted_quantity);
                $quarantineQty = InventoryQuantity::normalize((string) $line->quarantine_quantity);
                $movementId = null;
                if (Decimal::compare($acceptedQty, '0') > 0) {
                    $balance = $balances[$warehouse->getKey().':'.$line->received_variant_id];
                    if (InventoryQuantity::compare(InventoryQuantity::subtract($balance->on_hand, $balance->reserved), $acceptedQty) < 0) {
                        throw ValidationException::withMessages(['receipt' => "Ligne {$line->position} : le stock disponible ne couvre plus la quantité reçue (déjà vendue, réservée ou transférée)."]);
                    }
                    $before = $balance->on_hand;
                    $after = InventoryQuantity::subtract($before, $acceptedQty);
                    $movement = new InventoryMovement;
                    $movement->organization_id = $orgId;
                    $movement->warehouse_id = $warehouse->getKey();
                    $movement->product_variant_id = $line->received_variant_id;
                    $movement->movement_type = InventoryMovementType::SupplierReceiptReversal;
                    $movement->quantity = '-'.$acceptedQty;
                    $movement->quantity_before = $before;
                    $movement->quantity_after = $after;
                    $movement->reference_type = GoodsReceipt::class;
                    $movement->reference_id = $receipt->getKey();
                    $movement->reference = $receipt->receipt_number;
                    $movement->reason = "Annulation de la réception {$receipt->receipt_number} : {$reason}";
                    $movement->occurred_at = now()->toDateString();
                    $movement->performed_by_user_id = $actor->getKey();
                    $movement->metadata = ['purchase_order_id' => $purchaseOrder->getKey(), 'purchase_order_line_ids' => [(int) $line->purchase_order_line_id],
                        'goods_receipt_line_id' => (int) $line->getKey()];
                    $movement->save();
                    // PUR-06 (D-C3 rule): out at the average, variance against the line's receipt cost recorded as expense.
                    $this->costs->recordMovement($movement, CostBasis::reversalOf($orderLines->get((int) $line->purchase_order_line_id)), $actor);
                    $balance->on_hand = $after;
                    $balance->save();
                    $movementId = (int) $movement->getKey();
                }
                if (Decimal::compare($quarantineQty, '0') > 0) {
                    DB::table('inventory_condition_movements')->insert([
                        'organization_id' => $orgId, 'warehouse_id' => $warehouse->getKey(), 'product_variant_id' => $line->received_variant_id,
                        'customer_return_line_id' => null, 'goods_receipt_line_id' => $line->getKey(), 'condition' => 'quarantine', 'kind' => 'reversed',
                        'operation_key' => 'reversal', 'quantity' => '-'.$quarantineQty, 'inventory_movement_id' => null,
                        'reason' => "Annulation de la réception {$receipt->receipt_number}", 'performed_by_user_id' => $actor->getKey(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $summary[] = ['line_id' => (int) $line->getKey(), 'purchase_order_line_id' => (int) $line->purchase_order_line_id,
                    'accepted' => $acceptedQty, 'quarantine' => $quarantineQty, 'movement_id' => $movementId];
            }
            foreach ($giveBack as $id => $quantity) {
                $orderLine = $orderLines->get($id);
                $orderLine->received_quantity = Decimal::subtract((string) $orderLine->received_quantity, $quantity);
                $orderLine->save();
            }

            // Status back from the remaining quantities (nothing received and nothing closed → ordered again).
            $old = $purchaseOrder->status;
            $fresh = $orderLines->values();
            $anyReceived = $fresh->contains(fn (PurchaseOrderLine $line) => Decimal::compare((string) $line->received_quantity, '0') > 0
                || Decimal::compare((string) $line->closed_quantity, '0') > 0);
            $complete = $fresh->every(fn (PurchaseOrderLine $line) => Decimal::compare($line->openQuantity(), '0') <= 0);
            $purchaseOrder->status = $complete ? PurchaseOrderStatus::Received : ($anyReceived ? PurchaseOrderStatus::PartiallyReceived : PurchaseOrderStatus::Ordered);
            $purchaseOrder->save();

            $receipt->status = GoodsReceiptStatus::Reversed;
            $receipt->reversed_at = now();
            $receipt->reversed_by_user_id = $actor->getKey();
            $receipt->reversal_reason = $reason;
            $receipt->save();

            $this->audit->record('goods_receipt.reversed', $actor, $organization, $purchaseOrder->store, $receipt,
                oldValues: ['status' => GoodsReceiptStatus::Posted->value, 'purchase_order_status' => $old->value],
                newValues: ['receipt_number' => $receipt->receipt_number, 'purchase_order_number' => $purchaseOrder->purchase_order_number,
                    'purchase_order_status' => $purchaseOrder->status->value, 'reason' => $reason, 'lines' => $summary]);

            return $receipt->refresh();
        });
    }
}
