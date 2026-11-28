<?php

namespace App\Services\Returns;

use App\Models\CustomerReturnLine;
use App\Models\SalesOrder;
use App\Support\Decimal;

/**
 * What is still returnable on a Sales Order. Draft and received returns both
 * claim quantity (the rule CreateCustomerReturnAction enforces under lock);
 * cancelled ones do not. Read-only: screens use it to decide what to offer.
 */
class ReturnableQuantities
{
    public const AVAILABLE = 'available';

    /** Every returnable unit has been physically received back. */
    public const ALL_RETURNED = 'all_returned';

    /** Nothing left, but at least one return still awaits reception. */
    public const PENDING_RECEPTION = 'pending_reception';

    /** The order has no stock article at all. */
    public const NOTHING_RETURNABLE = 'nothing_returnable';

    /** @return array{state: string, lines: array<int, array{claimed: string, returnable: string}>} */
    public function for(SalesOrder $order): array
    {
        $catalog = $order->lines()->whereNotNull('product_variant_id')->get(['id', 'quantity']);
        $claims = CustomerReturnLine::query()->where('organization_id', $order->organization_id)
            ->whereIn('sales_order_line_id', $catalog->modelKeys())
            ->whereHas('customerReturn', fn ($query) => $query->whereIn('status', ['draft', 'received']))
            ->with('customerReturn:id,status')->get(['id', 'customer_return_id', 'sales_order_line_id', 'quantity'])
            ->groupBy('sales_order_line_id');

        $lines = [];
        $open = false;
        $pending = false;
        foreach ($catalog as $line) {
            $rows = $claims->get($line->id) ?? collect();
            $claimed = $rows->reduce(fn (string $sum, CustomerReturnLine $row) => Decimal::add($sum, $row->quantity), '0.0000');
            $left = Decimal::subtract($line->quantity, $claimed);
            if (Decimal::compare($left, '0') < 0) {
                $left = '0.0000';
            }
            $open = $open || Decimal::compare($left, '0') > 0;
            $pending = $pending || $rows->contains(fn (CustomerReturnLine $row) => $row->customerReturn?->status === 'draft');
            $lines[(int) $line->id] = ['claimed' => $claimed, 'returnable' => $left];
        }

        return [
            'state' => match (true) {
                $catalog->isEmpty() => self::NOTHING_RETURNABLE,
                $open => self::AVAILABLE,
                $pending => self::PENDING_RECEPTION,
                default => self::ALL_RETURNED,
            },
            'lines' => $lines,
        ];
    }
}
