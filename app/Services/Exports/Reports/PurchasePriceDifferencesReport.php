<?php

namespace App\Services\Exports\Reports;

use App\Enums\InventoryValuationEntryType;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\ValuationMath;

/** PUR-06 (D-C2): differences between receipt and invoice prices, split between stock and expense, reversals included. */
class PurchasePriceDifferencesReport extends ValuationReport
{
    public function key(): string
    {
        return 'purchase_price_differences';
    }

    public function label(): string
    {
        return 'Écarts de prix d’achat';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('product', 'Article', ExportColumn::WRAP, 32, simple: true, groupable: true),
            new ExportColumn('order', 'Commande', width: 16, simple: true, groupable: true),
            new ExportColumn('invoice', 'Facture', width: 16, simple: true, groupable: true),
            new ExportColumn('quantity', 'Qté rapprochée', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('received_cost', 'Coût réception', ExportColumn::MONEY, 13),
            new ExportColumn('invoice_cost', 'Coût facture', ExportColumn::MONEY, 13),
            new ExportColumn('stock_part', 'Part stock', ExportColumn::MONEY, 13, simple: true, summable: true),
            new ExportColumn('expense_part', 'Part charge', ExportColumn::MONEY, 13, simple: true, summable: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->selectFilter('product', 'Article', $filters['product'], $organization->products()->orderBy('name')->pluck('name', 'id')->all()),
            $this->inputFilter('from', 'Du (AAAA-MM-JJ)', $filters['from']),
            $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $filters['to']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $query = $this->valuation->entries($organization, $filters)->whereIn('e.entry_type', [
            InventoryValuationEntryType::PriceAdjustment->value, InventoryValuationEntryType::PriceAdjustmentReversal->value,
        ]);
        $this->within((clone $query)->count(), $limit);
        $number = fn (mixed $value) => $value === null ? null : ValuationMath::round4((string) $value);

        $records = $query->get()->map(fn (object $row) => ['currency' => null, 'cells' => [
            'date' => substr((string) $row->effective_date, 0, 10),
            'product' => trim($row->product.($row->variant ? ' — '.$row->variant : '')),
            'order' => $row->purchase_order_number,
            'invoice' => $row->supplier_invoice_internal_number ?? $row->supplier_invoice_number,
            'quantity' => $number($row->matched_quantity),
            'received_cost' => $number($row->received_unit_cost),
            'invoice_cost' => $number($row->unit_cost),
            'stock_part' => $number($row->value_delta),
            'expense_part' => $number($row->expense_amount),
        ]])->all();

        $facts = [['Devise de valorisation', InventoryCostEngine::baseCurrency()]];
        if ($filters['from'] !== null || $filters['to'] !== null) {
            $facts[] = ['Période', ($filters['from'] ?? '…').' → '.($filters['to'] ?? '…')];
        }

        return new ExportDataset($records, $facts, 'ecarts-prix-achat-'.now()->format('Y-m-d'));
    }

    /** @return array{product: ?int, from: ?string, to: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        return ['product' => $this->ownedId($input, 'product', 'products', $organization, 'Article inconnu.')] + $this->range($input);
    }
}
