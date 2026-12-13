<?php

namespace App\Services\Inventory;

use App\Models\InventoryMovement;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/** The movements of the inventory page under its filters: one query for the screen and its export. */
class InventoryMovementQuery
{
    /**
     * @param  array<string, mixed>  $filters  validated search and warehouse
     * @return Builder<InventoryMovement>
     */
    public function movements(Organization $organization, array $filters): Builder
    {
        return InventoryMovement::query()
            ->where('organization_id', $organization->getKey())
            ->when($filters['warehouse'] ?? null, fn ($query, int $warehouse) => $query->where('warehouse_id', $warehouse))
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $query->whereHas('productVariant', fn ($query) => $query
                    ->where('sku', 'like', "%{$search}%")
                    ->orWhereHas('product', fn ($query) => $query->where('name', 'like', "%{$search}%")));
            });
    }
}
