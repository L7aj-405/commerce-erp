<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\ValuationMath;

/** PUR-08 P8-7: the purchase journal — supplier invoices (+), credit notes (−) and their voids, signed, per currency. */
class PurchaseJournalReport extends PurchaseDocumentsReport
{
    public function key(): string
    {
        return 'purchase_journal';
    }

    public function label(): string
    {
        return 'Journal des achats';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('type', 'Type', width: 18, simple: true, groupable: true),
            new ExportColumn('number', 'N° interne', width: 14, simple: true),
            new ExportColumn('supplier_number', 'N° fournisseur', width: 16),
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('ice', 'ICE', width: 16),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
            new ExportColumn('rate', 'Taux de change', width: 12, full: false),
            new ExportColumn('ht', 'HT', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('tva', 'TVA', ExportColumn::MONEY, 13, simple: true, summable: true),
            new ExportColumn('ttc', 'TTC', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('base_ttc', 'TTC en '.InventoryCostEngine::baseCurrency(), ExportColumn::MONEY, 15, summable: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [
            ...$this->rangeFilters($organization, $input),
            $this->visibleStoreFilter($user, $organization, $input),
            $this->supplierFilter($organization, $input),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        [$from, $to] = $this->range($organization, $input);
        $entries = $this->documents($organization, $from, $to, $this->storeIds($user, $organization, $input), $this->supplierId($organization, $input), $limit);
        $base = InventoryCostEngine::baseCurrency();

        $records = array_map(function (array $entry) use ($base) {
            $row = $entry['row'];
            $currency = strtoupper((string) $row->currency_code);
            $ttc = $this->signed($entry['sign'], $row->total_ttc);
            $rate = $row->exchange_rate === null ? null : (string) $row->exchange_rate;

            return ['currency' => $currency, 'cells' => [
                'date' => $entry['date'],
                'type' => self::TYPES[$entry['kind']],
                'number' => $row->internal_number,
                'supplier_number' => $row->supplier_number,
                'supplier' => ($row->supplier_name_snapshot ?? null) ?: $row->supplier_name,
                'ice' => $entry['source'] === 'invoice' ? $row->supplier_ice_snapshot : $row->supplier_ice,
                'currency' => $currency,
                'rate' => $rate,
                'ht' => $this->signed($entry['sign'], $row->subtotal_ht),
                'tva' => $this->signed($entry['sign'], $row->total_tva),
                'ttc' => $ttc,
                'base_ttc' => $currency === $base ? $ttc : ($rate === null ? null : ValuationMath::mul($ttc, $rate)),
            ]];
        }, $entries);

        return new ExportDataset($records, [['Période', $from.' → '.$to]], 'journal-achats-'.$from.'-'.$to, notes: [
            'Une annulation apparaît à sa date, en sens inverse ; le document d’origine reste dans sa période.',
            'Un document en devise sans taux de change n’a pas de montant en '.$base.' et n’est pas additionné dans cette colonne.',
        ]);
    }
}
