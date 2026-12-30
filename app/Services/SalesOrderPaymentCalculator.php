<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\SalesOrderPaymentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\CustomerReturn;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use App\Models\SalesOrder;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use LogicException;

class SalesOrderPaymentCalculator
{
    public function collectedAmount(SalesOrder $order): string
    {
        $collected = '0.0000';
        $amounts = PaymentAllocation::query()
            ->where('organization_id', $order->organization_id)
            ->where('sales_order_id', $order->getKey())
            ->whereHas('payment', fn ($query) => $query->where('status', PaymentStatus::Posted->value))
            ->pluck('amount');

        foreach ($amounts as $amount) {
            $collected = Decimal::add($collected, $amount);
        }

        return $collected;
    }

    public function refundedAmount(SalesOrder $order): string
    {
        $refunded = '0.0000';
        $amounts = PaymentRefund::query()
            ->where('organization_id', $order->organization_id)
            ->where('sales_order_id', $order->getKey())
            ->where('status', 'posted')
            ->pluck('amount');

        foreach ($amounts as $amount) {
            $refunded = Decimal::add($refunded, $amount);
        }

        return $refunded;
    }

    /** Net money retained against the order: collections minus refunds. */
    public function paidAmount(SalesOrder $order): string
    {
        $collected = $this->collectedAmount($order);
        $refunded = $this->refundedAmount($order);
        if (Decimal::compare($refunded, $collected) > 0) {
            throw new LogicException('Posted refunds exceed posted payment allocations.');
        }

        return Decimal::subtract($collected, $refunded);
    }

    /**
     * Net money retained on the order and its value after received returns. Unlike paidAmount()/summary() it never
     * throws on inconsistent historical rows (refunds above collections give a negative retention), so read screens and
     * refund guards stay usable on them.
     *
     * @return array{paid: string, commercial_total: string}
     */
    public function retention(SalesOrder $order): array
    {
        return ['paid' => Decimal::subtract($this->collectedAmount($order), $this->refundedAmount($order)), 'commercial_total' => $this->commercialTotal($order)];
    }

    /** O3: money retained above what the order is worth after received returns, i.e. what may be paid back. */
    public function owedBackAmount(SalesOrder $order): string
    {
        $retention = $this->retention($order);

        return $this->nonNegative(Decimal::subtract($retention['paid'], $retention['commercial_total']));
    }

    public function remainingAmount(SalesOrder $order): string
    {
        if ($order->status === SalesOrderStatus::Cancelled) {
            return '0.0000';
        }

        return Money::outstanding($this->commercialTotal($order), $this->paidAmount($order), $order->currency_code);
    }

    /** @return array{paid: string, collected: string, refunded: string, net: string, returned: string, commercial_total: string, remaining: string, status: string, last_payment_date: ?string} */
    public function summary(SalesOrder $order): array
    {
        $collected = $this->collectedAmount($order);
        $refunded = $this->refundedAmount($order);
        $returned = $this->returnedAmount($order);

        return $this->summaryFromAmounts($order, $collected, $refunded, $returned);
    }

    /**
     * Batch form of summary(), used by paginated read models to keep the
     * authoritative payment/return rules without introducing an N+1 query.
     *
     * @param  iterable<int, SalesOrder>  $orders
     * @return array<int, array{paid: string, collected: string, refunded: string, net: string, returned: string, commercial_total: string, remaining: string, status: string, last_payment_date: ?string}>
     */
    public function summaries(iterable $orders, ?Carbon $asOf = null): array
    {
        $orders = collect($orders)->values();
        $summaries = [];

        foreach ($orders->groupBy('organization_id') as $organizationId => $tenantOrders) {
            $orderIds = $tenantOrders->pluck('id')->all();
            // Phase 5: routed tables (simulated Test ledger in Test Mode).
            $p = Payment::environmentTable();
            $a = PaymentAllocation::environmentTable();
            $collectedRows = PaymentAllocation::query()
                ->join($p, function ($join) use ($p, $a) {
                    $join->on($p.'.id', '=', $a.'.payment_id')
                        ->on($p.'.organization_id', '=', $a.'.organization_id');
                })
                ->where($a.'.organization_id', $organizationId)
                ->whereIn($a.'.sales_order_id', $orderIds)
                ->where($p.'.status', PaymentStatus::Posted->value)
                ->when($asOf, fn ($query) => $query->whereDate($p.'.payment_date', '<=', $asOf->toDateString()))
                ->select($a.'.sales_order_id')
                ->selectRaw("SUM({$a}.amount) as aggregate")
                ->selectRaw("MAX({$p}.payment_date) as last_payment_date")
                ->groupBy($a.'.sales_order_id')
                ->get()
                ->keyBy('sales_order_id');
            $refunded = PaymentRefund::query()
                ->where('organization_id', $organizationId)
                ->whereIn('sales_order_id', $orderIds)
                ->where('status', 'posted')
                ->when($asOf, fn ($query) => $query->whereDate('refund_date', '<=', $asOf->toDateString()))
                ->select('sales_order_id')
                ->selectRaw('SUM(amount) as aggregate')
                ->groupBy('sales_order_id')
                ->pluck('aggregate', 'sales_order_id');
            // received_at is a UTC instant: "received on or before the as-of
            // date" means before the start of the NEXT local day.
            $returnsCutoff = $asOf ? self::endOfLocalDayUtc((int) $organizationId, $asOf) : null;
            $returned = CustomerReturn::query()
                ->where('organization_id', $organizationId)
                ->whereIn('sales_order_id', $orderIds)
                ->where('status', 'received')
                ->when($returnsCutoff, fn ($query) => $query->where('received_at', '<', $returnsCutoff))
                ->select('sales_order_id')
                ->selectRaw('SUM(total_incl_tax) as aggregate')
                ->groupBy('sales_order_id')
                ->pluck('aggregate', 'sales_order_id');

            foreach ($tenantOrders as $order) {
                $collection = $collectedRows->get($order->getKey());
                $summaries[$order->getKey()] = $this->summaryFromAmounts(
                    $order,
                    (string) ($collection?->aggregate ?? '0.0000'),
                    (string) ($refunded[$order->getKey()] ?? '0.0000'),
                    (string) ($returned[$order->getKey()] ?? '0.0000'),
                    $collection?->last_payment_date !== null
                        ? Carbon::parse((string) $collection->last_payment_date)->toDateString()
                        : null,
                );
            }
        }

        return $summaries;
    }

    /**
     * The canonical order-exposure rule from already-aggregated components
     * (shared with the set-based FinanceReceivablesService read model).
     *
     * @return array{paid: string, collected: string, refunded: string, net: string, returned: string, commercial_total: string, remaining: string, status: string, last_payment_date: ?string}
     */
    public function summaryFromAmounts(SalesOrder $order, string $collected, string $refunded, string $returned, ?string $lastPaymentDate = null): array
    {
        $collected = Decimal::normalize($collected);
        $refunded = Decimal::normalize($refunded);
        $returned = Decimal::normalize($returned);
        if (Decimal::compare($refunded, $collected) > 0) {
            throw new LogicException('Posted refunds exceed posted payment allocations.');
        }
        $paid = Decimal::subtract($collected, $refunded);
        $commercialTotal = $this->nonNegative(Decimal::subtract($order->total_incl_tax, $returned));
        $remaining = $order->status === SalesOrderStatus::Cancelled
            ? '0.0000'
            : Money::outstanding($commercialTotal, $paid, $order->currency_code);

        return [
            'paid' => $paid,
            'collected' => $collected,
            'refunded' => $refunded,
            'net' => $paid,
            'returned' => $returned,
            'commercial_total' => $commercialTotal,
            'remaining' => $remaining,
            'status' => $this->status($order, $commercialTotal, $paid)->value,
            'last_payment_date' => $lastPaymentDate,
        ];
    }

    /**
     * Exclusive UTC bound (`Y-m-d H:i:s`) of an organization-local calendar
     * day: the start of the following local day. Used to compare UTC instants
     * (customer_returns.received_at) with an as-of business date.
     */
    public static function endOfLocalDayUtc(int $organizationId, CarbonInterface $asOf): string
    {
        $organization = Organization::query()->find($organizationId);
        $nextDay = $asOf->copy()->addDay()->format('Y-m-d');

        return $organization
            ? BusinessTime::localToUtc($organization, $nextDay)->format('Y-m-d H:i:s')
            : $nextDay.' 00:00:00';
    }

    public function recalculate(SalesOrder $order): SalesOrder
    {
        $paid = $this->paidAmount($order);
        $order->payment_status = $this->status($order, $this->commercialTotal($order), $paid);
        $order->save();
        // CP-05: keep the invoice-level settlement of partial / consolidated invoices in step with the order's money.
        app(InvoiceSettlementLedger::class)->sync($order);

        return $order;
    }

    /**
     * Paid once nothing payable remains at the order currency's precision
     * (Money::outstanding), so a sub-minor-unit residue such as 0.0001 MAD
     * never leaves an order partially paid.
     */
    private function status(SalesOrder $order, string $total, string $paid): SalesOrderPaymentStatus
    {
        if (Decimal::compare($paid, '0.0000') === 0) {
            return SalesOrderPaymentStatus::Unpaid;
        }

        return Money::outstanding($total, $paid, $order->currency_code) !== '0.0000'
            ? SalesOrderPaymentStatus::PartiallyPaid
            : SalesOrderPaymentStatus::Paid;
    }

    private function commercialTotal(SalesOrder $order): string
    {
        return $this->nonNegative(Decimal::subtract($order->total_incl_tax, $this->returnedAmount($order)));
    }

    private function returnedAmount(SalesOrder $order): string
    {
        return CustomerReturn::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->id)->where('status', 'received')->pluck('total_incl_tax')
            ->reduce(fn (string $sum, $amount) => Decimal::add($sum, $amount), '0.0000');
    }

    private function nonNegative(string $amount): string
    {
        return Decimal::compare($amount, '0.0000') < 0 ? '0.0000' : $amount;
    }
}
