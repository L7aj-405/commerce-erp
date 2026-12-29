<?php

namespace App\Services\Inventory;

use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;

/**
 * PUR-05 T03 (P-28): goods held in quarantine (supplier deliveries and customer returns), outside on_hand, from the signed
 * condition ledger. Damaged customer returns are not included (they are not expected back in stock).
 */
class QuarantineQuantities
{
    /**
     * @param  list<int>  $variantIds
     * @return array<int, array<int, string>> variant id => warehouse id => held quantity (positive only)
     */
    public function forVariants(int $organizationId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }
        $result = [];
        DB::table('inventory_condition_movements')->where('organization_id', $organizationId)->where('condition', 'quarantine')
            ->whereIn('product_variant_id', $variantIds)->groupBy('product_variant_id', 'warehouse_id')
            ->selectRaw('product_variant_id, warehouse_id, SUM(quantity) as qty')->get()
            ->each(function ($row) use (&$result) {
                $qty = InventoryQuantity::normalize((string) $row->qty);
                if (InventoryQuantity::compare($qty, InventoryQuantity::ZERO) > 0) {
                    $result[(int) $row->product_variant_id][(int) $row->warehouse_id] = $qty;
                }
            });

        return $result;
    }

    /** @param  array<int, string>  $byWarehouse */
    public static function total(array $byWarehouse, ?int $warehouseId = null): string
    {
        if ($warehouseId !== null) {
            return $byWarehouse[$warehouseId] ?? InventoryQuantity::ZERO;
        }

        return array_reduce($byWarehouse, fn (string $sum, string $qty) => InventoryQuantity::add($sum, $qty), InventoryQuantity::ZERO);
    }
}
