<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Carbon;

/** « Créances clients »: the aged balance by customer and currency (CustomerAgingReport). */
class ReceivablesAgingReport extends FinanceReport
{
    private const BAND_LABELS = ['not_due' => 'Non échu', '1_30' => '1-30 j', '31_60' => '31-60 j', '61_90' => '61-90 j', '90_plus' => '> 90 j', 'undated' => 'Sans échéance'];

    public function __construct(private readonly CustomerAgingReport $aging) {}

    public function key(): string
    {
        return 'receivables_aging';
    }

    public function label(): string
    {
        return 'Créances clients — balance âgée';
    }

    public function columns(User $user, Organization $organization): array
    {
        $columns = [
            new ExportColumn('customer', 'Client', ExportColumn::WRAP, 30, simple: true),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
            new ExportColumn('receivable', 'Créance sur factures', ExportColumn::MONEY, 17, summable: true),
            new ExportColumn('unbilled', 'Exposition non facturée', ExportColumn::MONEY, 17, summable: true),
            new ExportColumn('total', 'Total', ExportColumn::MONEY, 16, simple: true, summable: true),
            new ExportColumn('overdue', 'Dont en retard', ExportColumn::MONEY, 16, simple: true, summable: true),
        ];
        foreach (self::BAND_LABELS as $key => $label) {
            $columns[] = new ExportColumn('band_'.$key, $label, ExportColumn::MONEY, 14, summable: true);
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [
            $this->storeFilter($organization, $input),
            $this->inputFilter('as_of', 'Situation au', $this->asOf($organization, $input)->toDateString(), 'date'),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $store = $this->store($organization, $input);
        $report = $this->aging->build($organization, $store, $this->asOf($organization, $input));
        // Identified customers first, then the debt of orders without a customer; the totals cover both.
        $rows = [...$report['rows'], ...$report['anonymous']];
        $this->within(count($rows), $limit);

        $records = array_map(function (array $row): array {
            $cells = [
                'customer' => $row['customer'], 'currency' => $row['currency_code'], 'receivable' => $row['receivable'],
                'unbilled' => $row['unbilled'], 'total' => $row['total'], 'overdue' => $row['overdue'],
            ];
            foreach ($row['bands'] as $band => $amount) {
                $cells['band_'.$band] = $amount;
            }

            return ['currency' => $row['currency_code'], 'cells' => $cells];
        }, $rows);

        $totals = [];
        foreach ($report['grand_totals'] as $currency => $sums) {
            foreach ($sums as $key => $amount) {
                $totals[$currency][isset(self::BAND_LABELS[$key]) ? 'band_'.$key : $key] = $amount;
            }
        }

        return new ExportDataset(
            records: $records,
            facts: [['Situation au', implode('/', array_reverse(explode('-', $report['as_of'])))], ['Magasin', $store?->name ?? 'Tous les magasins']],
            fileStem: 'balance-agee-'.$report['as_of'],
            totals: $totals,
        );
    }

    /** The same rule as the page: an explicit date, otherwise the organization's business today. */
    private function asOf(Organization $organization, array $input): Carbon
    {
        $date = $this->date($input, 'as_of');

        return $date === null ? FinancePeriod::businessToday($organization) : Carbon::createFromFormat('!Y-m-d', $date);
    }
}
