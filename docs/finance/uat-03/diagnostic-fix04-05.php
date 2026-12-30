<?php

/**
 * UAT-FIX-03 FIX-04 / FIX-05 — READ-ONLY dump of SO-000007 and SO-000054 (raw rows + the authoritative counters).
 * No write, no lock, no save; every query is filtered on the given organization. Run inside a booted application
 * (e.g. tinker) on the verified staging target:
 *
 *   echo json_encode((require 'docs/finance/uat-03/diagnostic-fix04-05.php')($orgId), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
 *
 * How to read it, per order line:
 *  - `allocations.reservation_status` other than active / consumed (or no reservation) on a confirmed order: lost hold
 *    (coverage said "covered" while nothing could be shipped).
 *  - `split_shipment_reservations` not empty: partial hand-overs; allocation quantity + split quantity = allocated.
 *  - active `reservations` with no allocation, or `balances.reserved` differing from `balances.active_reservations`:
 *    ledger inconsistency (data issue, not a display one).
 *  - `fulfillments` status versus `line_state` shipped / delivered; `delivery_note_lines` are documents only.
 */

use App\Models\SalesOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use Illuminate\Support\Facades\DB;

return function (int $orgId): array {
    $table = fn (string $name) => DB::table($name)->where($name.'.organization_id', $orgId);
    $result = [];

    foreach (['SO-000007', 'SO-000054'] as $number) {
        $orders = SalesOrder::query()->where('organization_id', $orgId)->where('order_number', $number)->get();
        if ($orders->isEmpty()) {
            $result[$number] = 'not found';

            continue;
        }
        foreach ($orders as $order) {
            $lines = $table('sales_order_lines')->where('sales_order_id', $order->id)->orderBy('position')
                ->get(['id', 'position', 'line_type', 'product_variant_id', 'product_name', 'quantity', 'sales_order_addendum_id']);
            $lineIds = $lines->pluck('id')->all();
            $variantIds = $lines->pluck('product_variant_id')->filter()->unique()->values()->all();

            $allocations = $table('sales_order_inventory_allocations')->whereIn('sales_order_line_id', $lineIds)->orderBy('id')
                ->get(['id', 'sales_order_line_id', 'warehouse_id', 'quantity', 'inventory_reservation_id']);
            $items = $table('fulfillment_items')->whereIn('sales_order_line_id', $lineIds)->orderBy('id')
                ->get(['id', 'fulfillment_id', 'sales_order_line_id', 'product_variant_id', 'quantity']);
            $procurements = $table('sales_order_procurements')->where('sales_order_id', $order->id)->orderBy('id')
                ->get(['id', 'procurement_number', 'sales_order_line_id', 'status', 'quantity', 'received_quantity']);

            $columns = ['id', 'warehouse_id', 'product_variant_id', 'quantity', 'status', 'reference_type', 'reference_id', 'reference', 'created_at', 'updated_at'];
            $reservations = $table('inventory_reservations')
                ->where(fn ($query) => $query->whereIn('id', $allocations->pluck('inventory_reservation_id')->filter()->all())
                    ->orWhere('reference', $order->order_number))
                ->orderBy('id')->get($columns);
            $splits = $table('inventory_reservations')->where('reference_type', 'App\\Models\\FulfillmentItem')
                ->whereIn('reference_id', $items->pluck('id')->all())->orderBy('id')->get($columns);

            $noteIds = $table('delivery_notes')->where('sales_order_id', $order->id)->pluck('id')->all();

            $result[$number][] = [
                'order' => $order->only(['id', 'store_id', 'status', 'fulfillment_status', 'source', 'sandbox_id']),
                'lines' => $lines,
                'allocations' => $allocations,
                'reservations' => $reservations,
                'split_shipment_reservations' => $splits,
                'movements' => $table('inventory_movements')->where('reference_type', 'App\\Models\\InventoryReservation')
                    ->whereIn('reference_id', $reservations->pluck('id')->merge($splits->pluck('id'))->unique()->values()->all())
                    ->orderBy('id')->get(['id', 'warehouse_id', 'product_variant_id', 'movement_type', 'quantity', 'quantity_before', 'quantity_after', 'reference_id', 'created_at']),
                'balances' => $table('inventory_balances')->whereIn('product_variant_id', $variantIds)->orderBy('warehouse_id')
                    ->get(['warehouse_id', 'product_variant_id', 'on_hand', 'reserved'])
                    ->map(fn ($balance) => [...(array) $balance, 'active_reservations' => (string) $table('inventory_reservations')
                        ->where('warehouse_id', $balance->warehouse_id)->where('product_variant_id', $balance->product_variant_id)
                        ->where('status', 'active')->sum('quantity')]),
                'fulfillments' => $table('fulfillments')->where('sales_order_id', $order->id)->orderBy('created_at')
                    ->get(['id', 'status', 'channel', 'workflow_mode', 'stock_consumed_at', 'delivered_at', 'cancelled_at', 'created_at']),
                'fulfillment_items' => $items,
                'delivery_notes' => $table('delivery_notes')->whereIn('id', $noteIds)->orderBy('id')->get(['id', 'delivery_note_number', 'status', 'scope', 'delivery_date']),
                'delivery_note_lines' => $table('delivery_note_lines')->whereIn('delivery_note_id', $noteIds)->orderBy('id')->get(['id', 'delivery_note_id', 'sales_order_line_id', 'quantity']),
                'transfer_requests' => $table('transfer_requests')->where('sales_order_id', $order->id)->orderBy('id')
                    ->get(['id', 'request_number', 'status', 'source_warehouse_id', 'destination_warehouse_id']),
                'procurements' => $procurements,
                'returns' => $table('customer_returns')->where('sales_order_id', $order->id)->orderBy('id')->get(['id', 'return_number', 'status']),
                'return_lines' => $table('customer_return_lines')->whereIn('sales_order_line_id', $lineIds)->orderBy('id')
                    ->get(['id', 'customer_return_id', 'sales_order_line_id', 'quantity']),
                'line_state' => collect(app(FulfillmentEngine::class)->lineState($order))
                    ->map(fn (array $state) => array_diff_key($state, ['line' => true])),
                'procurement_plan' => app(SalesOrderProcurementPlanner::class)->plan($order),
            ];
        }
    }

    return $result;
};
