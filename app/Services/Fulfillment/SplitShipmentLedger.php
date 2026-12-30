<?php

namespace App\Services\Fulfillment;

use App\Enums\InventoryReservationStatus;
use App\Models\FulfillmentItem;
use App\Models\InventoryReservation;
use App\Support\InventoryQuantity;

/**
 * Units that left an allocation by a PARTIAL hand-over. FulfillmentEngine::consumeStock shrinks the line's allocation by the
 * shipped quantity (so "allocation = active reservation" keeps holding) and records those units on their own consumed
 * reservation owned by the fulfillment item. Every surface that states what a line was allocated must add them back; a full
 * consumption keeps the allocation's quantity, so nothing is counted twice. Read-only.
 */
final class SplitShipmentLedger
{
    /**
     * @param  list<int>  $orderLineIds
     * @return array<int, array<int, string>> order line id => warehouse id => quantity
     */
    public function byLineAndWarehouse(int $organizationId, array $orderLineIds): array
    {
        $itemLines = FulfillmentItem::query()->where('organization_id', $organizationId)
            ->whereIn('sales_order_line_id', $orderLineIds)->pluck('sales_order_line_id', 'id');
        if ($itemLines->isEmpty()) {
            return [];
        }

        $result = [];
        $rows = InventoryReservation::query()->where('organization_id', $organizationId)
            ->where('reference_type', FulfillmentItem::class)->whereIn('reference_id', $itemLines->keys()->all())
            ->where('status', InventoryReservationStatus::Consumed->value)->orderBy('id')->get(['reference_id', 'warehouse_id', 'quantity']);
        foreach ($rows as $row) {
            $lineId = (int) $itemLines[$row->reference_id];
            $warehouseId = (int) $row->warehouse_id;
            $result[$lineId][$warehouseId] = InventoryQuantity::add($result[$lineId][$warehouseId] ?? InventoryQuantity::ZERO, (string) $row->quantity);
        }

        return $result;
    }
}
