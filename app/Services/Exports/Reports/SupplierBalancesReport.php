<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\FinanceMonthlySituationService;

/** Balance per supplier / beneficiary for the month (FinanceMonthlySituationService::supplierSummary). */
class SupplierBalancesReport extends MonthEndReport
{
    public function __construct(private readonly FinanceMonthlySituationService $situation) {}

    public function key(): string
    {
        return 'supplier_balances';
    }

    public function label(): string
    {
        return 'Soldes fournisseurs';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('beneficiary', 'Fournisseur / bénéficiaire', ExportColumn::WRAP, 30, simple: true),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
            new ExportColumn('planned', 'Total programmé', ExportColumn::MONEY, 17, summable: true),
            new ExportColumn('paid', 'Payé', ExportColumn::MONEY, 16, simple: true, summable: true),
            new ExportColumn('committed', 'Engagé chèques / traites', ExportColumn::MONEY, 17, summable: true),
            new ExportColumn('credited', 'Avoirs imputés', ExportColumn::MONEY, 16, summable: true),
            new ExportColumn('remaining', 'Reste', ExportColumn::MONEY, 16, simple: true, summable: true),
            new ExportColumn('overdue', 'En retard', ExportColumn::MONEY, 16, summable: true),
            new ExportColumn('next_due_date', 'Prochaine échéance', ExportColumn::DATE, 14, simple: true),
            new ExportColumn('count', 'Nombre d’échéances', ExportColumn::INTEGER, 12),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [$this->monthFilter($organization, $input), $this->storeFilter($organization, $input)];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $period = $this->period($organization, $input);
        $store = $this->store($organization, $input);
        $rows = $this->situation->supplierSummary($organization, $period, $store);
        $this->within(count($rows), $limit);

        return new ExportDataset(
            records: array_map(fn (array $row) => ['currency' => $row['currency_code'], 'cells' => [
                'beneficiary' => $row['beneficiary'], 'currency' => $row['currency_code'], 'planned' => $row['planned'],
                'paid' => $row['paid'], 'committed' => $row['committed'], 'credited' => $row['credited'], 'remaining' => $row['remaining'],
                'overdue' => $row['overdue'], 'next_due_date' => $row['next_due_date'], 'count' => $row['obligation_count'],
            ]], $rows),
            facts: [['Période', $period->label()], ['Magasin', $store?->name ?? 'Tous les magasins']],
            fileStem: 'soldes-fournisseurs-'.$period->month,
            notes: ['Échéances du mois et échéances antérieures non soldées ; les échéances annulées ne sont pas comptées.'],
        );
    }
}
