<?php

namespace App\Services\Exports\Reports;

use App\Models\InventoryPeriodClosure;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;

/** INV-02: the immutable period-end rows of one closing (organisation or warehouse level, never summed together). */
class InventoryPeriodSnapshotReport extends InventoryHistoryReport
{
    public function key(): string
    {
        return 'inventory_period_snapshot';
    }

    public function label(): string
    {
        return 'Clôture d’inventaire (état figé)';
    }

    public function columns(User $user, Organization $organization): array
    {
        $columns = [
            ...$this->identityColumns(),
            new ExportColumn('quantity', 'Quantité', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('quarantine_quantity', 'Quarantaine détenue', ExportColumn::QUANTITY, 12),
        ];
        if ($this->views->canSeeValues($user, $organization)) {
            array_push($columns,
                new ExportColumn('valued_quantity', 'Qté valorisée', ExportColumn::QUANTITY, 12),
                new ExportColumn('unvalued_quantity', 'Qté non valorisée', ExportColumn::QUANTITY, 12),
                new ExportColumn('untracked_quantity', 'Qté non suivie', ExportColumn::QUANTITY, 12),
                new ExportColumn('average', 'CMUP', ExportColumn::MONEY, 13),
                new ExportColumn('value', 'Valeur', ExportColumn::MONEY, 14, simple: true, summable: true),
                new ExportColumn('valuation_status', 'Valorisation', ExportColumn::WRAP, 18, simple: true),
            );
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $options = InventoryPeriodClosure::query()->where('organization_id', $organization->getKey())->orderByDesc('id')->get()
            ->mapWithKeys(fn (InventoryPeriodClosure $closure) => [(int) $closure->getKey() => $closure->period_end->toDateString().($closure->status === 'reopened' ? ' (réouverte)' : '')])->all();

        return [
            $this->selectFilter('closure', 'Clôture', $this->selected($organization, $input)?->getKey(), $options),
            $this->selectFilter('level', 'Niveau', $this->level($input), ['organisation' => 'Organisation (valorisation)', 'warehouse' => 'Par entrepôt']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $closure = $this->selected($organization, $input);
        $level = $this->level($input);
        $values = $this->views->canSeeValues($user, $organization);
        $records = [];
        $facts = [['Devise', InventoryCostEngine::baseCurrency()]];
        if ($closure !== null) {
            $query = $this->views->snapshotQuery($closure, $level);
            $this->within((clone $query)->count(), $limit);
            $records = $query->get()->map(function (object $row) use ($values) {
                $cells = $this->views->snapshotRow($row, $values);
                if (isset($cells['valuation_status'])) {
                    $cells['valuation_status'] = self::STATUS_LABELS[$cells['valuation_status']];
                }

                return ['currency' => null, 'cells' => $cells];
            })->all();
            $facts[] = ['Clôture au', $closure->period_end->toDateString()];
            $facts[] = ['Statut', $closure->status === 'closed' ? 'Clôturée' : 'Réouverte (conservée pour l’historique)'];
        }

        return new ExportDataset($records, $facts, 'cloture-inventaire-'.($closure?->period_end->toDateString() ?? 'aucune'),
            totals: $values ? $this->unknownTotals($records, ['value']) : [], notes: [self::UNKNOWN_NOTE]);
    }

    /** The requested closing, or the latest one in force. */
    private function selected(Organization $organization, array $input): ?InventoryPeriodClosure
    {
        $id = $this->owned($input, 'closure', 'inventory_period_closures', $organization, 'Clôture inconnue.');
        $query = InventoryPeriodClosure::query()->where('organization_id', $organization->getKey());

        return $id !== null ? $query->whereKey($id)->first() : $query->where('status', 'closed')->orderByDesc('period_end')->orderByDesc('id')->first();
    }

    private function level(array $input): string
    {
        return $this->choice($input, 'level', ['organisation', 'warehouse']) ?? 'organisation';
    }
}
