<?php

namespace App\Services\Inventory;

use App\Models\InventoryMovement;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/** The movements of the inventory page under its filters: one query for the screen and its export. */
class InventoryMovementQuery
{
    /**
     * @param  array<string, mixed>  $filters  validated search, warehouse and (PUR-05 P-34) type, from, to, product
     * @return Builder<InventoryMovement>
     */
    public function movements(Organization $organization, array $filters): Builder
    {
        return InventoryMovement::query()
            ->where('organization_id', $organization->getKey())
            ->when($filters['warehouse'] ?? null, fn ($query, int $warehouse) => $query->where('warehouse_id', $warehouse))
            ->when($filters['type'] ?? null, fn ($query, string $type) => $query->where('movement_type', $type))
            // Effective date of the movement: occurred_at when recorded (R-15), otherwise its creation day.
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->whereRaw('COALESCE(occurred_at, DATE(created_at)) >= ?', [$from]))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->whereRaw('COALESCE(occurred_at, DATE(created_at)) <= ?', [$to]))
            // Product history across all its variants.
            ->when($filters['product'] ?? null, fn ($query, int $product) => $query->whereHas('productVariant', fn ($query) => $query->where('product_id', $product)))
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $query->whereHas('productVariant', fn ($query) => $query
                    ->where('sku', 'like', "%{$search}%")
                    ->orWhereHas('product', fn ($query) => $query->where('name', 'like', "%{$search}%")));
            });
    }
}
