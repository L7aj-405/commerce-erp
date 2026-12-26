<?php

namespace App\Services\Finance;

use App\Models\FinanceExpectedCollection;
use App\Models\FinanceObligation;
use App\Models\Organization;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Support\Carbon;

class FinanceTreasuryForecastService
{
    private const OBLIGATION_PAID = "COALESCE((SELECT SUM(a.amount) FROM finance_outgoing_payment_allocations a INNER JOIN finance_outgoing_payments p ON p.id=a.outgoing_payment_id AND p.organization_id=a.organization_id WHERE a.obligation_id=finance_obligations.id AND a.organization_id=finance_obligations.organization_id AND p.status='posted'),0)";

    /** PUR-07 P7-5: posted cash plus active supplier credit; an amount covered by credit is never forecast as a payment. */
    private const OBLIGATION_SETTLED = '('.self::OBLIGATION_PAID.' + '.FinanceObligationCalculator::CREDITED_SQL.')';

    private const MATCHED = 'COALESCE((SELECT SUM(m.amount) FROM finance_expected_collection_matches m WHERE m.expected_collection_id=finance_expected_collections.id AND m.organization_id=finance_expected_collections.organization_id),0)';

    public function __construct(private readonly FinancialAccountBalanceService $balances) {}

    /**
     * UX-R11: balances, expected receipts and obligations are projected PER CURRENCY (bank money of one currency never covers
     * an obligation of another). Top-level amounts follow CurrencyTotals; `projected` / `shortage` of a currency are null
     * when one of its accounts has no opening position.
     *
     * @return array<string,mixed>
     */
    public function forecast(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $today = FinancePeriod::businessToday($organization);
        $past = $period->end->lt($today);
        $position = $this->balances->organizationPosition($organization, $past ? $period->end : $today);

        $records = [];
        foreach (CurrencyTotals::of($organization, CurrencyTotals::SUPPLIER) as $currency) {
            $records[$currency] = $this->forecastOf($organization, $period, $store, $currency, $position, $today, $past);
        }
        $records = CurrencyTotals::dropIdle($records);
        $figures = CurrencyTotals::collapse(array_map(fn (array $r) => array_diff_key($r, ['balance' => true]), $records));
        // Available money, per currency, of the currencies whose accounts all have an opening position (null when none has).
        $known = array_filter(array_map(fn (array $r) => $r['balance'], $records), fn ($v) => $v !== null);
        $figures['available'] = $known === [] ? null : CurrencyTotals::present($known);

        return ['mode' => $past ? 'historical' : ($period->start->gt($today) ? 'future' : 'current'), 'balance' => $position,
            'currency_code' => $position['currency_code'], 'by_currency' => $records] + $figures;
    }

    private function forecastOf(Organization $organization, FinancePeriod $period, ?Store $store, string $currency, array $position, Carbon $today, bool $past): array
    {
        $accounts = array_filter($position['accounts'], fn (array $a) => $a['currency_code'] === $currency);
        $complete = $accounts !== [] && count(array_filter($accounts, fn (array $a) => ! $a['configured'])) === 0;
        $balance = $complete ? array_reduce($accounts, fn (string $sum, array $a) => Decimal::add($sum, $a['balance']), '0.0000') : null;
        if ($past) {
            return ['balance' => $balance, 'expected' => '0.0000', 'remaining_outflows' => '0.0000', 'overdue' => '0.0000', 'projected' => null, 'shortage' => null];
        }

        $start = $today->toDateString();
        $end = $period->end->toDateString();
        $expected = FinanceExpectedCollection::query()->withoutGlobalScopes()->where('organization_id', $organization->id)
            ->where('currency_code', $currency)->where('state', 'planned')->whereBetween('expected_date', [$start, $end])
            ->when($store, fn ($query) => $query->where('store_id', $store->id))
            ->selectRaw('COALESCE(SUM(expected_amount - '.self::MATCHED.'),0) as amount')->value('amount');

        $outflowQuery = FinanceObligation::query()->withoutGlobalScopes()->where('organization_id', $organization->id)
            ->where('currency_code', $currency)->whereNull('cancelled_at')->whereDate('due_date', '<=', $end)
            ->when($store, fn ($query) => $query->where('store_id', $store->id))
            ->whereRaw(self::OBLIGATION_SETTLED.' < planned_amount');
        $remaining = (clone $outflowQuery)->selectRaw('COALESCE(SUM(planned_amount - '.self::OBLIGATION_SETTLED.'),0) as amount')->value('amount');
        $overdue = (clone $outflowQuery)->whereDate('due_date', '<', $start)
            ->selectRaw('COALESCE(SUM(planned_amount - '.self::OBLIGATION_SETTLED.'),0) as amount')->value('amount');
        $expected = Decimal::normalize((string) $expected);
        $remaining = Decimal::normalize((string) $remaining);
        $projected = $balance === null ? null : Decimal::subtract(Decimal::add($balance, $expected), $remaining);
        $shortage = $projected === null ? null : (Decimal::compare($projected, '0.0000') < 0 ? Decimal::subtract('0.0000', $projected) : '0.0000');

        return ['balance' => $balance, 'expected' => $expected, 'remaining_outflows' => $remaining,
            'overdue' => Decimal::normalize((string) $overdue), 'projected' => $projected, 'shortage' => $shortage];
    }

    /** @return string|array<string,string> what is still expected from the month's manual expected collections, per currency */
    public function expectedRemaining(Organization $organization, FinancePeriod $period, ?Store $store): string|array
    {
        $byCurrency = [];
        foreach ($this->expectedRows($organization, $period, $store, null) as $row) {
            if ($row['status'] !== 'cancelled') {
                $byCurrency[$row['currency_code']] = Decimal::add($byCurrency[$row['currency_code']] ?? '0.0000', $row['remaining']);
            }
        }

        return CurrencyTotals::present($byCurrency);
    }

    /** @return array<int,array<string,mixed>> */
    public function expectedRows(Organization $organization, FinancePeriod $period, ?Store $store, ?int $limit = 100): array
    {
        $query = FinanceExpectedCollection::query()->withoutGlobalScopes()->where('organization_id', $organization->id)
            ->whereBetween('expected_date', [$period->start->toDateString(), $period->end->toDateString()])
            ->when($store, fn ($query) => $query->where('store_id', $store->id))
            ->with(['salesOrder:id,organization_id,store_id,order_number,customer_id,total_incl_tax,currency_code', 'salesOrder.customer:id,display_name,company_name'])
            ->withSum('matches as matched_amount', 'amount')->orderBy('expected_date');
        if ($limit !== null) {
            $query->limit($limit);
        }
        $today = FinancePeriod::businessToday($organization);

        return $query->get()
            ->map(function (FinanceExpectedCollection $row) use ($today) {
                $matched = Decimal::normalize((string) ($row->matched_amount ?? '0'));
                $remaining = Decimal::subtract((string) $row->expected_amount, $matched);
                $status = $row->state === 'cancelled' ? 'cancelled' : (Decimal::compare($remaining, '0.0000') <= 0 ? 'received' : (Decimal::compare($matched, '0.0000') > 0 ? 'partial' : ($row->expected_date->lt($today) ? 'overdue' : 'planned')));

                return ['id' => $row->id, 'sales_order_id' => $row->sales_order_id, 'order_number' => $row->salesOrder->order_number,
                    'customer' => $row->salesOrder->customer?->company_name ?: $row->salesOrder->customer?->display_name ?: '—', 'label' => $row->label,
                    'reference' => $row->reference, 'expected_date' => $row->expected_date->toDateString(), 'amount' => (string) $row->expected_amount,
                    'matched' => $matched, 'remaining' => $remaining, 'currency_code' => $row->currency_code, 'status' => $status, 'notes' => $row->notes];
            })->all();
    }
}
