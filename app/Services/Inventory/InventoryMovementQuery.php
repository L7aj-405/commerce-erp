<?php

namespace App\Services\Inventory;

use App\Models\InventoryMovement;
use App\Models\Organization;
use App\Services\Inventory\Valuation\ValuationMath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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

    /**
     * PUR-06 T07: the cost of each movement, aggregated over its valuation entries. A movement without entry predates the
     * valuation (`legacy`). Unknown cost stays null, never zero. Callers check product_cost.view and Production first.
     *
     * @param  list<int>  $movementIds
     * @return array<int, array<string, mixed>> keyed by movement id, every requested id present
     */
    public function valuations(Organization $organization, array $movementIds): array
    {
        $entries = DB::table('inventory_valuation_entries')
            ->where('organization_id', $organization->getKey())
            ->whereIn('inventory_movement_id', $movementIds)
            ->orderBy('id')
            ->get(['inventory_movement_id', 'unit_cost', 'value_delta', 'cost_source', 'valued_quantity_delta', 'unvalued_quantity_delta'])
            ->groupBy('inventory_movement_id');

        $result = [];
        foreach ($movementIds as $id) {
            $rows = $entries->get($id);
            if ($rows === null) {
                $result[$id] = ['legacy' => true];

                continue;
            }
            $value = $valued = $unvalued = ValuationMath::ZERO;
            foreach ($rows as $row) {
                $value = ValuationMath::add($value, ValuationMath::round4((string) $row->value_delta));
                $valued = ValuationMath::add($valued, ValuationMath::round4((string) $row->valued_quantity_delta));
                $unvalued = ValuationMath::add($unvalued, ValuationMath::abs(ValuationMath::round4((string) $row->unvalued_quantity_delta)));
            }
            $unknown = ValuationMath::isZero($valued) && ValuationMath::isPositive($unvalued);
            if ($rows->count() === 1) {
                $unitCost = $rows[0]->unit_cost === null ? null : ValuationMath::round4((string) $rows[0]->unit_cost);
            } else {
                $unitCost = ValuationMath::isZero($valued) ? null : ValuationMath::abs(ValuationMath::div($value, $valued));
            }
            $sources = $rows->pluck('cost_source')->filter();
            $result[$id] = [
                'legacy' => false,
                'unit_cost' => $unknown ? null : $unitCost,
                'value' => $unknown ? null : $value,
                'cost_source' => $sources->first(fn (string $source) => $source !== 'unvalued') ?? $sources->first(),
                'unvalued_quantity' => $unvalued,
            ];
        }

        return $result;
    }
}
