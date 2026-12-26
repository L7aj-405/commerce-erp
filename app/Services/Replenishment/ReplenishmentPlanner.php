<?php

namespace App\Services\Replenishment;

use App\Enums\CatalogStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseRequestStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryReplenishmentRule;
use App\Models\Organization;
use App\Models\ProductVariantSupplier;
use App\Models\PurchaseRequestLine;
use App\Models\Supplier;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * PUR-03 T05 (R-04, R-05): min / max replenishment proposals per (warehouse, variant) rule.
 *
 * available = on hand − reserved in the rule's warehouse. incoming = what is already being bought FOR that warehouse:
 * open purchase-request lines not yet converted, plus the open remainder (openQuantity) of the purchase-order lines they
 * were converted into while that order is not cancelled. A purchase order line carries no warehouse, so stock bought
 * outside a request is not attributed to one warehouse (documented limitation). When available + incoming < min, the
 * proposal tops up to max. Read-only: no lock, never part of the receipt path.
 */
class ReplenishmentPlanner
{
    /** @return Collection<int, array<string, mixed>> */
    public function proposals(Organization $organization, ?int $warehouseId = null, bool $all = false): Collection
    {
        $rules = InventoryReplenishmentRule::query()->where('organization_id', $organization->getKey())->where('active', true)
            ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->with(['warehouse:id,name,code', 'productVariant:id,product_id,sku,label,status', 'productVariant.product:id,name,status', 'preferredSupplier:id,name,active'])
            ->orderBy('warehouse_id')->orderBy('product_variant_id')->get()
            ->filter(fn (InventoryReplenishmentRule $rule) => $rule->productVariant?->status === CatalogStatus::Active);
        if ($rules->isEmpty()) {
            return collect();
        }
        $variantIds = $rules->pluck('product_variant_id')->unique()->values()->all();
        $warehouseIds = $rules->pluck('warehouse_id')->unique()->values()->all();

        $balances = InventoryBalance::query()->where('organization_id', $organization->getKey())
            ->whereIn('warehouse_id', $warehouseIds)->whereIn('product_variant_id', $variantIds)
            ->get(['warehouse_id', 'product_variant_id', 'on_hand', 'reserved'])
            ->keyBy(fn (InventoryBalance $balance) => $balance->warehouse_id.':'.$balance->product_variant_id);
        $incoming = $this->incoming($organization, $warehouseIds, $variantIds);
        $suppliers = $this->catalogueSuppliers($organization, $variantIds);

        return $rules->map(function (InventoryReplenishmentRule $rule) use ($balances, $incoming, $suppliers) {
            $key = $rule->warehouse_id.':'.$rule->product_variant_id;
            $balance = $balances->get($key);
            $onHand = Decimal::normalize((string) ($balance->on_hand ?? '0'));
            $reserved = Decimal::normalize((string) ($balance->reserved ?? '0'));
            $available = Decimal::subtract($onHand, $reserved);
            $coming = $incoming[$key] ?? '0.0000';
            $projected = Decimal::add($available, $coming);
            $min = Decimal::normalize((string) $rule->min_quantity);
            $max = Decimal::normalize((string) $rule->max_quantity);
            $suggested = Decimal::compare($projected, $min) < 0 ? Decimal::subtract($max, $projected) : '0.0000';
            $supplier = $rule->preferredSupplier?->active ? $rule->preferredSupplier : ($suppliers[$rule->product_variant_id] ?? null);

            return [
                'rule_id' => $rule->id,
                'warehouse' => $rule->warehouse?->only(['id', 'name', 'code']),
                'variant' => ['id' => $rule->productVariant->id, 'sku' => $rule->productVariant->sku, 'label' => $rule->productVariant->label,
                    'product_name' => $rule->productVariant->product?->name],
                'min_quantity' => $min, 'max_quantity' => $max,
                'on_hand' => $onHand, 'reserved' => $reserved, 'available' => $available, 'incoming' => $coming, 'projected' => $projected,
                'suggested_quantity' => $suggested,
                'supplier' => $supplier ? ['id' => $supplier->id, 'name' => $supplier->name] : null,
            ];
        })->when(! $all, fn (Collection $rows) => $rows->filter(fn (array $row) => Decimal::compare($row['suggested_quantity'], '0') > 0))->values();
    }

    /**
     * @param  list<int>  $warehouseIds
     * @param  list<int>  $variantIds
     * @return array<string, string> keyed "warehouse:variant"
     */
    public function incoming(Organization $organization, array $warehouseIds, array $variantIds): array
    {
        $lines = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())
            ->whereIn('warehouse_id', $warehouseIds)->whereIn('product_variant_id', $variantIds)
            ->whereHas('purchaseRequest', fn ($query) => $query->where('status', '!=', PurchaseRequestStatus::Cancelled->value))
            ->with('purchaseOrderLine.purchaseOrder:id,status')->get();
        $totals = [];
        foreach ($lines as $line) {
            $key = $line->warehouse_id.':'.$line->product_variant_id;
            if ($line->purchase_order_line_id === null) {
                $quantity = Decimal::normalize((string) $line->quantity);
            } else {
                $status = $line->purchaseOrderLine?->purchaseOrder?->status;
                $quantity = $status === null || $status === PurchaseOrderStatus::Cancelled ? '0.0000' : $line->purchaseOrderLine->openQuantity();
            }
            $totals[$key] = Decimal::add($totals[$key] ?? '0.0000', $quantity);
        }

        return $totals;
    }

    /**
     * Fallback supplier per variant: the preferred active catalogue term, else the first active one.
     *
     * @param  list<int>  $variantIds
     * @return array<int, Supplier>
     */
    private function catalogueSuppliers(Organization $organization, array $variantIds): array
    {
        return ProductVariantSupplier::query()->where('organization_id', $organization->getKey())->whereIn('product_variant_id', $variantIds)
            ->where('status', 'active')->whereHas('supplier', fn ($query) => $query->where('active', true))
            ->with('supplier:id,name')->orderByDesc('is_preferred')->orderBy('id')->get()
            ->groupBy('product_variant_id')->map(fn ($terms) => $terms->first()->supplier)->all();
    }
}
