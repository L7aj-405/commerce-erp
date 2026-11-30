<?php

namespace App\Services\Finance;

use App\Enums\FulfillmentStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Models\Organization;
use App\Support\BusinessTime;
use App\Support\InventoryQuantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Effective delivery of many Production orders at once, read-only, with the line rules of FulfillmentEngine::lineState():
 * goods are delivered only when their shipment is delivered or closed (a carrier hand-over is not a delivery), handed-over
 * POS addenda count as delivered at the counter, and cancelled shipments count for nothing. Non-stock lines follow the same
 * shipments as stock lines.
 *
 * `sales_orders.fulfillment_status = fulfilled` alone proves nothing about reception: goods recorded as gone without a
 * shipment covering them (history older than the shipment records) are reported `unknown`, and no date is invented.
 */
class UnbilledOrderDelivery
{
    /**
     * @param  Collection<int, string>  $orders  sales_order_id => stored fulfillment_status
     * @return array<int, array{status: string, date: ?string}> `date`: the organization-local day the last quantity was delivered
     */
    public function forOrders(Organization $organization, Collection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }
        $organizationId = (int) $organization->getKey();
        $ids = $orders->keys()->all();

        $lines = DB::table('sales_order_lines')->where('organization_id', $organizationId)->whereIn('sales_order_id', $ids)
            ->get(['id', 'sales_order_id', 'sales_order_addendum_id', 'quantity'])->groupBy('sales_order_id');
        $items = DB::table('fulfillment_items as item')
            ->join('fulfillments as shipment', fn ($join) => $join->on('shipment.id', '=', 'item.fulfillment_id')->on('shipment.organization_id', '=', 'item.organization_id'))
            ->where('item.organization_id', $organizationId)->whereIn('shipment.sales_order_id', $ids)
            ->where('shipment.status', '!=', FulfillmentStatus::Cancelled->value)
            ->get(['item.sales_order_line_id', 'item.quantity', 'shipment.status', 'shipment.channel', 'shipment.delivered_at'])
            ->groupBy('sales_order_line_id');
        $addenda = DB::table('sales_order_addenda')->where('organization_id', $organizationId)->whereIn('sales_order_id', $ids)
            ->whereNotNull('fulfilled_at')->pluck('fulfilled_at', 'id');

        return $orders->map(fn (string $stored, int $id) => $this->derive($organization, $stored, $lines->get($id, collect()), $items, $addenda))->all();
    }

    /**
     * @param  Collection<int, object>  $lines
     * @param  Collection<int, Collection<int, object>>  $items  by order line
     * @param  Collection<int, string>  $addenda  handed-over addendum id => fulfilled_at
     * @return array{status: string, date: ?string}
     */
    private function derive(Organization $organization, string $stored, Collection $lines, Collection $items, Collection $addenda): array
    {
        $complete = true;
        $anyShipped = false;
        $anyDelivered = false;
        $unrecorded = false;
        $directOnly = true;
        $instants = [];
        $relevant = 0;

        foreach ($lines as $line) {
            $quantity = InventoryQuantity::normalize((string) $line->quantity);
            if (InventoryQuantity::compare($quantity, InventoryQuantity::ZERO) <= 0) {
                continue;
            }
            $relevant++;
            if ($line->sales_order_addendum_id !== null && $addenda->has($line->sales_order_addendum_id)) {
                $anyShipped = $anyDelivered = true;
                $instants[] = $addenda[$line->sales_order_addendum_id];

                continue;
            }
            $shipped = InventoryQuantity::ZERO;
            $delivered = InventoryQuantity::ZERO;
            foreach ($items->get($line->id, collect()) as $item) {
                $status = FulfillmentStatus::from($item->status);
                if ($status->isShipped()) {
                    $shipped = InventoryQuantity::add($shipped, (string) $item->quantity);
                }
                if ($status->isDelivered()) {
                    $delivered = InventoryQuantity::add($delivered, (string) $item->quantity);
                    $instants[] = $item->delivered_at;
                    $directOnly = $directOnly && $item->channel === 'direct';
                }
            }
            $anyShipped = $anyShipped || InventoryQuantity::compare($shipped, InventoryQuantity::ZERO) > 0;
            $anyDelivered = $anyDelivered || InventoryQuantity::compare($delivered, InventoryQuantity::ZERO) > 0;
            $complete = $complete && InventoryQuantity::compare($delivered, $quantity) >= 0;
            // The order says these goods left, but no shipment says how or whether they arrived.
            $unrecorded = $unrecorded || ($stored === SalesOrderFulfillmentStatus::Fulfilled->value && InventoryQuantity::compare($shipped, $quantity) < 0);
        }

        if ($relevant > 0 && $complete) {
            // A delivered shipment without its timestamp proves the delivery, not its day.
            $date = in_array(null, $instants, true) || $instants === [] ? null : $this->localDay($organization, max($instants));

            return ['status' => $directOnly ? 'direct' : 'delivered', 'date' => $date];
        }
        $unrecorded = $unrecorded || (! $anyShipped && $stored !== SalesOrderFulfillmentStatus::Unfulfilled->value);

        return ['status' => match (true) {
            $unrecorded => 'unknown',
            $anyDelivered => 'partial',
            $anyShipped => 'in_transit',
            default => 'not_delivered',
        }, 'date' => null];
    }

    private function localDay(Organization $organization, string $utcInstant): string
    {
        return BusinessTime::toLocal($organization, Carbon::parse($utcInstant, 'UTC'))->toDateString();
    }
}
