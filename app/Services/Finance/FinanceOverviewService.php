<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GF-02: the payload of the single Finance overview (« Vue d'ensemble »).
 *
 * COMPOSITION ONLY. Every figure comes from the service that already owns it (balances, receipt flows, receivables, the customer
 * collection forecast, the obligation KPIs, the treasury forecast); nothing here recalculates, converts or estimates. Amounts
 * keep the CurrencyTotals convention (a plain string in the platform currency, otherwise one figure per currency): currencies
 * are never added together.
 *
 * Four kinds of figure are kept in separate blocks so they are never read as one another:
 *   - `cash`       what is on the accounts today (a position, never a flow, never a forecast);
 *   - `flows`      what moved during the month (receipts, disbursements, net cash movement — NOT a profit);
 *   - `positions`  what customers owe / what is owed to suppliers (open balances as of the period);
 *   - `activity`   what was sold and what was invoiced this month (commercial documents, NOT cash).
 *
 * Authorization: a block the user may not read is `null` — never an empty or zero figure — and its data is not queried.
 * `finance.view` is the page's entry permission; bank balances need `financial_accounts.view`, supplier obligations and
 * disbursements need `finance.monthly_situation.view`.
 */
final class FinanceOverviewService
{
    public function __construct(
        private readonly FinanceMonthlyReportService $report,
        private readonly FinancialAccountBalanceService $balances,
        private readonly FinanceReceivablesService $receivables,
        private readonly CustomerCollectionForecast $collections,
        private readonly FinanceMonthlySituationService $obligations,
        private readonly FinanceTreasuryForecastService $treasury,
    ) {}

    /** @return array<string,mixed> */
    public function build(Organization $organization, User $user, FinancePeriod $period, ?Store $store): array
    {
        $can = [
            'accounts' => $user->hasPermission($organization, 'financial_accounts.view'),
            'obligations' => $user->hasPermission($organization, 'finance.monthly_situation.view'),
            'receivables' => $user->hasPermission($organization, 'finance.receivables.view') || $user->hasPermission($organization, 'finance.view'),
        ];
        $today = FinancePeriod::businessToday($organization);
        $previous = FinancePeriod::fromMonth($period->start->copy()->subMonthNoOverflow()->format('Y-m'));
        $historical = $period->end->lt($today);
        $asOf = $historical ? $period->end : $today;

        return [
            'mode' => $historical ? 'historical' : ($period->start->gt($today) ? 'future' : 'current'),
            'can' => $can,
            'cash' => $can['accounts'] ? $this->cash($organization, $asOf, $store) : null,
            'flows' => $this->flows($organization, $period, $previous, $store, $can['obligations']),
            'positions' => [
                'customers' => $can['receivables'] ? $this->customerPosition($organization, $asOf, $today, $store, $historical) : null,
                'suppliers' => $can['obligations'] ? $this->supplierPosition($organization, $period, $store) : null,
            ],
            'activity' => $this->activity($organization, $period, $previous, $store),
            'forecast' => $can['obligations'] && ! $historical ? $this->forecast($organization, $period, $store) : null,
        ];
    }

    /**
     * Posted outgoing payments dated in the month, per currency (the single definition of « décaissements » for the overview and
     * the treasury workspace).
     *
     * @return array<string,string>
     */
    public function disbursements(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        return DB::table('finance_outgoing_payments')->where('organization_id', $organization->getKey())->where('status', 'posted')
            ->when($store, fn ($query) => $query->where('store_id', $store->getKey()))
            ->whereDate('payment_date', '>=', $period->start->toDateString())->whereDate('payment_date', '<=', $period->end->toDateString())
            ->groupBy('currency_code')->orderBy('currency_code')->select('currency_code')->selectRaw('ROUND(SUM(amount), 4) as total')->get()
            ->mapWithKeys(fn ($row) => [(string) $row->currency_code => Decimal::normalize((string) $row->total)])->all();
    }

    /**
     * Balances are ORGANIZATION-WIDE (an account is not owned by a store); the store filter only scopes the flows and positions.
     * A currency whose accounts do not all have an opening position has NO available figure (null): never zero.
     *
     * @return array<string,mixed>
     */
    private function cash(Organization $organization, CarbonInterface $asOf, ?Store $store): array
    {
        $position = $this->balances->organizationPosition($organization, $asOf);
        $byCurrency = [];
        foreach ($position['accounts'] as $account) {
            $currency = (string) $account['currency_code'];
            $row = $byCurrency[$currency] ?? ['accounts' => 0, 'unconfigured' => 0, 'total' => '0.0000'];
            $row['accounts']++;
            if ($account['configured']) {
                $row['total'] = Decimal::add($row['total'], $account['balance']);
            } else {
                $row['unconfigured']++;
            }
            $byCurrency[$currency] = $row;
        }
        ksort($byCurrency);
        $available = [];
        $incomplete = [];
        foreach ($byCurrency as $currency => $row) {
            if ($row['unconfigured'] === 0) {
                $available[$currency] = $row['total'];
            } else {
                $incomplete[] = $currency;
            }
        }

        return [
            'as_of' => $position['as_of'],
            'available' => $available === [] ? null : CurrencyTotals::present($available),
            'incomplete_currencies' => $incomplete,
            'accounts_count' => count($position['accounts']),
            'unconfigured_count' => $position['unconfigured_count'],
            'organization_wide' => true,
            'store_filter_ignored' => $store !== null,
        ];
    }

    /**
     * Actual money that moved in the month. Net movement = net receipts − disbursements, per currency, only when BOTH sides are
     * readable. It is a cash movement, never a profit. No internal-transfer functionality exists in the ERP, so there is nothing to
     * exclude from these totals (documented in docs/finance/gf/UNSUPPORTED.md).
     *
     * @return array<string,mixed>
     */
    private function flows(Organization $organization, FinancePeriod $period, FinancePeriod $previous, ?Store $store, bool $canSeeDisbursements): array
    {
        $current = $this->flowsOf($organization, $period, $store, $canSeeDisbursements);
        $before = $this->flowsOf($organization, $previous, $store, $canSeeDisbursements);

        return ['current' => $current, 'previous' => $before, 'disbursements_visible' => $canSeeDisbursements];
    }

    /** @return array<string,mixed> */
    private function flowsOf(Organization $organization, FinancePeriod $period, ?Store $store, bool $withDisbursements): array
    {
        $receipts = $this->report->receiptFlowsByCurrency($organization, $period, $store);
        $out = $withDisbursements ? $this->disbursements($organization, $period, $store) : null;
        $net = null;
        if ($out !== null) {
            $net = [];
            foreach (array_unique([...array_keys($receipts), ...array_keys($out)]) as $currency) {
                $net[$currency] = Decimal::subtract($receipts[$currency]['net'] ?? '0.0000', $out[$currency] ?? '0.0000');
            }
        }

        return [
            'receipts' => CurrencyTotals::present(array_map(fn (array $r) => $r['net'], $receipts)),
            'receipts_gross' => CurrencyTotals::present(array_map(fn (array $r) => $r['gross'], $receipts)),
            'refunds' => CurrencyTotals::present(array_map(fn (array $r) => $r['refunds'], $receipts)),
            'disbursements' => $out === null ? null : CurrencyTotals::present($out),
            'net_movement' => $net === null ? null : CurrencyTotals::present($net),
        ];
    }

    /**
     * What customers owe (open order exposure) and when it is expected. Overdue and upcoming come from the customer collection
     * forecast (schedules, promises, due dates) — the same figures as « Suivi des créances ».
     *
     * @return array<string,mixed>
     */
    public function customerPosition(Organization $organization, CarbonInterface $asOf, CarbonInterface $today, ?Store $store, bool $historical): array
    {
        $exposure = $this->receivables->orderExposureByCurrencyAsOf($organization, Carbon::parse($asOf->toDateString()), $store);
        $result = [
            'outstanding' => $exposure['total'],
            'unpaid_count' => $exposure['status_counts']['unpaid'] ?? 0,
            'partial_count' => $exposure['status_counts']['partially_paid'] ?? 0,
            'overdue' => null,
            'upcoming_30d' => null,
            'undated' => null,
        ];
        if ($historical) {
            return $result;
        }
        $forecast = $this->collections->build($organization, $store, Carbon::parse($today->toDateString()));
        $pick = fn (array $buckets) => CurrencyTotals::present(array_filter(array_map(
            function (array $by) use ($buckets) {
                $sum = '0.0000';
                foreach ($buckets as $bucket) {
                    $sum = Decimal::add($sum, $by[$bucket] ?? '0.0000');
                }

                return $sum;
            },
            $forecast['by_currency'],
        ), fn (string $v) => Decimal::compare($v, '0') !== 0));
        $result['overdue'] = $pick(['overdue']);
        // The next four 7-day windows ≈ the next 28 days: the forecast's own buckets, never re-dated here.
        $result['upcoming_30d'] = $pick(['w1', 'w2', 'w3', 'w4']);
        $result['undated'] = $pick(['undated']);
        $result['truncated'] = (bool) $forecast['truncated'];

        return $result;
    }

    /**
     * Supplier-side obligations. `kpis` are the month's obligations (planned / paid / remaining) plus what was already overdue
     * before it; `outstanding` is everything unpaid and due up to the end of the month, split between suppliers and other
     * recurring charges so supplier invoices and their obligations are listed ONCE (an invoice's installments ARE obligations).
     *
     * @return array<string,mixed>
     */
    private function supplierPosition(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $kpis = $this->obligations->kpis($organization, $period, $store);
        $overdue = $this->overdueNow($organization, $period, $store);
        $bySupplier = [];
        $byCharge = [];
        foreach ($this->obligations->remainingByCategory($organization, $period, $store) as $row) {
            if ($row['category'] === 'supplier') {
                $bySupplier[$row['currency_code']] = Decimal::add($bySupplier[$row['currency_code']] ?? '0.0000', $row['amount']);
            } else {
                $byCharge[$row['currency_code']] = Decimal::add($byCharge[$row['currency_code']] ?? '0.0000', $row['amount']);
            }
        }

        return [
            'month_planned' => $kpis['planned'],
            'month_paid' => $kpis['paid'],
            'month_remaining' => $kpis['remaining'],
            'overdue' => $overdue,
            'suppliers_outstanding' => $bySupplier === [] ? '0.0000' : CurrencyTotals::present($bySupplier),
            'charges_outstanding' => $byCharge === [] ? '0.0000' : CurrencyTotals::present($byCharge),
        ];
    }

    /**
     * What is unpaid and already past its due date (today, or the end of a past month), per currency. It comes from the same
     * per-supplier summary the expenses register shows, so the headline and the table always agree. (The month-end KPI « overdue »
     * only counts what was already late BEFORE the month started.)
     *
     * @return string|array<string,string>
     */
    public function overdueNow(Organization $organization, FinancePeriod $period, ?Store $store): string|array
    {
        $byCurrency = [];
        foreach ($this->obligations->supplierSummary($organization, $period, $store) as $row) {
            $byCurrency[$row['currency_code']] = Decimal::add($byCurrency[$row['currency_code']] ?? '0.0000', $row['overdue']);
        }

        return $byCurrency === [] ? '0.0000' : CurrencyTotals::present($byCurrency);
    }

    /**
     * Sales and invoicing are two different indicators (an order is not an invoice, an invoice is not cash).
     *
     * @return array<string,mixed>
     */
    private function activity(Organization $organization, FinancePeriod $period, FinancePeriod $previous, ?Store $store): array
    {
        $pick = fn (FinancePeriod $p) => array_intersect_key($this->report->situation($organization, $p, $store), array_flip(['ventes_nettes', 'facturation']));

        return ['current' => $pick($period), 'previous' => $pick($previous)];
    }

    /**
     * Projection of the current or a future month, kept apart from the balances: expected receipts entered by hand and
     * obligations still due. `projected` / `shortage` are null while an account has no opening position.
     *
     * @return array<string,mixed>
     */
    private function forecast(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $forecast = $this->treasury->forecast($organization, $period, $store);

        return array_intersect_key($forecast, array_flip(['expected', 'remaining_outflows', 'overdue', 'projected', 'shortage']));
    }

    /**
     * GF-06: instruments still in flight. They are NOT available cash: a cheque only becomes money when it clears. Incoming ones
     * (received, in portfolio, submitted) come from the customer collection forecast; issued ones from the supplier instruments.
     *
     * @return array{incoming: array<string, array{count:int, amount:string}>|null, outgoing: array<string, array{count:int, amount:string}>|null}
     */
    public function pendingInstruments(Organization $organization, ?Store $store, bool $incoming, bool $outgoing): array
    {
        $in = null;
        if ($incoming) {
            $in = $this->collections->build($organization, $store, Carbon::parse(FinancePeriod::businessToday($organization)->toDateString()))['instrument_totals'];
        }
        $out = null;
        if ($outgoing) {
            $out = DB::table('finance_payment_instruments')->where('organization_id', $organization->getKey())->whereIn('state', ['issued', 'presented'])
                ->when($store, fn ($query) => $query->where('store_id', $store->getKey()))
                ->groupBy('currency_code')->orderBy('currency_code')->selectRaw('currency_code, COUNT(*) as n, SUM(amount) as total')->get()
                ->mapWithKeys(fn ($row) => [(string) $row->currency_code => ['count' => (int) $row->n, 'amount' => Decimal::normalize((string) $row->total)]])->all();
        }

        return ['incoming' => $in, 'outgoing' => $out];
    }
}
