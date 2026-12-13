<?php

namespace App\Services\Inventory;

use App\Models\Organization;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;

/** The variants of the stock page under its filters: one query for the screen and its export. */
class InventoryStockQuery
{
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
            ->when($filters['availability'] ?? null, function ($query, string $availability) use ($organization, $warehouse) {
                $query->whereHas('inventoryBalances', function ($balance) use ($organization, $warehouse, $availability) {
                    $balance->where('organization_id', $organization->getKey());
                    if ($warehouse) {
                        $balance->where('warehouse_id', $warehouse);
                    }
                    match ($availability) {
                        'in_stock' => $balance->whereRaw('(on_hand - reserved) > 0'),
                        'out_of_stock' => $balance->whereRaw('(on_hand - reserved) <= 0'),
                        'low_stock' => $balance->whereRaw('(on_hand - reserved) > 0')->whereRaw('(on_hand - reserved) <= 5'),
                    };
                });
            });
    }
}
