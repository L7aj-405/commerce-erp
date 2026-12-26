<?php

namespace App\Services\Inventory\Counts;

use App\Models\InventoryCountSession;
use App\Services\DocumentSellerProfile;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportConfig;
use App\Services\Exports\ExportDocument;
use App\Services\Exports\ExportXlsxRenderer;
use App\Support\BusinessTime;

/** INV-01: XLSX counting sheet and variance report through the Export Studio writer (formula-safe, exact decimals). */
class InventoryCountSpreadsheet
{
    public function __construct(
        private readonly InventoryCountReport $report,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly ExportXlsxRenderer $xlsx,
    ) {}

    /** @return array{path: string, filename: string} */
    public function sheet(InventoryCountSession $session): array
    {
        // The sheet is handed to counters: a blind session never prints a theoretical quantity.
        $blind = (bool) $session->blind;
        $columns = [
            ['sku', 'SKU', ExportColumn::TEXT, 18], ['reference', 'Référence', ExportColumn::TEXT, 18], ['barcode', 'Code-barres', ExportColumn::TEXT, 18],
            ['product', 'Article', ExportColumn::WRAP, 36], ['variant', 'Variante', ExportColumn::TEXT, 18],
        ];
        if (! $blind) {
            $columns[] = ['theoretical', 'Théorique', ExportColumn::QUANTITY, 12];
            $columns[] = ['quarantine', 'Quarantaine (info)', ExportColumn::QUANTITY, 16];
        }
        $columns[] = ['counted', 'Quantité comptée', ExportColumn::QUANTITY, 18];
        $columns[] = ['note', 'Note', ExportColumn::TEXT, 30];

        return $this->write($session, 'Feuille de comptage', 'Feuille-comptage', $columns, $this->report->sheet($session, $blind), []);
    }

    /** @return array{path: string, filename: string} */
    public function variance(InventoryCountSession $session, bool $costs): array
    {
        $data = $this->report->variance($session, $costs);
        $columns = [
            ['sku', 'SKU', ExportColumn::TEXT, 18], ['product', 'Article', ExportColumn::WRAP, 36], ['variant', 'Variante', ExportColumn::TEXT, 18],
            ['expected', 'Attendu', ExportColumn::QUANTITY, 12], ['counted', 'Compté', ExportColumn::QUANTITY, 12], ['variance', 'Écart', ExportColumn::QUANTITY, 12],
        ];
        if ($costs) {
            $columns[] = ['unit_cost', 'Coût unitaire', ExportColumn::TEXT, 14];
            $columns[] = ['value', 'Valeur de l’écart', ExportColumn::TEXT, 18];
        }
        array_push($columns,
            ['quarantine', 'Quarantaine (info)', ExportColumn::QUANTITY, 16],
            ['counters', 'Compté par', ExportColumn::TEXT, 24],
            ['approvers', 'Approuvé par', ExportColumn::TEXT, 24],
            ['movement_id', 'Mouvement', ExportColumn::TEXT, 12],
        );
        $rows = array_map(function (array $row) use ($costs) {
            if ($costs) {
                $row['unit_cost'] ??= 'Inconnu';
                $row['value'] ??= 'Inconnu';
            }

            return $row;
        }, $data['rows']);
        $totals = $data['totals'];
        $notes = ['Lignes avec écart : '.$totals['variance_lines'].' · Écart net : '.$totals['net_quantity']];
        if ($costs) {
            $notes[] = 'Valeur connue des écarts : '.$totals['known_value'].' · Lignes à valeur inconnue : '.$totals['unknown_value_lines'];
        }

        return $this->write($session, 'Rapport des écarts', 'Ecarts-inventaire', $columns, $rows, $notes);
    }

    /**
     * @param  list<array{string, string, string, int}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $notes
     * @return array{path: string, filename: string}
     */
    private function write(InventoryCountSession $session, string $title, string $stem, array $columns, array $rows, array $notes): array
    {
        $organization = $session->organization;
        $identity = $this->sellerProfile->reportIdentity($organization);
        $available = array_map(fn (array $c) => new ExportColumn($c[0], $c[1], $c[2], $c[3]), $columns);
        $config = ExportConfig::fromInput(['format' => 'xlsx', 'mode' => 'professional'], $available, false);
        $fileStem = $stem.'-'.$session->session_number;
        $document = new ExportDocument(
            title: $title.' '.$session->session_number,
            identity: ['name' => $identity['legal_name'], 'lines' => []],
            logo: null,
            accent: $identity['accent_color'],
            facts: [['Entrepôt', (string) $session->warehouse?->name], ['Date d’inventaire', $session->count_date->format('d/m/Y')], ['Statut', $session->status->label()]],
            columns: array_map(fn (array $c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2], 'width' => $c[3]], $columns),
            rows: array_map(fn (array $row) => ['kind' => 'row', 'cells' => $row, 'currency' => null], $rows),
            records: count($rows),
            mixedCurrency: false,
            notes: $notes,
            fileStem: $fileStem,
            generatedAt: BusinessTime::now($organization)->format('d/m/Y H:i'),
        );

        return ['path' => $this->xlsx->render($document, $config), 'filename' => $fileStem.'.xlsx'];
    }
}
