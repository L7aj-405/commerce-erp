<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\Store;
use App\Services\SalesMarginReportService;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finance clients dashboard payload. It computes NOTHING of its own: every figure is the output of the authoritative service the
 * detail pages use, so the dashboard always reconciles with them for the same period, store and date.
 *
 *  PERIOD FLOWS (what happened between the first and last day of the month)
 *   - sales_ht, sales_ttc_net  : SalesMarginReportService net HT of confirmed sales minus received returns / situation `ventes_nettes`
 *   - billing_net_ttc          : situation `facturation` (issued invoices minus credit notes)
 *   - collections_gross / refunds / collections_net : situation `encaissements` / `remboursements` / `net_encaisse`
 *  BALANCES (position on ONE day = FinancePositionDate: today by default, or an explicit cutoff; NEVER the end of the reporting month;
 *            per currency - never added across currencies)
 *   - receivable, overdue, unbilled, undated : CustomerAgingReport grand totals (same as "Balance âgée") evaluated at that date,
 *     orders without a customer included; `customer_total` + `anonymous_total` = total. `customer_overdue` / `customer_undated`
 *     back the work list, which only ever concerns identified customers.
 *   - refund_obligations : FinanceReceivablesService::refundObligationAsOf at that date
 *   - (moved to `current_state`, dated to today) advances, pending_instruments : current unallocated customer advances / instruments not yet cleared
 *  UX-R05 additions (all read from the same services, nothing recomputed):
 *   - balances.upcoming       : the aging `not_due` band (dated, not yet due) so overdue + upcoming + undated = the headline total
 *   - balances.refund_by_currency : refundObligationAsOf() split by currency (the scalar adds currencies; only valid for one currency)
 *   - balances.refundable_by_currency / refund_rounding_by_currency : the same obligation split into what can be paid out now and
 *     the sub-minor-unit rounding difference (ReturnRefundBoundary; refundable + rounding = refund_by_currency)
 *   - balances.multi_currency_customers : customers holding several currencies. They ARE in the totals: each currency is its own line, from the
 *     engine's per-currency figures (never summed across currencies); the page only tells the reader that these customers appear in more than one currency.
 *   - balances.opening_by_currency : remaining opening-balance debt (organization-wide: opening balances carry no store), shown beside the
 *     headline and never merged into it; headline + opening = the register's « Total à encaisser ».
 *   - work : who to chase / what to review today, ranked WITHIN each currency (never across currencies).
 *  FORWARD LOOK
 *   - expected_collections : CustomerCollectionForecast windows w1..w4 (each balance counted once)
 *   - credit alerts : CustomerCreditGuard::exposures() for customers that have financial terms
 *  TRENDS : the same monthly flow services for the last six months (period flows only).
 */
final class CustomerFinanceDashboard
{
    public function __construct(
        private readonly FinanceMonthlyReportService $report,
        private readonly CustomerAgingReport $aging,
        private readonly CustomerFinancialPositionService $positions,
        private readonly CustomerCollectionForecast $forecast,
        private readonly CustomerCreditGuard $credit,
        private readonly SalesMarginReportService $margin,
        private readonly FinanceReceivablesService $receivables,
    ) {}

    /**
     * Customer money received and not (yet) applied to an order or an opening balance, per currency. With a period: only the
     * receipts dated in it.
     *
     * @return array<string, string>
     */
    public function unallocatedReceipts(Organization $organization, ?Store $store, ?FinancePeriod $period = null): array
    {
        $orgId = $organization->getKey();

        return $this->perCurrency(DB::table('payments as p')->leftJoinSub(
            DB::table('payment_allocations')->where('organization_id', $orgId)->groupBy('payment_id')->select('payment_id')->selectRaw('SUM(amount) as allocated'), 'a', 'a.payment_id', '=', 'p.id')
            ->where('p.organization_id', $orgId)->where('p.status', 'posted')->whereNotNull('p.customer_id')->when($store, fn ($q) => $q->where('p.store_id', $store->getKey()))
            ->when($period, fn ($q) => $q->whereDate('p.payment_date', '>=', $period->start->toDateString())->whereDate('p.payment_date', '<=', $period->end->toDateString()))
            ->groupBy('p.currency_code')->select('p.currency_code')->selectRaw('ROUND(SUM(p.amount - COALESCE(a.allocated, 0) - '.CustomerAdvanceBalance::openingAppliedSql('p').'), 4) as total')->get());
    }

    /**
     * Six months of net sales and net receipts, one series per currency (never one axis for two currencies).
     *
     * @return list<array{currency: string, points: list<array{month: string, sales: string, collections: string}>}>
     */
    public function monthlyTrend(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[] = FinancePeriod::fromMonth($period->start->copy()->subMonthsNoOverflow($i)->format('Y-m'));
        }
        $trend = [];
        foreach (CurrencyTotals::of($organization) as $currency) {
            $points = array_map(fn (FinancePeriod $p) => ['month' => $p->month, 'sales' => $this->report->ventesNettesTotal($organization, $p, $store, $currency),
                'collections' => Decimal::subtract($this->report->encaissementsTotal($organization, $p, $store, $currency), $this->report->refundsTotal($organization, $p, $store, $currency))], $months);
            if (array_filter($points, fn (array $p) => Decimal::compare($p['sales'], '0') !== 0 || Decimal::compare($p['collections'], '0') !== 0) !== []) {
                $trend[] = ['currency' => $currency, 'points' => $points];
            }
        }

        return $trend;
    }

    /** @return array<string, mixed> */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store, ?FinancePositionDate $position = null): array
    {
        // BALANCES are a position on ONE day, independent of the reporting month: today unless an explicit cutoff was chosen.
        $position ??= FinancePositionDate::resolve($organization, null);
        $orgId = $organization->getKey();
        $situation = $this->report->situation($organization, $period, $store);
        $aging = $this->aging->build($organization, $store, $position->date);
        // Operational forecast: anchored on the organization's current business date (shown on the page), never on a reporting month.
        $today = BusinessTime::today($organization);
        $forecast = $this->forecast->build($organization, $store, Carbon::parse($today));

        $balances = [];
        foreach ($aging['grand_totals'] as $currency => $t) {
            $balances[$currency] = ['receivable' => $t['receivable'], 'unbilled' => $t['unbilled'], 'overdue' => $t['overdue'], 'upcoming' => $t['not_due'], 'undated' => $t['undated'], 'total' => $t['total'],
                'customer_total' => $aging['totals'][$currency]['total'] ?? '0.0000', 'anonymous_total' => $aging['anonymous_totals'][$currency]['total'] ?? '0.0000',
                'customer_overdue' => $aging['totals'][$currency]['overdue'] ?? '0.0000', 'customer_undated' => $aging['totals'][$currency]['undated'] ?? '0.0000'];
        }
        $refundByCurrency = $this->receivables->refundObligationByCurrencyAsOf($organization, $position->date, $store);
        $refundObligations = CurrencyTotals::present($refundByCurrency);
        $refundSplit = $this->receivables->refundObligationSplitByCurrencyAsOf($organization, $position->date, $store);
        $multiCurrency = count(array_unique(array_column(array_filter($aging['rows'], fn (array $row) => $row['multi_currency'] ?? false), 'customer_id')));
        $expected = [];
        foreach ($forecast['by_currency'] as $currency => $buckets) {
            $expected[$currency] = Decimal::add(Decimal::add(Decimal::add($buckets['w1'], $buckets['w2']), $buckets['w3']), $buckets['w4']);
        }
        $advances = $this->unallocatedReceipts($organization, $store);
        $instruments = $this->perCurrency(DB::table('customer_payment_instruments')->where('organization_id', $orgId)->whereIn('state', ['received', 'in_portfolio', 'submitted'])
            ->when($store, fn ($q) => $q->where('store_id', $store->getKey()))->groupBy('currency_code')->select('currency_code')->selectRaw('ROUND(SUM(amount), 4) as total')->get());

        $termCustomers = DB::table('customer_financial_terms')->where('organization_id', $orgId)->where(fn ($q) => $q->where('credit_enabled', true)->orWhere('financial_status', 'blocked'))
            ->limit(500)->get(['customer_id', 'credit_enabled', 'credit_limit', 'financial_status']);
        $exposures = $this->credit->exposures($organization, $termCustomers->pluck('customer_id')->map(fn ($id) => (int) $id)->all());
        $over = 0;
        $blocked = 0;
        $withOverdue = 0;
        foreach ($termCustomers as $t) {
            $e = $exposures[$t->customer_id];
            $blocked += $t->financial_status === 'blocked' ? 1 : 0;
            $over += ($t->credit_enabled && $t->credit_limit !== null && Decimal::compare($e['exposure'], Decimal::normalize((string) $t->credit_limit)) > 0) ? 1 : 0;
            $withOverdue += Decimal::compare($e['overdue'], '0') > 0 ? 1 : 0;
        }

        $trend = $this->monthlyTrend($organization, $period, $store);

        $salesHt = [];
        foreach ($situation['currencies'] as $currency) {
            $salesHt[$currency] = $this->margin->forPeriod($organization, $period->start, $period->end, $store, currency: $currency)['net_revenue_excl_tax'];
        }

        return [
            'situation' => $situation,
            'flows' => [
                'sales_ht' => CurrencyTotals::present($salesHt),
                'sales_ttc_net' => $situation['ventes_nettes'], 'billing_net_ttc' => $situation['facturation'], 'collections_gross' => $situation['encaissements'],
                'refunds' => $situation['remboursements'], 'collections_net' => $situation['net_encaisse'],
                // The figures above are presented per currency (CurrencyTotals); receipts also keep their gross / refunds / net split.
                'receipts_by_currency' => $this->report->receiptFlowsByCurrency($organization, $period, $store),
            ],
            'balances' => ['as_of' => $position->date->toDateString(), 'kind' => $position->kind, 'by_currency' => $balances, 'refund_obligations' => $refundObligations,
                'refund_by_currency' => $refundByCurrency, 'multi_currency_customers' => $multiCurrency,
                'refundable_by_currency' => array_map(fn (array $split) => $split['refundable'], $refundSplit),
                'refund_rounding_by_currency' => array_map(fn (array $split) => $split['rounding_difference'], $refundSplit),
                // Historical debt: part of a customer's « Total à encaisser » but NOT of invoices / orders, so it is never in the aging buckets; shown apart.
                'opening_by_currency' => $this->positions->openingDebtByCurrency($organization, $position->date)],
            'work' => $this->work($organization, $store, $aging['rows'], $today),
            // CURRENT-STATE indicators: they have no as-of reconstruction, so they are always dated to the business today and never shown as a historical / projected balance.
            'current_state' => ['as_of' => $position->today->toDateString(), 'advances' => $advances, 'pending_instruments' => $instruments, 'credit_alerts' => ['over_limit' => $over, 'blocked' => $blocked, 'with_overdue' => $withOverdue]],
            'expected_collections' => ['by_currency' => $expected, 'window' => '28 jours', 'reference_date' => $today],
            'trend' => $trend,
            'truncated' => $aging['truncated'] || $forecast['truncated'],
        ];
    }

    /**
     * Today's work list. Customers are ranked by their overdue amount INSIDE each currency: ranking MAD against EUR would be meaningless.
     * Promises are a follow-up aid (never a financial fact): counted open, and due today or earlier on the organization's business date.
     *
     * @param  list<array<string, mixed>>  $rows  aging rows (the very rows behind the balances)
     * @return array<string, mixed>
     */
    private function work(Organization $organization, ?Store $store, array $rows, string $today): array
    {
        $overdue = [];
        $undated = [];
        foreach ($rows as $row) {
            $currency = (string) $row['currency_code'];
            if (Decimal::compare($row['overdue'], '0') > 0) {
                $overdue[$currency][] = ['customer_id' => (int) $row['customer_id'], 'customer' => $row['customer'], 'overdue' => $row['overdue'], 'total' => $row['total']];
            }
            if (Decimal::compare($row['bands']['undated'], '0') > 0) {
                $undated[$currency] = ($undated[$currency] ?? 0) + 1;
            }
        }
        $overdueCustomers = [];
        foreach ($overdue as $currency => $list) {
            usort($list, fn (array $a, array $b) => Decimal::compare($b['overdue'], $a['overdue']) ?: strcmp($a['customer'], $b['customer']));
            $overdueCustomers[$currency] = ['count' => count($list), 'top' => array_slice($list, 0, 5)];
        }
        ksort($overdueCustomers);
        ksort($undated);

        $promises = DB::table('customer_payment_promises as promise')->where('promise.organization_id', $organization->getKey())->where('promise.status', 'open')
            ->when($store, fn ($q) => $q->join('sales_orders as promised_order', 'promised_order.id', '=', 'promise.sales_order_id')->where('promised_order.store_id', $store->getKey()))
            ->selectRaw('COUNT(*) as open_count, COALESCE(SUM(CASE WHEN promise.promised_date <= ? THEN 1 ELSE 0 END), 0) as due_count', [$today])->first();

        // A promise may have no order, hence no store: under a store filter it cannot be attributed to that store and is NOT counted in
        // `open` / `due`; it is reported apart so the page can say so instead of silently losing it.
        $withoutOrder = $store ? (int) DB::table('customer_payment_promises')->where('organization_id', $organization->getKey())->where('status', 'open')->whereNull('sales_order_id')->count() : 0;

        return ['overdue_customers' => $overdueCustomers, 'undated_customers' => $undated,
            'promises' => ['open' => (int) ($promises->open_count ?? 0), 'due' => (int) ($promises->due_count ?? 0), 'without_order' => $withoutOrder]];
    }

    /** @param Collection<int, object> $rows @return array<string, string> */
    private function perCurrency($rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->currency_code] = Decimal::normalize((string) $row->total);
        }

        return $out;
    }
}
