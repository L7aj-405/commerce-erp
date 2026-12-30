<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\InventoryHistoryViews;
use App\Services\Inventory\Valuation\InventoryCostEngine;

/** INV-02 (D-C8): year N against N−1, with every reconciliation column of year N. */
class InventoryAnnualComparisonReport extends InventoryPeriodReconciliationReport
{
    public function key(): string
    {
        return 'inventory_annual_comparison';
    }

    public function label(): string
    {
        return 'Comparaison annuelle du stock (N / N−1)';
    }

    public function columns(User $user, Organization $organization): array
    {
        $values = $this->views->canSeeValues($user, $organization);
        $columns = [
            ...$this->identityColumns(),
            new ExportColumn('previous_closing_quantity', 'Clôture N−1', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('current_closing_quantity', 'Clôture N', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('quantity_change', 'Variation', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('previous_class', 'Classement N−1', width: 12),
            new ExportColumn('continuity', 'Continuité', width: 10),
        ];
        if ($values) {
            array_push($columns,
                new ExportColumn('previous_closing_value', 'Valeur N−1', ExportColumn::MONEY, 14, simple: true, summable: true),
                new ExportColumn('current_closing_value', 'Valeur N', ExportColumn::MONEY, 14, simple: true, summable: true),
                new ExportColumn('value_change', 'Variation de valeur', ExportColumn::MONEY, 14),
            );
        }
        $current = array_filter($this->reconciliationColumns($values), fn (ExportColumn $column) => ! in_array($column->key, ['closing_quantity', 'closing_value'], true));

        return [...$columns, ...array_values($current)];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [
            $this->inputFilter('year', 'Année', (string) $this->year($input)),
            $this->selectFilter('class', 'Classement', $this->choice($input, 'class', InventoryHistoryViews::CLASSES), self::CLASS_LABELS),
            ...$this->scopeFilters($organization, $this->scope($organization, $input)),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $year = $this->year($input);
        $scope = $this->scope($organization, $input);
        $values = $this->views->canSeeValues($user, $organization);
        $result = $this->views->comparison($organization, $year, $scope['group'], $scope, $values, $this->choice($input, 'class', InventoryHistoryViews::CLASSES));
        $this->within(count($result['rows']), $limit);
        $records = array_map(function (array $row) {
            $cells = $row['current'] === null ? ['class' => self::CLASS_LABELS[$row['current_class']]] : $this->cells($row['current']);
            unset($row['current'], $row['flags'], $row['current_class']);
            $row['previous_class'] = $row['previous_class'] === null ? null : self::CLASS_LABELS[$row['previous_class']];
            $row['continuity'] = $row['continuity'] ? 'Oui' : 'RUPTURE';
            $row['warehouse'] ??= $cells['warehouse'] ?? null;

            return ['currency' => null, 'cells' => $row + $cells];
        }, $result['rows']);

        return new ExportDataset($records, [
            ['Devise', InventoryCostEngine::baseCurrency()],
            ['Années', ($year - 1).' / '.$year],
            ['Continuité clôture N−1 = ouverture N', $result['checks']['continuity'] ? 'Vérifiée' : $result['checks']['continuity_breaks'].' rupture(s)'],
        ], "comparaison-stock-{$year}",
            totals: $values ? $this->unknownTotals($records, ['previous_closing_value', 'current_closing_value', 'opening_value']) : [],
            notes: [self::UNKNOWN_NOTE]);
    }

    private function year(array $input): int
    {
        $year = $this->text($input, 'year') ?? (string) (now()->year - 1);
        if (! ctype_digit($year) || (int) $year < 2000 || (int) $year > now()->year) {
            $this->invalid('year', 'Année invalide.');
        }

        return (int) $year;
    }
}
