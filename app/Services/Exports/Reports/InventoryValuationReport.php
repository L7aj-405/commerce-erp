<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\ValuationMath;

/** PUR-06 T07: stock valuation per article. An unvalued quantity has no value (left empty, never zero). */
class InventoryValuationReport extends ValuationReport
{
    public function key(): string
    {
        return 'inventory_valuation';
    }

    public function label(): string
    {
        return 'Valorisation du stock';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('sku', 'SKU', width: 16, simple: true),
            new ExportColumn('product', 'Article', ExportColumn::WRAP, 32, simple: true, groupable: true),
            new ExportColumn('variant', 'Variante', ExportColumn::WRAP, 18, simple: true),
            new ExportColumn('valued_quantity', 'Qté valorisée', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('unvalued_quantity', 'Qté non valorisée', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('average', 'CMUP', ExportColumn::MONEY, 13, simple: true),
            new ExportColumn('value', 'Valeur', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('warehouse_on_hand', 'Stock entrepôt', ExportColumn::QUANTITY, 12, full: false),
            new ExportColumn('warehouse_estimate', 'Valeur estimée (entrepôt)', ExportColumn::MONEY, 14, full: false),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->inputFilter('as_of', 'À la date (AAAA-MM-JJ)', $filters['as_of']),
            $this->selectFilter('warehouse', 'Entrepôt', $filters['warehouse'], $organization->warehouses()->orderBy('name')->pluck('name', 'id')->all()),
            $this->inputFilter('search', 'Recherche', $filters['search']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $query = $this->valuation->rows($organization, $filters);
        $this->within((clone $query)->count(), $limit);

        $records = $query->get()->map(function (object $row) {
            $valued = ValuationMath::round4((string) $row->valued_quantity);
            $unvalued = ValuationMath::round4((string) $row->unvalued_quantity);
            $value = ValuationMath::round4((string) $row->total_value);
            $average = ValuationMath::isPositive($valued) ? ValuationMath::div($value, $valued) : null;
            $onHand = isset($row->warehouse_on_hand) ? ValuationMath::round4((string) $row->warehouse_on_hand) : null;

            return ['currency' => null, 'cells' => [
                'sku' => $row->sku,
                'product' => $row->product,
                'variant' => $row->variant,
                'valued_quantity' => $valued,
                'unvalued_quantity' => $unvalued,
                'average' => $average,
                'value' => ValuationMath::isZero($valued) && ValuationMath::isZero($value) && ValuationMath::isPositive($unvalued) ? null : $value,
                'warehouse_on_hand' => $onHand,
                'warehouse_estimate' => $onHand !== null && $average !== null ? ValuationMath::mul($onHand, $average) : null,
            ]];
        })->all();

        $facts = [['Devise', InventoryCostEngine::baseCurrency()], ['À la date', $filters['as_of'] ?? 'Situation actuelle']];
        if ($filters['warehouse'] !== null) {
            $facts[] = ['Entrepôt', (string) $organization->warehouses()->whereKey($filters['warehouse'])->value('name')];
        }
        if ($filters['search'] !== null) {
            $facts[] = ['Recherche', $filters['search']];
        }

        return new ExportDataset($records, $facts, 'valorisation-stock-'.($filters['as_of'] ?? now()->format('Y-m-d')),
            notes: ['Les quantités non valorisées (coût inconnu) ne sont pas comprises dans la valeur.']);
    }

    /** @return array{as_of: ?string, warehouse: ?int, search: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        $asOf = $this->date($input, 'as_of');
        if ($asOf !== null && $asOf > now()->toDateString()) {
            $this->invalid('as_of', 'La date ne peut pas être future.');
        }

        return [
            'as_of' => $asOf,
            'warehouse' => $this->ownedId($input, 'warehouse', 'warehouses', $organization, 'Entrepôt inconnu.'),
            'search' => $this->text($input, 'search', 255),
        ];
    }
}
