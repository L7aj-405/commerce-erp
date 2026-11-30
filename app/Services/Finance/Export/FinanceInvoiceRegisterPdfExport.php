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
use Illuminate\Validation\ValidationException;

/**
 * "Rapport de facturation": the filtered register as a printable accounting report, with the columns the user chose (kept
 * in register order), through the existing Dompdf pipeline. French only: that pipeline does not shape Arabic script.
 *
 * Legibility is a rule, not a hope: every column has a minimum width (widened to its longest unbreakable value); a
 * selection that does not fit the page is refused instead of being clipped or shrunk. With the totals option off, no sum
 * appears anywhere; with it on, only the chosen monetary columns are totalled, per currency, once, after the last row.
 *
 * Arabic and Hebrew are refused: Dompdf neither shapes nor reorders them, and a financial document with a corrupted legal
 * name must not look like a correct one.
 */
class FinanceInvoiceRegisterPdfExport
{
    /** Synchronous ceiling (Dompdf lays out the whole table in memory): see the benchmark in the FC-03.1 document. */
    public const MAX_ROWS = 500;

    /**
     * DejaVu Sans advance widths in millimetres [digit, capital letter, anything else]: invoice rows are 7.5 pt regular,
     * the totals row 6.5 pt bold.
     */
    private const ROW_GLYPHS = [1.69, 2.05, 0.9];

    private const TOTAL_GLYPHS = [1.6, 2.0, 0.9];

    private const PADDING_MM = 2.8;

    /** The logo box in millimetres. */
    private const LOGO_WIDTH_MM = 55;

    private const LOGO_HEIGHT_MM = 19;

    /** Right-to-left scripts the PDF engine cannot lay out (includes the Arabic presentation forms). */
    private const UNSUPPORTED_SCRIPT = '/[\p{Arabic}\p{Hebrew}]/u';

    public function __construct(
        private readonly PdfGenerator $pdf,
        private readonly FinanceInvoiceRegister $register,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentValueFormatter $format,
        private readonly ReportLogoResolver $logos,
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
        $this->refuseUnsupportedScript($seller, $scope, $rows, $selected);

        return view('finance.invoice-register-pdf', [
            'seller' => $seller,
            'logo' => $this->logo($organization),
            'month' => $filters->period->label(),
            'store' => $filters->store?->name ?? 'Tous les magasins',
            'orientation' => $orientation,
            'scope' => $scope,
            'count' => $rows->count(),
            'generatedAt' => BusinessTime::now($organization)->format('d/m/Y H:i'),
            'asOf' => InvoiceRegisterReportScope::date($asOf),
            'currencies' => $currencies,
            'columns' => array_map(fn (string $key) => ['key' => $key, 'label' => $all[$key]['label'], 'money' => $all[$key]['money']], $selected),
            'widths' => $this->widths($selected, $cells, $totals, $orientation),
            'rows' => $cells,
            'totals' => $totals,
        ])->render();
    }

    /** @return array{src: string, width: string, height: string}|null the embedded logo and its printed size */
    private function logo(Organization $organization): ?array
    {
        $logo = $this->logos->resolve($organization);
        if ($logo === null) {
            return null;
        }
        [$width, $height] = $logo->fit(self::LOGO_WIDTH_MM, self::LOGO_HEIGHT_MM);

        return [
            'src' => 'data:image/png;base64,'.base64_encode($logo->png),
            'width' => number_format($width, 2, '.', ''),
            'height' => number_format($height, 2, '.', ''),
        ];
    }

    /**
     * Looks only at what this report would print: an Arabic customer name does not block a report without the customer
     * column. Names are never altered or transliterated.
     *
     * @param  array<string, mixed>  $seller
     * @param  list<array{string, string}>  $scope
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $selected
     */
    private function refuseUnsupportedScript(array $seller, array $scope, Collection $rows, array $selected): void
    {
        $unsupported = fn (string $text) => preg_match(self::UNSUPPORTED_SCRIPT, $text) === 1;
        $advice = ' Le moteur PDF actuel les afficherait de façon illisible : exportez en Excel';

        $header = [$seller['legal_name'], (string) $seller['address'], ...$seller['contacts'], ...$seller['identifiers']];
        if ($unsupported(implode(' ', $header))) {
            throw ValidationException::withMessages(['content' => 'Le profil de documents de la société contient des caractères arabes ou hébreux.'.$advice.'.']);
        }
        if ($unsupported(implode(' ', array_column($scope, 1)))) {
            throw ValidationException::withMessages(['content' => 'Le nom du magasin ou la recherche contient des caractères arabes ou hébreux.'.$advice.'.']);
        }
        if (! in_array('customer', $selected, true)) {
            return;
        }
        $affected = $rows->filter(fn (array $row) => $unsupported(InvoiceRegisterColumns::customer($row)))->pluck('invoice_number');
        if ($affected->isNotEmpty()) {
            throw ValidationException::withMessages(['content' => sprintf(
                '%d facture(s) ont un nom de client en caractères arabes ou hébreux (%s%s).', $affected->count(),
                $affected->take(5)->implode(', '), $affected->count() > 5 ? '…' : '',
            ).$advice.' ou décochez la colonne Client.']);
        }
    }

    /**
     * Percentages of the page for the chosen columns only: each gets its legible minimum, then the spare room is shared
     * (the customer name takes the largest part).
     *
     * @param  list<string>  $selected
     * @param  array<int, array<string, string>>  $cells
     * @param  array<string, array<string, string>>  $totals
     * @return array<string, float>
     */
    private function widths(array $selected, array $cells, array $totals, string $orientation): array
    {
        $required = [];
        foreach ($selected as $key) {
            $required[$key] = InvoiceRegisterColumns::all()[$key]['width'];
            // The customer name and the status wrap; numbers, dates and amounts must stay on one line.
            if (in_array($key, ['customer', 'status'], true)) {
                continue;
            }
            foreach ([[self::ROW_GLYPHS, array_column($cells, $key)], [self::TOTAL_GLYPHS, array_column($totals, $key)]] as [$glyphs, $values]) {
                foreach ($values as $value) {
                    $required[$key] = max($required[$key], $this->textWidth($value, $glyphs));
                }
            }
        }

        $page = InvoiceRegisterColumns::PAGE_WIDTHS[$orientation];
        $needed = array_sum($required);
        if ($needed > $page) {
            throw ValidationException::withMessages(['columns' => $orientation === 'portrait'
                ? 'Trop de colonnes pour une page A4 en portrait : choisissez le format paysage ou réduisez la sélection.'
                : 'Trop de colonnes pour une page lisible : réduisez la sélection.']);
        }

        $shares = [];
        foreach ($selected as $key) {
            $shares[$key] = $key === 'customer' ? 4 : 1;
        }
        $spare = $page - $needed;
        $weight = array_sum($shares);
        $widths = [];
        foreach ($selected as $key) {
            // Millimetres of layout, not money.
            $widths[$key] = ($required[$key] + intdiv($spare * $shares[$key] * 100, $weight) / 100) * 100 / $page;
        }

        return $widths;
    }

    /** @param  array{float, float, float}  $glyphs  millimetres of layout (not money), rounded up */
    private function textWidth(string $value, array $glyphs): int
    {
        [$digit, $capital, $other] = $glyphs;
        $digits = preg_match_all('/[0-9]/', $value);
        $capitals = preg_match_all('/[A-Z]/', $value);

        return (int) ceil($digits * $digit + $capitals * $capital + (mb_strlen($value) - $digits - $capitals) * $other + self::PADDING_MM);
    }
}
