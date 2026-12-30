<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\SupplierAgingReport;
use App\Support\BusinessTime;

/** PUR-08 P8-6: the supplier aged balance as of a date (SupplierAgingReport), per supplier and currency. */
class SupplierAgingExportReport extends SupplierMoneyReport
{
    private const AMOUNTS = [
        'current' => 'Non échu', 'd1_30' => '1–30 j', 'd31_60' => '31–60 j', 'd61_90' => '61–90 j', 'd90_plus' => '> 90 j',
        'open' => 'Total ouvert', 'advances' => 'Avances non imputées', 'credits' => 'Avoirs non imputés', 'net' => 'Net',
    ];

    public function __construct(private readonly SupplierAgingReport $aging) {}

    public function key(): string
    {
        return 'supplier_aging';
    }

    public function label(): string
    {
        return 'Balance âgée fournisseurs';
    }

    public function columns(User $user, Organization $organization): array
    {
        $columns = [
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 26, simple: true, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, simple: true, groupable: true),
        ];
        foreach (self::AMOUNTS as $key => $label) {
            $columns[] = new ExportColumn($key, $label, ExportColumn::MONEY, 13, simple: in_array($key, ['open', 'net'], true), summable: true);
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [
            $this->inputFilter('as_of', 'À la date (AAAA-MM-JJ)', $this->asOf($organization, $input)),
            $this->supplierFilter($organization, $input),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $asOf = $this->asOf($organization, $input);
        $report = $this->aging->build($organization, $asOf, $this->supplierId($organization, $input), $this->storeIds($user, $organization, $input));
        $this->within(count($report['rows']), $limit);

        $records = array_map(function (array $row) {
            $amounts = [...$row['buckets'], 'open' => $row['open'], 'advances' => $row['advances'], 'credits' => $row['credits'], 'net' => $row['net']];

            return ['currency' => $row['currency_code'], 'cells' => ['supplier' => $row['supplier_name'], 'currency' => $row['currency_code'], ...$amounts]];
        }, $report['rows']);

        return new ExportDataset($records, [['À la date', $asOf]], 'balance-agee-fournisseurs-'.$asOf, $report['totals'],
            ['Net = total ouvert − avances non imputées − avoirs non imputés. Les devises ne sont jamais additionnées.']);
    }

    /** @param  array<string, mixed>  $input */
    private function asOf(Organization $organization, array $input): string
    {
        $today = BusinessTime::today($organization);
        $value = $this->date($input, 'as_of') ?? $today;
        if ($value > $today) {
            $this->invalid('as_of', 'La date ne peut pas être dans le futur.');
        }

        return $value;
    }
}
