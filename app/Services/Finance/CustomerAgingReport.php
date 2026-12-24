<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Receivable aging by customer, as of a date (Finance clients: "Balance âgée", the aging report export and the credit-risk view).
 *
 * Built on FinanceReceivablesService::customerPositionsAsOf(): the SAME order-specific operands as every other receivable
 * figure, so the report reconciles with the account pages and the dashboard. Two disjoint categories are summed per band:
 *  - invoice receivables (issued invoices, due date = invoices.due_date), and
 *  - unbilled commercial exposure (confirmed orders without an issued invoice, due date = sales_orders.due_date).
 * Bands: not due, 1-30, 31-60, 61-90, over 90 days past due, and a SEPARATE "undated" band (no due date is ever invented).
 * Basis date = $asOf. Scope = the whole organization (or one store).
 * `rows` / `totals` hold customers linked to a customer record ONLY. Orders and invoices without a customer are stated apart
 * in `anonymous` / `anonymous_totals` (never hidden, never attributed to a customer), and `grand_totals` = totals +
 * anonymous_totals is the whole debt.
 * Amounts are never added across currencies: totals are per currency.
 */
final class CustomerAgingReport
{
    public const BANDS = ['not_due', '1_30', '31_60', '61_90', '90_plus', 'undated'];

    public const PER_PAGE = 50;

    public const ANONYMOUS_LABEL = 'Commandes sans client';

    public function __construct(private readonly FinanceReceivablesService $receivables) {}

    /**
     * EVERY customer is evaluated (chunked by id, constant memory per chunk): totals and the row count never depend on the page shown.
     * `$page = null` returns every row (exports); otherwise only that page of rows is returned, with the grand totals of the whole report.
     *
     * The anonymous lines are not paginated: they are returned whole with every page.
     *
     * @return array{as_of:string, rows:list<array<string,mixed>>, totals:array<string,array<string,string>>, anonymous:list<array<string,mixed>>, anonymous_totals:array<string,array<string,string>>, grand_totals:array<string,array<string,string>>, truncated:bool, total_rows:int, page:int, pages:int, per_page:int}
     */
    public function build(Organization $organization, ?Store $store, Carbon $asOf, ?int $page = null, int $perPage = self::PER_PAGE): array
    {
        $organizationId = (int) $organization->getKey();
        $storeIds = $store ? [(int) $store->getKey()] : DB::table('stores')->where('organization_id', $organizationId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $rows = [];
        $totals = [];
        DB::table('customers')->where('organization_id', $organizationId)->orderBy('id')->select(['id', 'display_name', 'company_name'])
            ->chunkById(1000, function ($customers) use ($organization, $storeIds, $asOf, &$rows, &$totals) {
                $this->accumulate($organization, $customers, $storeIds, $asOf, $rows, $totals);
            });
        usort($rows, fn ($a, $b) => Decimal::compare((string) ($b['total'] ?? '0'), (string) ($a['total'] ?? '0')) ?: strcmp((string) $a['customer'], (string) $b['customer']));
        $count = count($rows);
        $perPage = max(1, $perPage);
        $pages = max(1, intdiv($count + $perPage - 1, $perPage));
        $page = $page === null ? null : min(max(1, $page), $pages);
        [$anonymous, $anonymousTotals] = $this->anonymous($organization, $storeIds, $asOf);
        $grandTotals = $totals;
        foreach ($anonymousTotals as $currency => $sums) {
            $this->addTo($grandTotals, $currency, $sums);
        }

        return ['as_of' => $asOf->toDateString(), 'rows' => $page === null ? $rows : array_slice($rows, ($page - 1) * $perPage, $perPage), 'totals' => $totals,
            'anonymous' => $anonymous, 'anonymous_totals' => $anonymousTotals, 'grand_totals' => $grandTotals, 'truncated' => false,
            'total_rows' => $count, 'page' => $page ?? 1, 'pages' => $page === null ? 1 : $pages, 'per_page' => $perPage];
    }

    /** @param  Collection<int, object>  $customers */
    private function accumulate(Organization $organization, $customers, array $storeIds, Carbon $asOf, array &$rows, array &$totals): void
    {
        $positions = $this->receivables->customerPositionsAsOf($organization, $customers->pluck('id')->all(), $storeIds, $asOf, $asOf);
        foreach ($customers as $customer) {
            $p = $positions[$customer->id] ?? null;
            if ($p === null) {
                continue;
            }
            // One line per (customer, currency). A customer holding several currencies is NOT dropped: the engine's per-currency figures are
            // reliable, each currency is its own line and total, and nothing is ever added across currencies or replaced by zero.
            $multi = count($p['by_currency']) > 1;
            $byCurrency = $p['by_currency'];
            ksort($byCurrency);
            foreach ($byCurrency as $currency => $c) {
                $line = $this->line($c);
                if ($line === null) {
                    continue;
                }
                $currency = (string) $currency;
                $rows[] = ['customer_id' => $customer->id, 'customer' => $customer->display_name, 'currency_code' => $currency, 'mixed_currency' => false, 'multi_currency' => $multi] + $line;
                $this->addTo($totals, $currency, $this->figures($line));
            }
        }
    }

    /**
     * Debt of the orders / invoices without a customer, one line per currency.
     *
     * @param  list<int>  $storeIds
     * @return array{0: list<array<string,mixed>>, 1: array<string,array<string,string>>}
     */
    private function anonymous(Organization $organization, array $storeIds, Carbon $asOf): array
    {
        $anonymousId = FinanceReceivablesService::ANONYMOUS_CUSTOMER;
        $byCurrency = $this->receivables->customerPositionsAsOf($organization, [$anonymousId], $storeIds, $asOf, $asOf)[$anonymousId]['by_currency'] ?? [];
        ksort($byCurrency);
        $rows = [];
        $totals = [];
        foreach ($byCurrency as $currency => $c) {
            $line = $this->line($c);
            if ($line === null) {
                continue;
            }
            $currency = (string) $currency;
            $rows[] = ['customer_id' => null, 'customer' => self::ANONYMOUS_LABEL, 'currency_code' => $currency, 'mixed_currency' => false, 'multi_currency' => false, 'anonymous' => true] + $line;
            $this->addTo($totals, $currency, $this->figures($line));
        }

        return [$rows, $totals];
    }

    /**
     * The figures of one position in one currency (invoice + unbilled, per band); null when nothing is owed.
     *
     * @param  array<string,string>  $c
     * @return array{receivable:string, unbilled:string, total:string, overdue:string, bands:array<string,string>}|null
     */
    private function line(array $c): ?array
    {
        $total = Decimal::add($c['receivable'], $c['unbilled']);
        if (Decimal::compare($total, '0') <= 0) {
            return null;
        }
        $bands = [
            'not_due' => Decimal::add($c['not_due'], $c['unbilled_not_due']),
            '1_30' => Decimal::add($c['band_1_30'], $c['unbilled_band_1_30']),
            '31_60' => Decimal::add($c['band_31_60'], $c['unbilled_band_31_60']),
            '61_90' => Decimal::add($c['band_61_90'], $c['unbilled_band_61_90']),
            '90_plus' => Decimal::add($c['band_90_plus'], $c['unbilled_band_90_plus']),
            'undated' => Decimal::add($c['undated'], $c['unbilled_undated']),
        ];
        $overdue = Decimal::add(Decimal::add(Decimal::add($bands['1_30'], $bands['31_60']), $bands['61_90']), $bands['90_plus']);

        return ['receivable' => $c['receivable'], 'unbilled' => $c['unbilled'], 'total' => $total, 'overdue' => $overdue, 'bands' => $bands];
    }

    /** @return array<string,string> a line flattened to the keys of the totals */
    private function figures(array $line): array
    {
        return array_diff_key($line, ['bands' => true]) + $line['bands'];
    }

    /**
     * @param  array<string,array<string,string>>  $totals
     * @param  array<string,string>  $figures
     */
    private function addTo(array &$totals, string $currency, array $figures): void
    {
        $totals[$currency] ??= array_fill_keys(array_merge(['receivable', 'unbilled', 'total', 'overdue'], self::BANDS), '0.0000');
        foreach ($figures as $key => $value) {
            $totals[$currency][$key] = Decimal::add($totals[$currency][$key], $value);
        }
    }
}
