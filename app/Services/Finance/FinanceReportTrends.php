<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * UX-R09 — six monthly points ending with the selected month, from the SAME services as the monthly reports (no calculation of its
 * own beyond "invoicing = invoices - issued credit notes", the invoicing page's definition). The commercial monthly totals add every
 * currency together, so they are only published when the window holds a single one; receipts are always split per currency.
 */
class FinanceReportTrends
{
    public const MONTHS = 6;

    public function __construct(private readonly FinanceMonthlyReportService $report) {}

    /** @return array{commercial_currency:?string, months:list<array{month:string, label:string, sales:?string, invoicing:?string}>, receipts:array<string, list<array{month:string, gross:string, refunds:string, net:string}>>} */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $periods = [];
        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $periods[] = FinancePeriod::fromMonth($period->start->copy()->subMonthsNoOverflow($i)->format('Y-m'));
        }
        $currencies = $this->commercialCurrencies($organization, $periods[0], $period, $store);
        $single = count($currencies) <= 1;

        $months = [];
        $flows = [];
        foreach ($periods as $p) {
            $months[] = [
                'month' => $p->month, 'label' => $p->label(),
                'sales' => $single ? $this->report->ventesNettesTotal($organization, $p, $store) : null,
                'invoicing' => $single ? Decimal::subtract($this->report->facturationTotal($organization, $p, $store), $this->report->creditNotesTotal($organization, $p, $store)) : null,
            ];
            $flows[$p->month] = $this->report->receiptFlowsByCurrency($organization, $p, $store);
        }

        $receipts = [];
        $seen = array_unique(array_merge([], ...array_map('array_keys', array_values($flows))));
        sort($seen);
        foreach ($seen as $currency) {
            foreach ($flows as $month => $byCurrency) {
                $receipts[$currency][] = ['month' => $month] + ($byCurrency[$currency] ?? ['gross' => '0.0000', 'refunds' => '0.0000', 'net' => '0.0000']);
            }
        }

        return ['commercial_currency' => $single ? ($currencies[0] ?? 'MAD') : null, 'months' => $months, 'receipts' => $receipts];
    }

    /** @return list<string> */
    private function commercialCurrencies(Organization $organization, FinancePeriod $first, FinancePeriod $last, ?Store $store): array
    {
        $in = fn (string $table, string $column) => DB::table($table)->where('organization_id', $organization->getKey())->whereNull('sandbox_id')
            ->when($store, fn ($q) => $q->where('store_id', $store->getKey()))
            ->where($column, '>=', $first->start->toDateString())->where($column, '<', $last->end->copy()->addDay()->toDateString())
            ->distinct()->pluck('currency_code');

        return $in('sales_orders', 'sale_date')->merge($in('invoices', 'invoice_date'))->unique()->sort()->values()->all();
    }
}
