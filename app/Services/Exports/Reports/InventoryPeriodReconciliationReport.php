<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;

/** INV-02 (D-C8): opening-to-closing reconciliation of a period, every column selectable. */
class InventoryPeriodReconciliationReport extends InventoryHistoryReport
{
    public function key(): string
    {
        return 'inventory_period_reconciliation';
    }

    public function label(): string
    {
        return 'Rapprochement de période du stock';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [...$this->identityColumns(), ...$this->reconciliationColumns($this->views->canSeeValues($user, $organization))];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        [$from, $to] = $this->periodRange($input);

        return [
            $this->inputFilter('from', 'Du (AAAA-MM-JJ)', $from),
            $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $to),
            ...$this->scopeFilters($organization, $this->scope($organization, $input)),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        [$from, $to] = $this->periodRange($input);
        $scope = $this->scope($organization, $input);
        $values = $this->views->canSeeValues($user, $organization);
        $result = $this->views->reconciliation($organization, $from, $to, $scope['group'], $scope, $values);
        $this->within(count($result['rows']), $limit);
        $records = array_map(fn (array $row) => ['currency' => null, 'cells' => $this->cells($row)], $result['rows']);
        $checks = $result['checks'];

        return new ExportDataset($records, [
            ['Devise', InventoryCostEngine::baseCurrency()],
            ['Période', "{$from} — {$to}"],
            ['Identité des quantités', $checks['quantity_identity'] ? 'Vérifiée' : 'ÉCART DÉTECTÉ'],
            ['Transferts internes', $checks['transfers_cancel_out'] ? 'S’annulent' : 'ÉCART DÉTECTÉ'],
        ], "rapprochement-stock-{$from}-{$to}", totals: $values ? $this->unknownTotals($records, ['opening_value', 'closing_value']) : [], notes: [self::UNKNOWN_NOTE]);
    }

    /** @return list<ExportColumn> */
    protected function reconciliationColumns(bool $values): array
    {
        $quantity = fn (string $key, string $label, bool $simple = false, bool $summable = true) => new ExportColumn($key, $label, ExportColumn::QUANTITY, 12, simple: $simple, summable: $summable);
        $columns = [$quantity('opening_quantity', 'Ouverture', true)];
        foreach (self::CATEGORY_LABELS as $key => $label) {
            $columns[] = $quantity($key, $label);
        }
        array_push($columns,
            $quantity('theoretical_closing', 'Clôture théorique'),
            $quantity('closing_quantity', 'Clôture', true),
            $quantity('identity_gap', 'Écart d’identité'),
            $quantity('counted_quantity', 'Clôture comptée', summable: false),
            new ExportColumn('count_sessions', 'Inventaires', ExportColumn::WRAP, 16, full: false),
            $quantity('quarantine_held', 'Quarantaine détenue'),
            $quantity('written_off', 'Pertes (rebut)'),
            new ExportColumn('movement_count', 'Mouvements', ExportColumn::INTEGER, 10, full: false, summable: true),
            new ExportColumn('class', 'Classement', width: 12, simple: true),
        );
        if ($values) {
            array_push($columns,
                new ExportColumn('opening_average', 'CMUP ouverture', ExportColumn::MONEY, 13),
                new ExportColumn('closing_average', 'CMUP clôture', ExportColumn::MONEY, 13),
                new ExportColumn('opening_value', 'Valeur ouverture', ExportColumn::MONEY, 14, summable: true),
                new ExportColumn('closing_value', 'Valeur clôture', ExportColumn::MONEY, 14, simple: true, summable: true),
                $quantity('opening_unvalued_quantity', 'Non valorisé ouverture', summable: false),
                $quantity('closing_unvalued_quantity', 'Non valorisé clôture', summable: false),
                $quantity('closing_untracked_quantity', 'Non suivi clôture', summable: false),
                new ExportColumn('closing_coverage', 'Couverture (0–1)', ExportColumn::QUANTITY, 10, full: false),
                new ExportColumn('valuation_status', 'Valorisation', ExportColumn::WRAP, 18, simple: true),
            );
        }

        return $columns;
    }

    /** @return array<string, mixed> */
    protected function cells(array $row): array
    {
        $row['class'] = self::CLASS_LABELS[$row['class']];
        $row['count_sessions'] = implode(', ', $row['count_sessions']);
        $row['warehouse'] ??= implode(', ', $row['warehouses']);
        if (isset($row['valuation_status'])) {
            $row['valuation_status'] = self::STATUS_LABELS[$row['valuation_status']];
        }
        unset($row['value_movements'], $row['flags'], $row['warehouses']);

        return $row;
    }

    /** @return array{0: string, 1: string} */
    private function periodRange(array $input): array
    {
        $from = $this->date($input, 'from') ?? now()->startOfYear()->toDateString();
        $to = $this->date($input, 'to') ?? now()->toDateString();
        $this->views->assertRange($from, $to);

        return [$from, $to];
    }
}
