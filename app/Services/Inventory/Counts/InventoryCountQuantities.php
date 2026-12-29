<?php

namespace App\Services\Inventory\Counts;

use App\Enums\TransferRequestStatus;
use App\Models\InventoryCountSession;
use App\Services\Inventory\QuarantineQuantities;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;

/**
 * INV-01: read side of a count — scope resolution, goods in transit out of the warehouse (C1-3), quarantine (information
 * only) and the current weighted average (D-C7d: null when unknown, never zero). No locks: callers lock balances first.
 */
class InventoryCountQuantities
{
    public function __construct(private readonly QuarantineQuantities $quarantine) {}

    /**
     * Variant ids in the session scope: every balance row of the warehouse (non-zero on hand or reserved unless the scope
     * includes zero stock), filtered by category, brand and product.
     *
     * @return list<int> ascending
     */
    public function scopeVariantIds(InventoryCountSession $session): array
    {
        $scope = $session->scope ?? [];
        $query = DB::table('inventory_balances as b')
            ->join('product_variants as v', fn ($join) => $join->on('v.id', '=', 'b.product_variant_id')->on('v.organization_id', '=', 'b.organization_id'))
            ->join('products as p', fn ($join) => $join->on('p.id', '=', 'v.product_id')->on('p.organization_id', '=', 'v.organization_id'))
            ->where('b.organization_id', $session->organization_id)
            ->where('b.warehouse_id', $session->warehouse_id);
        if (! ($scope['include_zero_stock'] ?? false)) {
            $query->where(fn ($q) => $q->where('b.on_hand', '!=', 0)->orWhere('b.reserved', '!=', 0));
        }
        foreach (['category_ids' => 'p.default_category_id', 'brand_ids' => 'p.brand_id', 'product_ids' => 'p.id'] as $key => $column) {
            $ids = array_values(array_filter(array_map('intval', (array) ($scope[$key] ?? []))));
            if ($ids !== []) {
                $query->whereIn($column, $ids);
            }
        }

        return $query->orderBy('b.product_variant_id')->pluck('b.product_variant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Σ lines of transfer requests shipped from the warehouse and not yet received: still in source on_hand, no longer on
     * the shelf (C1-3).
     *
     * @param  list<int>  $variantIds
     * @return array<int, string> variant id => quantity
     */
    public function inTransitOut(int $organizationId, int $warehouseId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }
        $result = [];
        foreach (array_chunk($variantIds, 500) as $chunk) {
            DB::table('transfer_request_lines as l')
                ->join('transfer_requests as r', 'r.id', '=', 'l.transfer_request_id')
                ->where('r.organization_id', $organizationId)
                ->where('l.organization_id', $organizationId)
                ->where('r.source_warehouse_id', $warehouseId)
                ->where('r.status', TransferRequestStatus::Shipped->value)
                ->whereIn('l.product_variant_id', $chunk)
                ->groupBy('l.product_variant_id')
                ->selectRaw('l.product_variant_id, SUM(l.quantity) as qty')->get()
                ->each(function ($row) use (&$result) {
                    $result[(int) $row->product_variant_id] = InventoryQuantity::normalize((string) $row->qty);
                });
        }

        return $result;
    }

    /**
     * @param  list<int>  $variantIds
     * @return array<int, string> variant id => quarantined quantity in the warehouse
     */
    public function quarantine(int $organizationId, int $warehouseId, array $variantIds): array
    {
        $result = [];
        foreach (array_chunk($variantIds, 500) as $chunk) {
            foreach ($this->quarantine->forVariants($organizationId, $chunk) as $variantId => $byWarehouse) {
                if (isset($byWarehouse[$warehouseId])) {
                    $result[(int) $variantId] = $byWarehouse[$warehouseId];
                }
            }
        }

        return $result;
    }

    /**
     * Current weighted average per variant (value / valued quantity, else the last known average). Missing = unknown.
     *
     * @param  list<int>  $variantIds
     * @return array<int, string>
     */
    public function averages(int $organizationId, array $variantIds): array
    {
        $result = [];
        foreach (array_chunk($variantIds, 500) as $chunk) {
            DB::table('inventory_cost_states')->where('organization_id', $organizationId)->whereIn('product_variant_id', $chunk)
                ->get(['product_variant_id', 'valued_quantity', 'total_value', 'average_cost'])
                ->each(function ($state) use (&$result) {
                    $valued = ValuationMath::round4((string) $state->valued_quantity);
                    if (ValuationMath::isPositive($valued)) {
                        $result[(int) $state->product_variant_id] = ValuationMath::div(ValuationMath::round4((string) $state->total_value), $valued);
                    } elseif ($state->average_cost !== null) {
                        $result[(int) $state->product_variant_id] = ValuationMath::round4((string) $state->average_cost);
                    }
                });
        }

        return $result;
    }
}
