<?php

namespace App\Services\Returns;

use App\Enums\SalesOrderFulfillmentStatus;
use App\Models\CustomerReturnLine;
use App\Models\SalesOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Support\Decimal;

/**
 * What is still returnable on a Sales Order: delivered quantity minus the quantity claimed by draft and received returns
 * (cancelled ones claim nothing). Stocked and non-stock lines alike. CreateCustomerReturnAction enforces it under lock;
 * screens use it to decide what to offer.
 */
class ReturnableQuantities
{
    public const AVAILABLE = 'available';

    /** Every returnable unit has been physically received back. */
    public const ALL_RETURNED = 'all_returned';

    /** Nothing left, but at least one return still awaits reception. */
    public const PENDING_RECEPTION = 'pending_reception';

    /** Nothing was delivered yet. */
    public const NOTHING_RETURNABLE = 'nothing_returnable';

    public function __construct(private readonly FulfillmentEngine $fulfillments) {}

    /**
     * Delivered quantity per line. A fulfilled order has delivered every line (unchanged rule, including historical
     * orders without shipment rows); a partly fulfilled one only what is confirmed delivered (a carrier hand-over is
     * not a delivery yet); anything else nothing.
     *
     * @return array<int, string> line id => quantity
     */
    public function delivered(SalesOrder $order): array
    {
        $lines = $order->lines()->get(['id', 'quantity']);
        $state = $order->fulfillment_status === SalesOrderFulfillmentStatus::PartiallyFulfilled ? $this->fulfillments->lineState($order) : [];

        return $lines->mapWithKeys(fn ($line) => [(int) $line->id => match ($order->fulfillment_status) {
            SalesOrderFulfillmentStatus::Fulfilled => Decimal::normalize((string) $line->quantity),
            SalesOrderFulfillmentStatus::PartiallyFulfilled => Decimal::normalize((string) ($state[(int) $line->id]['delivered'] ?? '0')),
            default => '0.0000',
        }])->all();
    }

    /** @return array{state: string, lines: array<int, array{delivered: string, claimed: string, returnable: string}>} */
    public function for(SalesOrder $order): array
    {
        $delivered = $this->delivered($order);
        $claims = CustomerReturnLine::query()->where('organization_id', $order->organization_id)
            ->whereIn('sales_order_line_id', array_keys($delivered))
            ->whereHas('customerReturn', fn ($query) => $query->whereIn('status', ['draft', 'received']))
            ->with('customerReturn:id,status')->get(['id', 'customer_return_id', 'sales_order_line_id', 'quantity'])
            ->groupBy('sales_order_line_id');

        $lines = [];
        $open = false;
        $pending = false;
        $any = false;
        foreach ($delivered as $lineId => $quantity) {
            $rows = $claims->get($lineId) ?? collect();
            $claimed = $rows->reduce(fn (string $sum, CustomerReturnLine $row) => Decimal::add($sum, $row->quantity), '0.0000');
            $left = Decimal::subtract($quantity, $claimed);
            if (Decimal::compare($left, '0') < 0) {
                $left = '0.0000';
            }
            $any = $any || Decimal::compare($quantity, '0') > 0;
            $open = $open || Decimal::compare($left, '0') > 0;
            $pending = $pending || $rows->contains(fn (CustomerReturnLine $row) => $row->customerReturn?->status === 'draft');
            $lines[$lineId] = ['delivered' => $quantity, 'claimed' => $claimed, 'returnable' => $left];
        }

        return [
            'state' => match (true) {
                ! $any => self::NOTHING_RETURNABLE,
                $open => self::AVAILABLE,
                $pending => self::PENDING_RECEPTION,
                default => self::ALL_RETURNED,
            },
            'lines' => $lines,
        ];
    }
}
