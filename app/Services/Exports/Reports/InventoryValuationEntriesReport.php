<?php

namespace App\Services\Exports\Reports;

use App\Enums\InventoryCostSource;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\InventoryValuationQuery;
use App\Services\Inventory\Valuation\ValuationMath;

/** PUR-06 T07: the valuation journal (cost history), newest first. Unknown amounts stay empty. */
class InventoryValuationEntriesReport extends ValuationReport
{
    private const TYPE_LABELS = [
        'initialisation' => 'Reprise du stock existant', 'movement' => 'Mouvement', 'opening_declaration' => 'Valorisation d’ouverture',
        'opening_reversal' => 'Contre-passation d’ouverture', 'price_adjustment' => 'Écart de prix',
        'price_adjustment_reversal' => 'Annulation d’écart de prix',
    ];

    public function key(): string
    {
        return 'inventory_valuation_entries';
    }

    public function label(): string
    {
        return 'Journal de valorisation';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('type', 'Type', ExportColumn::WRAP, 18, simple: true, groupable: true),
            new ExportColumn('product', 'Article', ExportColumn::WRAP, 30, simple: true, groupable: true),
            new ExportColumn('sku', 'SKU', width: 14),
            new ExportColumn('warehouse', 'Entrepôt', ExportColumn::WRAP, 16, groupable: true),
            new ExportColumn('source', 'Source du coût', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('quantity', 'Qté', ExportColumn::QUANTITY, 10, simple: true),
            new ExportColumn('valued_delta', 'Δ valorisée', ExportColumn::QUANTITY, 11, summable: true),
            new ExportColumn('unvalued_delta', 'Δ non valorisée', ExportColumn::QUANTITY, 11, summable: true),
            new ExportColumn('unit_cost', 'Coût unitaire', ExportColumn::MONEY, 12, simple: true),
            new ExportColumn('value_delta', 'Δ valeur', ExportColumn::MONEY, 13, simple: true, summable: true),
            new ExportColumn('expense', 'Charge', ExportColumn::MONEY, 12, summable: true),
            new ExportColumn('currency', 'Devise', width: 8),
            new ExportColumn('original_cost', 'Coût d’origine', ExportColumn::QUANTITY, 12),
            new ExportColumn('rate', 'Taux', width: 11),
            new ExportColumn('average_after', 'CMUP après', ExportColumn::MONEY, 12),
            new ExportColumn('value_after', 'Valeur après', ExportColumn::MONEY, 13),
            new ExportColumn('document', 'Document', ExportColumn::WRAP, 22, simple: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->selectFilter('product', 'Article', $filters['product'], $organization->products()->orderBy('name')->pluck('name', 'id')->all()),
            $this->selectFilter('entry_type', 'Type', $filters['entry_type'], self::TYPE_LABELS),
            $this->inputFilter('from', 'Du (AAAA-MM-JJ)', $filters['from']),
            $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $filters['to']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $query = $this->valuation->entries($organization, $filters);
        $this->within((clone $query)->count(), $limit);
        $number = fn (mixed $value) => $value === null ? null : ValuationMath::round4((string) $value);

        $records = $query->get()->map(function (object $row) use ($number) {
            $valued = ValuationMath::round4((string) $row->valued_quantity_delta);
            $unvalued = ValuationMath::round4((string) $row->unvalued_quantity_delta);
            $value = ValuationMath::round4((string) $row->value_delta);
            // A movement of unvalued stock only has no amount: empty, never 0.
            $unknown = ValuationMath::isZero($valued) && ! ValuationMath::isZero($unvalued) && ValuationMath::isZero($value);
            $unknownAfter = ValuationMath::isZero((string) $row->valued_quantity_after) && ValuationMath::isPositive((string) $row->unvalued_quantity_after)
                && ValuationMath::isZero((string) $row->value_after);

            return ['currency' => null, 'cells' => [
                'date' => substr((string) $row->effective_date, 0, 10),
                'type' => self::TYPE_LABELS[$row->entry_type] ?? $row->entry_type,
                'product' => trim($row->product.($row->variant ? ' — '.$row->variant : '')),
                'sku' => $row->sku,
                'warehouse' => $row->warehouse,
                'source' => InventoryCostSource::tryFrom((string) $row->cost_source)?->label(),
                'quantity' => ValuationMath::round4((string) $row->quantity),
                'valued_delta' => $valued,
                'unvalued_delta' => $unvalued,
                'unit_cost' => $number($row->unit_cost),
                'value_delta' => $unknown ? null : $value,
                'expense' => ValuationMath::round4((string) $row->expense_amount),
                'currency' => $row->currency_code,
                'original_cost' => $number($row->original_unit_cost),
                'rate' => $row->exchange_rate === null ? null : (string) $row->exchange_rate,
                'average_after' => $number($row->average_after),
                'value_after' => $unknownAfter ? null : $number($row->value_after),
                'document' => $this->document($row),
            ]];
        })->all();

        $facts = [['Devise de valorisation', InventoryCostEngine::baseCurrency()]];
        if ($filters['entry_type'] !== null) {
            $facts[] = ['Type', self::TYPE_LABELS[$filters['entry_type']] ?? $filters['entry_type']];
        }
        if ($filters['from'] !== null || $filters['to'] !== null) {
            $facts[] = ['Période', ($filters['from'] ?? '…').' → '.($filters['to'] ?? '…')];
        }

        return new ExportDataset($records, $facts, 'journal-valorisation-'.now()->format('Y-m-d'));
    }

    /** The source document, with the same precedence as the journal screen. */
    private function document(object $row): ?string
    {
        return match (true) {
            $row->supplier_invoice_id !== null => trim('Facture fournisseur '.($row->supplier_invoice_internal_number ?? $row->supplier_invoice_number)),
            $row->purchase_order_id !== null => trim('Commande fournisseur '.$row->purchase_order_number),
            $row->opening_valuation_id !== null => trim('Valorisation d’ouverture '.$row->valuation_number),
            $row->inventory_movement_id !== null => trim('Mouvement de stock '.$row->movement_reference),
            default => null,
        };
    }

    /** @return array{product: ?int, variant: ?int, entry_type: ?string, from: ?string, to: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        return [
            'product' => $this->ownedId($input, 'product', 'products', $organization, 'Article inconnu.'),
            'variant' => $this->ownedId($input, 'variant', 'product_variants', $organization, 'Variante inconnue.'),
            'entry_type' => $this->choice($input, 'entry_type', InventoryValuationQuery::entryTypes()),
        ] + $this->range($input);
    }
}
