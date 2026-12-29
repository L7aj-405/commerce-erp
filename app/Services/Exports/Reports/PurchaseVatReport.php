<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Exports\ExportStudio;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/** PUR-08 P8-7: purchase VAT by tax rate and currency, from the line totals of the purchase journal's documents. */
class PurchaseVatReport extends PurchaseDocumentsReport
{
    public function key(): string
    {
        return 'purchase_vat';
    }

    public function label(): string
    {
        return 'TVA sur achats';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('rate', 'Taux de TVA', width: 14, simple: true, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, simple: true, groupable: true),
            new ExportColumn('base_ht', 'Base HT', ExportColumn::MONEY, 16, simple: true, summable: true),
            new ExportColumn('tva', 'TVA', ExportColumn::MONEY, 16, simple: true, summable: true),
            new ExportColumn('documents', 'Documents', ExportColumn::INTEGER, 11, simple: true),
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
        $entries = $this->documents($organization, $from, $to, $this->storeIds($user, $organization, $input),
            $this->supplierId($organization, $input), ExportStudio::XLSX_MAX_RECORDS);

        $lines = [];
        foreach (['invoice' => ['supplier_invoice_lines', 'supplier_invoice_id'], 'credit_note' => ['supplier_credit_note_lines', 'supplier_credit_note_id']] as $source => [$table, $key]) {
            $ids = array_values(array_unique(array_column(array_filter($entries, fn (array $entry) => $entry['source'] === $source), 'id')));
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach (DB::table($table)->where('organization_id', $organization->getKey())->whereIn($key, $chunk)
                    ->get([$key.' as document_id', 'tax_rate_percent', 'line_ht', 'line_tva']) as $line) {
                    $lines[$source][(int) $line->document_id][] = $line;
                }
            }
        }

        $groups = [];
        foreach ($entries as $entry) {
            $currency = strtoupper((string) $entry['row']->currency_code);
            foreach ($lines[$entry['source']][$entry['id']] ?? [] as $line) {
                $rate = Decimal::normalize((string) $line->tax_rate_percent);
                $key = $currency.'|'.str_pad($rate, 12, '0', STR_PAD_LEFT);
                $groups[$key] ??= ['currency' => $currency, 'rate' => $rate, 'base_ht' => '0.0000', 'tva' => '0.0000', 'documents' => []];
                $groups[$key]['base_ht'] = Decimal::add($groups[$key]['base_ht'], $this->signed($entry['sign'], $line->line_ht));
                $groups[$key]['tva'] = Decimal::add($groups[$key]['tva'], $this->signed($entry['sign'], $line->line_tva));
                $groups[$key]['documents'][$entry['source'].$entry['id']] = true;
            }
        }
        ksort($groups);
        $this->within(count($groups), $limit);

        $records = array_values(array_map(fn (array $group) => ['currency' => $group['currency'], 'cells' => [
            'rate' => rtrim(rtrim($group['rate'], '0'), '.').' %',
            'currency' => $group['currency'],
            'base_ht' => $group['base_ht'],
            'tva' => $group['tva'],
            'documents' => count($group['documents']),
        ]], $groups));

        return new ExportDataset($records, [['Période', $from.' → '.$to]], 'tva-achats-'.$from.'-'.$to, notes: [
            'Montants des lignes (hors arrondi de facture), factures en positif, avoirs en négatif, annulations à leur date.',
        ]);
    }
}
