<?php

namespace App\Services\Finance\Export;

use App\Contracts\PdfGenerator;
use App\Models\Organization;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentValueFormatter;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Support\BusinessTime;
use Illuminate\Support\Collection;

/**
 * "Rapport de facturation": the filtered register as a printable accounting report, with the columns the user chose (kept
 * in register order), through the existing Dompdf pipeline. French only: that pipeline does not shape Arabic script.
 *
 * Layout rules are RegisterPdfLayout's. With the totals option off, no sum appears anywhere; with it on, only the chosen
 * monetary columns are totalled, per currency, once, after the last row.
 *
 * Arabic and Hebrew are refused: Dompdf neither shapes nor reorders them, and a financial document with a corrupted legal
 * name must not look like a correct one.
 */
class FinanceInvoiceRegisterPdfExport
{
    /** Synchronous ceiling (Dompdf lays out the whole table in memory): see the benchmark in the FC-03.1 document. */
    public const MAX_ROWS = 500;

    private const WRAPPING = ['customer', 'status'];

    public function __construct(
        private readonly PdfGenerator $pdf,
        private readonly FinanceInvoiceRegister $register,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentValueFormatter $format,
        private readonly RegisterPdfLayout $layout,
    ) {}

    /**
     * @param  list<string>  $columns  allow-listed column keys, in any order
     * @return array{bytes: string, filename: string, rows: int}
     */
    public function build(Organization $organization, InvoiceRegisterFilters $filters, array $columns, string $orientation, bool $showTotals): array
    {
        $asOf = now();
        $rows = $this->register->rows($organization, $filters, $asOf);
        abort_if($rows->isEmpty(), 422, 'Aucune facture ne correspond aux filtres sélectionnés.');
        abort_if($rows->count() > self::MAX_ROWS, 422, sprintf(
            'Le rapport PDF est limité à %d factures (%d sélectionnées). Réduisez la sélection ou exportez en Excel.',
            self::MAX_ROWS, $rows->count(),
        ));

        $bytes = $this->pdf->generate($this->html($organization, $filters, $rows, $columns, $orientation, $showTotals, $asOf->toDateString()), [
            'pageNumbers' => true, 'orientation' => $orientation,
            'pagination' => ['margin_x_mm' => 10, 'margin_y_mm' => 6],
        ]);

        return ['bytes' => $bytes, 'filename' => "Rapport_Facturation_{$filters->period->month}.pdf", 'rows' => $rows->count()];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $columns
     */
    public function html(Organization $organization, InvoiceRegisterFilters $filters, Collection $rows, array $columns, string $orientation, bool $showTotals, string $asOf): string
    {
        $all = InvoiceRegisterColumns::all();
        $selected = array_values(array_intersect(array_keys($all), $columns));
        $currencies = $rows->pluck('currency_code')->unique()->sort()->values()->all();
        $mixed = count($currencies) > 1;

        $cells = $rows->map(fn (array $row) => array_combine($selected, array_map(fn (string $key) => match (true) {
            $all[$key]['money'] => $this->format->money(InvoiceRegisterColumns::amount($row, $key)).($mixed ? ' '.$row['currency_code'] : ''),
            $key === 'invoice_date', $key === 'due_date' => InvoiceRegisterReportScope::date($row[$all[$key]['field']]) ?: '—',
            $key === 'customer' => InvoiceRegisterColumns::customer($row),
            $key === 'status' => InvoiceRegisterColumns::STATUS_LABELS[$row['settlement_status']],
            default => (string) $row[$all[$key]['field']],
        }, $selected)))->all();

        $totals = [];
        $money = array_values(array_filter($selected, fn (string $key) => $all[$key]['money']));
        if ($showTotals && $money !== []) {
            foreach (InvoiceRegisterColumns::totals($rows) as $currency => $sums) {
                $totals[$currency] = array_combine($money, array_map(fn (string $key) => $this->format->money($sums[$key]), $money));
            }
        }

        $seller = $this->sellerProfile->reportIdentity($organization);
        $scope = InvoiceRegisterReportScope::lines($filters);
        $this->layout->refuseUnsupportedHeader($seller, $scope);
        $this->refuseUnsupportedCustomers($rows, $selected);
        $layout = $this->layout->columns(
            array_combine($selected, array_map(fn (string $key) => $all[$key]['width'], $selected)),
            self::WRAPPING, 'customer', $cells, $totals, $orientation,
        );

        return view('finance.register-pdf', [
            'seller' => $seller,
            'logo' => $this->layout->logo($organization),
            'title' => 'RAPPORT DE FACTURATION',
            'footerTitle' => 'Rapport de facturation',
            'facts' => [
                ['Mois', $filters->period->label()],
                ['Magasin', $filters->store?->name ?? 'Tous les magasins'],
                ['Factures', $rows->count()],
                [count($currencies) > 1 ? 'Devises' : 'Devise', implode(', ', $currencies)],
                ['Soldes arrêtés au', InvoiceRegisterReportScope::date($asOf)],
                ['Généré le', BusinessTime::now($organization)->format('d/m/Y H:i')],
            ],
            'orientation' => $orientation,
            'scope' => $scope,
            'columns' => array_map(fn (string $key) => ['key' => $key, 'label' => $all[$key]['label'], 'money' => $all[$key]['money']], $selected),
            'wrapping' => self::WRAPPING,
            'widths' => $layout['widths'],
            'rows' => $cells,
            'totals' => $totals,
        ])->render();
    }

    /**
     * Looks only at what this report would print: an Arabic customer name does not block a report without the customer
     * column.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $selected
     */
    private function refuseUnsupportedCustomers(Collection $rows, array $selected): void
    {
        if (! in_array('customer', $selected, true)) {
            return;
        }
        $affected = $rows->filter(fn (array $row) => $this->layout->unsupported(InvoiceRegisterColumns::customer($row)))->pluck('invoice_number');
        if ($affected->isNotEmpty()) {
            $this->layout->refuse(sprintf(
                '%d facture(s) ont un nom de client en caractères arabes ou hébreux (%s%s).', $affected->count(),
                $affected->take(5)->implode(', '), $affected->count() > 5 ? '…' : '',
            ), ' ou décochez la colonne Client');
        }
    }
}
