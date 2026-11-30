<?php

namespace App\Services\Finance;

use App\Enums\PaymentStatus;
use App\Models\Organization;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The day an order became — and stayed — fully settled: nothing payable at the end of that day nor of any later one up to
 * the reference date. It is rebuilt from the dated ledger (posted allocations and their releases, posted refunds, received
 * returns) against the order's current total, so a last payment that did not settle the order is never reported. When the
 * ledger cannot prove it, there is no date.
 */
class UnbilledOrderSettlement
{
    /**
     * @param  array<int, array{total: string, currency: string, paid: string}>  $orders  settled orders by id, with the net
     *                                                                                    collected amount the register shows
     * @return array<int, ?string> sales_order_id => `Y-m-d`
     */
    public function dates(Organization $organization, array $orders, string $asOf): array
    {
        if ($orders === []) {
            return [];
        }
        $organizationId = (int) $organization->getKey();
        $ids = array_keys($orders);
        // order => day => [money movement, returned value]
        $days = [];
        $add = function (int $order, string $day, int $slot, string $amount) use (&$days, $asOf): void {
            if ($day > $asOf) {
                return;
            }
            $days[$order][$day] ??= ['0.0000', '0.0000'];
            $days[$order][$day][$slot] = Decimal::add($days[$order][$day][$slot], $amount);
        };
        $day = fn (string $value) => substr($value, 0, 10);

        $posted = fn (string $table) => DB::table($table.' as entry')
            ->join('payments', fn ($join) => $join->on('payments.id', '=', 'entry.payment_id')->on('payments.organization_id', '=', 'entry.organization_id'))
            ->where('entry.organization_id', $organizationId)->whereIn('entry.sales_order_id', $ids)
            ->where('payments.status', PaymentStatus::Posted->value);
        foreach ($posted('payment_allocations')->get(['entry.sales_order_id', 'entry.amount', 'entry.effective_date', 'payments.payment_date']) as $row) {
            $add((int) $row->sales_order_id, $day((string) ($row->effective_date ?? $row->payment_date)), 0, (string) $row->amount);
        }
        // A released allocation counted from its effective day until the day it was released.
        foreach ($posted('payment_allocation_releases')->get(['entry.sales_order_id', 'entry.amount', 'entry.effective_date', 'entry.released_date']) as $row) {
            $add((int) $row->sales_order_id, $day((string) $row->effective_date), 0, (string) $row->amount);
            $add((int) $row->sales_order_id, $day((string) $row->released_date), 0, Decimal::subtract('0', (string) $row->amount));
        }
        foreach (DB::table('payment_refunds')->where('organization_id', $organizationId)->whereIn('sales_order_id', $ids)
            ->where('status', 'posted')->get(['sales_order_id', 'amount', 'refund_date']) as $row) {
            $add((int) $row->sales_order_id, $day((string) $row->refund_date), 0, Decimal::subtract('0', (string) $row->amount));
        }
        foreach (DB::table('customer_returns')->where('organization_id', $organizationId)->whereIn('sales_order_id', $ids)
            ->where('status', 'received')->get(['sales_order_id', 'total_incl_tax', 'received_at']) as $row) {
            if ($row->received_at !== null) {
                $local = BusinessTime::toLocal($organization, Carbon::parse((string) $row->received_at, 'UTC'))->toDateString();
                $add((int) $row->sales_order_id, $local, 1, (string) $row->total_incl_tax);
            }
        }

        $dates = [];
        foreach ($orders as $id => $order) {
            $history = $days[$id] ?? [];
            ksort($history);
            $paid = '0.0000';
            $returned = '0.0000';
            $since = null;
            foreach ($history as $date => [$money, $value]) {
                $paid = Decimal::add($paid, $money);
                $returned = Decimal::add($returned, $value);
                $due = Decimal::subtract($order['total'], $returned);
                $due = Decimal::compare($due, '0') < 0 ? '0.0000' : $due;
                $settled = Decimal::compare(Money::outstanding($due, $paid, $order['currency']), '0') === 0;
                $since = $settled ? ($since ?? $date) : null;
            }
            // The rebuilt history must arrive at the very amount the register shows; otherwise it proves nothing.
            $dates[$id] = Decimal::compare($paid, $order['paid']) === 0 ? $since : null;
        }

        return $dates;
    }
}
