<?php

namespace App\Services\Procurement;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrderLine;
use App\Support\Decimal;

/**
 * PUR-03 T09 (R-05): "À recevoir" per variant — the open remainder (ordered − received − closed short) of purchase-order
 * lines on orders placed with the supplier (ordered, partially received), every demand type. Drafts and orders waiting
 * for approval are not incoming yet. A purchase-order line has no warehouse: the figure is per article, all warehouses.
 * Follows the current environment (sandbox mirror tables) like every purchase-order read.
 */
class IncomingPurchaseQuantities
{
    /**
     * @param  list<int>  $variantIds
     * @return array<int, string> keyed by variant id, only variants with something incoming
     */
    public function forVariants(int $organizationId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        return PurchaseOrderLine::query()->where('organization_id', $organizationId)->whereIn('product_variant_id', $variantIds)
            ->whereHas('purchaseOrder', fn ($query) => $query->whereIn('status', [PurchaseOrderStatus::Ordered->value, PurchaseOrderStatus::PartiallyReceived->value]))
            ->get(['id', 'product_variant_id', 'quantity', 'received_quantity', 'closed_quantity'])
            ->groupBy('product_variant_id')
            ->map(fn ($lines) => $lines->reduce(fn (string $sum, PurchaseOrderLine $line) => Decimal::add($sum, $line->openQuantity()), '0.0000'))
            ->filter(fn (string $quantity) => Decimal::compare($quantity, '0') > 0)
            ->mapWithKeys(fn (string $quantity, $variantId) => [(int) $variantId => $quantity])
            ->all();
    }
}
