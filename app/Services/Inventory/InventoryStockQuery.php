<?php

namespace App\Services\Inventory;

use App\Enums\WarehouseStatus;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\Policies\PolicyResolver;
use Illuminate\Database\Eloquent\Builder;

/** The variants of the stock page under its filters: one query for the screen and its export. */
class InventoryStockQuery
{
    public function __construct(private readonly PolicyResolver $policies) {}

    /**
     * @param  array<string, mixed>  $filters  validated search, warehouse, brand, category, availability
     * @return Builder<ProductVariant>
     */
    public function variants(Organization $organization, array $filters): Builder
    {
        $warehouse = $filters['warehouse'] ?? null;

        return ProductVariant::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', 'active')
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('sku', 'like', "%{$search}%")
                        ->orWhere('label', 'like', "%{$search}%")
                        ->orWhere('reference', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                        ->orWhereHas('product', fn ($product) => $product
                            ->where('name', 'like', "%{$search}%")
                            ->orWhereHas('brand', fn ($brand) => $brand->where('name', 'like', "%{$search}%")));
                });
            })
            ->when($filters['brand'] ?? null, fn ($query, int $brand) => $query->whereHas('product', fn ($product) => $product->where('brand_id', $brand)))
            ->when($filters['category'] ?? null, fn ($query, int $category) => $query->whereHas('product', fn ($product) => $product->where('default_category_id', $category)))
            ->when($warehouse, fn ($query, int $warehouseId) => $query->whereHas('inventoryBalances', fn ($balance) => $balance
                ->where('organization_id', $organization->getKey())
                ->where('warehouse_id', $warehouseId)))
            ->when($filters['availability'] ?? null, fn ($query, string $availability) => $this->availability($query, $organization, $availability, $warehouse));
    }

    /**
     * Availability is judged on ONE total per variant, never per balance row: SUM(on_hand - reserved) over the
     * organization's active warehouses, or the selected warehouse's row. No row counts as 0 (out of stock).
     * With a warehouse filter the base query already lists only variants holding a row there.
     *
     * @param  Builder<ProductVariant>  $query
     */
    private function availability(Builder $query, Organization $organization, string $availability, ?int $warehouseId): void
    {
        $table = InventoryBalance::environmentTable();
        $total = InventoryBalance::query()
            ->selectRaw('ROUND(SUM(on_hand - reserved), 4)')
            ->where($table.'.organization_id', $organization->getKey())
            ->whereColumn($table.'.product_variant_id', 'product_variants.id');

        if ($warehouseId) {
            $total->where($table.'.warehouse_id', $warehouseId);
        } else {
            $total->whereIn($table.'.warehouse_id', Warehouse::query()
                ->select('id')
                ->where('organization_id', $organization->getKey())
                ->where('status', WarehouseStatus::Active->value));
        }

        $total = $total->toBase();
        $available = 'COALESCE(('.$total->toSql().'), 0)';
        $bindings = $total->getBindings();

        match ($availability) {
            'in_stock' => $query->whereRaw($available.' > 0', $bindings),
            'out_of_stock' => $query->whereRaw($available.' <= 0', $bindings),
            // CAST: SQLite would otherwise compare the number with a bound TEXT value.
            'low_stock' => $query
                ->whereRaw($available.' > 0', $bindings)
                ->whereRaw($available.' <= CAST(? AS DECIMAL(19,4))', [...$bindings, $this->policies->inventoryLowStockThreshold($organization)]),
        };
    }
}
