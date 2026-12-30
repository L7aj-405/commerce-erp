<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\RefreshesPurchaseOrderReceiptStatus;
use App\Enums\CatalogStatus;
use App\Enums\InventoryMovementType;
use App\Enums\WarehouseStatus;
use App\Models\InventoryMovement;
use App\Models\ProcurementReceipt;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T04 (P-02, D-B1): receipt of a stock or new-product purchase-order line.
 *
 * The goods enter the chosen warehouse as free (available) stock: one SupplierReceipt movement, no reservation, no sales
 * order. A new-product line is received only once its article has been validated (variant active). Lock order (canonical):
 * purchase order → its lines → balance; a client operation id makes a retried submit a no-op and an expected received
 * quantity refuses a receipt prepared on stale figures. Sales-order lines keep going through ReceiveProcurementAction.
 */
class ReceivePurchaseOrderStockLineAction
{
    use MatchesActorTenant;
    use RefreshesPurchaseOrderReceiptStatus;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly AuditLogger $audit,
        private readonly InventoryCostEngine $costs,
    ) {}

    /**
     * @param  array{quantity?: mixed, received_on?: ?string, supplier_delivery_reference?: ?string, notes?: ?string,
     *     client_operation_id?: ?string, expected_received_quantity?: mixed}  $data
     */
    /**
     * $receivedVariantId: PUR-05 T04 only — the substitute article of an approved substitution, checked by the goods
     * receipt that passes it (never taken from a request); null = the ordered article.
     */
    public function execute(User $actor, PurchaseOrder $purchaseOrder, int $lineId, Warehouse $warehouse, array $data = [], ?int $receivedVariantId = null): ProcurementReceipt
    {
        abort_unless($purchaseOrder->isSandboxInventory() === app(SandboxContext::class)->isSandbox(), 404);
        $purchaseOrder->loadMissing(['organization', 'store']);
        $organization = $purchaseOrder->organization;
        abort_unless($this->actorTenantMatches($actor, $organization, $purchaseOrder->store)
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
            && $actor->hasPermission($organization, 'procurement.receive'), 403);
        abort_unless((int) $warehouse->organization_id === (int) $organization->getKey(), 404);

        $run = fn (): ProcurementReceipt => DB::transaction(function () use ($actor, $organization, $purchaseOrder, $lineId, $warehouse, $data, $receivedVariantId) {
            $operationId = $data['client_operation_id'] ?? null;
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $organization->getKey())->whereKey($purchaseOrder->getKey())
                ->with(['organization', 'store', 'supplier'])->lockForUpdate()->firstOrFail();
            $line = PurchaseOrderLine::query()->where('organization_id', $organization->getKey())->where('purchase_order_id', $purchaseOrder->getKey())
                ->whereKey($lineId)->lockForUpdate()->firstOrFail();
            // CONCURRENCY-FIX-01: a missing operation id was looked up FOR UPDATE: on MySQL that locks the gap of the
            // (organization_id, client_operation_id) unique index, and two first submits with different ids both held that
            // gap and then blocked each other's insert (deadlock). The lookup is now a plain fast path; a retry that
            // commits meanwhile is caught by the unique index and resolved after the rollback (below).
            if ($operationId !== null && ($done = ProcurementReceipt::query()->where('organization_id', $organization->getKey())
                ->where('client_operation_id', $operationId)->first()) !== null) {
                return $done; // retried submit
            }
            if ($line->isForSalesOrder()) {
                throw ValidationException::withMessages(['purchase_order_line_id' => 'Cette ligne est liée à une commande client : réceptionnez-la depuis son besoin.']);
            }
            if (! $purchaseOrder->status->isReceivable()) {
                throw ValidationException::withMessages(['purchase_order' => 'Cette commande fournisseur n’est pas ouverte à la réception.']);
            }
            if (isset($data['expected_received_quantity']) && $data['expected_received_quantity'] !== ''
                && Decimal::compare(Decimal::normalize((string) $data['expected_received_quantity']), (string) $line->received_quantity) !== 0) {
                throw ValidationException::withMessages(['quantity' => 'Une autre réception a été enregistrée entre-temps. Rechargez la page avant de réceptionner.']);
            }
            $variant = ProductVariant::query()->where('organization_id', $organization->getKey())->whereKey($receivedVariantId ?? $line->product_variant_id)->with('product')->firstOrFail();
            if ($variant->status !== CatalogStatus::Active || ($variant->product !== null && $variant->product->status !== CatalogStatus::Active)) {
                throw ValidationException::withMessages(['purchase_order_line_id' => 'Validez d’abord l’article (fiche produit active) avant de réceptionner cette ligne.']);
            }
            $warehouse = Warehouse::query()->where('organization_id', $organization->getKey())->whereKey($warehouse->getKey())->firstOrFail();
            if ($warehouse->status !== WarehouseStatus::Active) {
                throw ValidationException::withMessages(['warehouse_id' => 'Entrepôt de réception inactif.']);
            }

            $open = $line->openQuantity();
            if (Decimal::compare($open, '0') <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Rien ne reste à réceptionner sur cette ligne.']);
            }
            $quantity = isset($data['quantity']) && $data['quantity'] !== '' ? InventoryQuantity::normalize((string) $data['quantity']) : $open;
            if (Decimal::compare($quantity, '0') <= 0) {
                throw ValidationException::withMessages(['quantity' => 'La quantité reçue doit être positive.']);
            }
            if (Decimal::compare($quantity, $open) > 0) {
                throw ValidationException::withMessages(['quantity' => "La quantité reçue dépasse la quantité attendue ({$open})."]);
            }
            $receivedOn = ($data['received_on'] ?? null) ?: BusinessTime::today($organization);
            if ($receivedOn > BusinessTime::today($organization)) {
                throw ValidationException::withMessages(['received_on' => 'La date de réception ne peut pas être dans le futur.']);
            }

            $balance = $this->balances->lock($organization, $warehouse, $variant);
            $before = $balance->on_hand;
            $after = InventoryQuantity::add($before, $quantity);
            $movement = new InventoryMovement;
            $movement->organization_id = $organization->getKey();
            $movement->warehouse_id = $warehouse->getKey();
            $movement->product_variant_id = $variant->getKey();
            $movement->movement_type = InventoryMovementType::SupplierReceipt;
            $movement->quantity = $quantity;
            $movement->quantity_before = $before;
            $movement->quantity_after = $after;
            $movement->reference_type = PurchaseOrder::class;
            $movement->reference_id = $purchaseOrder->getKey();
            $movement->reference = $purchaseOrder->purchase_order_number;
            $movement->reason = "Réception fournisseur {$purchaseOrder->purchase_order_number}";
            $movement->occurred_at = $receivedOn; // PUR-05 R-15: effective date of the delivery
            $movement->performed_by_user_id = $actor->getKey();
            $movement->metadata = array_filter([
                'supplier_id' => $purchaseOrder->supplier_id, 'purchase_order_line_ids' => [(int) $line->getKey()],
                'demand_type' => $line->demand_type?->value, 'supplier_delivery_reference' => $data['supplier_delivery_reference'] ?? null,
            ], fn ($value) => $value !== null);
            $movement->save();
            // PUR-06: valued at the PO line net price (rate snapshot), then matched against approved invoice prices.
            $this->costs->recordMovement($movement, CostBasis::purchase($line->setRelation('purchaseOrder', $purchaseOrder)), $actor);
            $this->costs->matchPurchaseLine($line, $actor, [(int) $variant->getKey()]);
            $balance->on_hand = $after;
            $balance->save();

            $receipt = new ProcurementReceipt;
            $receipt->organization_id = $organization->getKey();
            $receipt->sales_order_procurement_id = null;
            $receipt->purchase_order_line_id = $line->getKey();
            $receipt->demand_type = $line->demand_type;
            $receipt->warehouse_id = $warehouse->getKey();
            $receipt->quantity = $quantity;
            $receipt->received_on = $receivedOn;
            $receipt->supplier_delivery_reference = $data['supplier_delivery_reference'] ?? null;
            $receipt->notes = $data['notes'] ?? null;
            $receipt->inventory_movement_id = $movement->getKey();
            $receipt->inventory_reservation_id = null;
            $receipt->client_operation_id = $operationId;
            $receipt->received_by_user_id = $actor->getKey();
            $receipt->save();

            $line->received_quantity = Decimal::add((string) $line->received_quantity, $quantity);
            $line->save();

            $this->audit->record('purchase_order_line.received', $actor, $organization, $purchaseOrder->store, $purchaseOrder, newValues: [
                'purchase_order_number' => $purchaseOrder->purchase_order_number, 'line_id' => $line->getKey(), 'line_position' => $line->position,
                'demand_type' => $line->demand_type?->value, 'product_variant_id' => $variant->getKey(), 'quantity' => $quantity,
                'received_quantity' => (string) $line->received_quantity, 'ordered_quantity' => (string) $line->quantity,
                'warehouse_id' => $warehouse->getKey(), 'received_on' => $receivedOn,
                'supplier_delivery_reference' => $data['supplier_delivery_reference'] ?? null, 'movement_id' => $movement->getKey(),
            ]);
            $this->refreshPurchaseOrderStatus($actor, (int) $organization->getKey(), (int) $purchaseOrder->getKey());

            return $receipt;
        });

        try {
            return $run();
        } catch (UniqueConstraintViolationException $exception) {
            $operationId = $data['client_operation_id'] ?? null;
            $done = $operationId === null ? null : ProcurementReceipt::query()->where('organization_id', $organization->getKey())
                ->where('client_operation_id', $operationId)->first();
            if ($done === null) {
                throw $exception;
            }

            return $done;
        }
    }
}
