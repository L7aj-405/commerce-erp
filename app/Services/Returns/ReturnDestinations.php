<?php

namespace App\Services\Returns;

use App\Enums\InventoryReservationStatus;
use App\Enums\WarehouseStatus;
use App\Models\FulfillmentItem;
use App\Models\InventoryReservation;
use App\Models\SalesOrder;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic reception warehouse of a returned stock line (FC033-D03). Never an arbitrary or "first found" warehouse.
 *
 * Authorized: an ACTIVE warehouse of the order's organization that is a storage depot, belongs to the order's store, or
 * is a warehouse the line's goods actually left from.
 *
 * Default, when no destination is chosen: the POS location of the order (unchanged POS behaviour), otherwise the single
 * origin of the line. Several origins, no origin, or an unauthorized default require an explicit choice.
 */
class ReturnDestinations
{
    /**
     * Where each line's goods left from: the consumed stock reservations of its allocations and shipment items. For
     * historical rows without any, the line's sourcing allocations.
     *
     * @param  list<int>  $lineIds
     * @return array<int, list<int>> line id => warehouse ids
     */
    public function origins(SalesOrder $order, array $lineIds): array
    {
        $organizationId = $order->organization_id;
        $allocations = SalesOrderInventoryAllocation::query()->where('organization_id', $organizationId)->whereIn('sales_order_line_id', $lineIds)
            ->get(['id', 'sales_order_line_id', 'warehouse_id', 'inventory_reservation_id']);
        $items = FulfillmentItem::query()->where('organization_id', $organizationId)->whereIn('sales_order_line_id', $lineIds)->pluck('sales_order_line_id', 'id');

        $consumed = InventoryReservation::query()->where('organization_id', $organizationId)
            ->where('status', InventoryReservationStatus::Consumed->value)
            ->where(fn ($query) => $query->whereIn('id', $allocations->pluck('inventory_reservation_id')->filter()->values()->all())
                ->orWhere(fn ($split) => $split->where('reference_type', FulfillmentItem::class)->whereIn('reference_id', $items->keys()->all())))
            ->get(['id', 'warehouse_id', 'reference_type', 'reference_id']);
        $lineOfReservation = $allocations->whereNotNull('inventory_reservation_id')->pluck('sales_order_line_id', 'inventory_reservation_id');

        $origins = [];
        foreach ($consumed as $reservation) {
            $lineId = $lineOfReservation[$reservation->id]
                ?? ($reservation->reference_type === FulfillmentItem::class ? ($items[$reservation->reference_id] ?? null) : null);
            if ($lineId !== null) {
                $origins[(int) $lineId][] = (int) $reservation->warehouse_id;
            }
        }

        $result = [];
        foreach ($lineIds as $lineId) {
            $ids = $origins[$lineId] ?? $allocations->where('sales_order_line_id', $lineId)->pluck('warehouse_id')->all();
            $result[$lineId] = array_values(array_unique(array_map('intval', $ids)));
        }

        return $result;
    }

    /**
     * @param  list<int>  $origins
     * @return Collection<int, Warehouse> keyed by id
     */
    public function authorized(SalesOrder $order, array $origins): Collection
    {
        $known = array_values(array_filter([...$origins, (int) $order->pos_warehouse_id]));

        return Warehouse::query()->where('organization_id', $order->organization_id)->where('status', WarehouseStatus::Active->value)
            ->where(fn ($query) => $query->whereNull('store_id')->orWhere('store_id', $order->store_id)->orWhereIn('id', $known))
            ->orderBy('name')->orderBy('id')->get(['id', 'organization_id', 'name', 'code', 'store_id', 'status'])->keyBy('id');
    }

    /**
     * The choice offered for one line, without any write.
     *
     * @param  list<int>  $origins
     * @return array{default: ?int, allowed: list<int>}
     */
    public function options(SalesOrder $order, array $origins): array
    {
        $allowed = $this->authorized($order, $origins)->keys()->map(fn ($id) => (int) $id)->all();
        $default = (int) $order->pos_warehouse_id ?: (count($origins) === 1 ? $origins[0] : 0);

        return ['default' => in_array($default, $allowed, true) ? $default : null, 'allowed' => $allowed];
    }

    /** @param  list<int>  $origins */
    public function resolve(SalesOrder $order, array $origins, ?int $requested, string $productName): int
    {
        $options = $this->options($order, $origins);
        if ($requested !== null) {
            if (! in_array($requested, $options['allowed'], true)) {
                throw ValidationException::withMessages(['lines' => __('returns.destination_not_allowed', ['product' => $productName])]);
            }

            return $requested;
        }

        return $options['default'] ?? throw ValidationException::withMessages(['lines' => __('returns.destination_required', ['product' => $productName])]);
    }
}
