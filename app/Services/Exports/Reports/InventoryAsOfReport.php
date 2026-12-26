<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;

/** INV-02: stock as of a date. */
class InventoryAsOfReport extends InventoryHistoryReport
{
    public function key(): string
    {
        return 'inventory_as_of';
    }

    public function label(): string
    {
        return 'Stock à date';
    }

    public function columns(User $user, Organization $organization): array
    {
        $columns = [...$this->identityColumns(), new ExportColumn('quantity', 'Quantité', ExportColumn::QUANTITY, 12, simple: true, summable: true)];
        if ($this->views->canSeeValues($user, $organization)) {
            array_push($columns,
                new ExportColumn('valued_quantity', 'Qté valorisée', ExportColumn::QUANTITY, 12),
                new ExportColumn('unvalued_quantity', 'Qté non valorisée', ExportColumn::QUANTITY, 12),
                new ExportColumn('untracked_quantity', 'Qté non suivie', ExportColumn::QUANTITY, 12),
                new ExportColumn('average', 'CMUP', ExportColumn::MONEY, 13),
                new ExportColumn('value', 'Valeur', ExportColumn::MONEY, 14, simple: true, summable: true),
                new ExportColumn('coverage', 'Couverture (0–1)', ExportColumn::QUANTITY, 10, full: false),
                new ExportColumn('valuation_status', 'Valorisation', ExportColumn::WRAP, 18, simple: true),
            );
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [$this->inputFilter('date', 'À la date (AAAA-MM-JJ)', $this->asOfDate($input)), ...$this->scopeFilters($organization, $this->scope($organization, $input))];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $date = $this->asOfDate($input);
        $scope = $this->scope($organization, $input);
        $values = $this->views->canSeeValues($user, $organization);
        $rows = $this->views->asOf($organization, $date, $scope['group'], $scope, $values);
        $this->within(count($rows), $limit);
        $records = array_map(function (array $row) {
            if (isset($row['valuation_status'])) {
                $row['valuation_status'] = self::STATUS_LABELS[$row['valuation_status']];
            }

            return ['currency' => null, 'cells' => $row];
        }, $rows);

        return new ExportDataset($records, [['Devise', InventoryCostEngine::baseCurrency()], ['À la date', $date]], 'stock-a-date-'.$date,
            totals: $values ? $this->unknownTotals($records, ['value']) : [], notes: [self::UNKNOWN_NOTE]);
    }

    private function asOfDate(array $input): string
    {
        $date = $this->date($input, 'date') ?? now()->toDateString();
        if ($date > now()->toDateString()) {
            $this->invalid('date', 'La date ne peut pas être future.');
        }

        return $date;
    }
}
