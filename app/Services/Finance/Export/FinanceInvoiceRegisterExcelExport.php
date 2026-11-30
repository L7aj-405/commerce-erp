<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Services\DocumentSellerProfile;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Support\BusinessTime;
use App\Support\SpreadsheetSafeText;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\HeaderFooter;
use OpenSpout\Writer\XLSX\Options\PageMargin;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * The filtered invoice register as an accounting workbook: the organization's identity (embedded logo, or its legal name),
 * the scope, every matching invoice with all twelve columns and one totals row per currency; ready to print on A4
 * landscape, one page wide, and left fully editable.
 *
 * Amounts are numeric cells, dates are date cells, every piece of text (invoice numbers and customer names included) is an
 * explicit, formula-safe string cell. Totals are computed in exact decimals by the ERP, never by spreadsheet formulas.
 */
class FinanceInvoiceRegisterExcelExport
{
    private const WIDTHS = [18, 15, 34, 15, 16, 14, 16, 14, 16, 16, 16, 21];

    /** Columns of the company block beside the logo, and of the report block (0-based, inclusive). */
    private const REPORT_FROM = 8;

    private const LAST = 11;

    private const LOGO_COLUMNS = 2;

    /** The logo box: it fits inside the first two columns and the first four rows, so it never covers text. */
    private const LOGO_WIDTH_PX = 220;

    private const LOGO_HEIGHT_PX = 84;

    private const HEADER_ROW_HEIGHT = 19;

    private const INK = '1F211D';

    private const MUTED = '5F635A';

    private const STRIPE = 'F5F6F2';

    private const TOTAL_FILL = 'E9EDE5';

    private const LINE = 'D9DBD3';

    public function __construct(
        private readonly FinanceInvoiceRegister $register,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly ReportLogoResolver $logos,
    ) {}

    /** @return array{path: string, filename: string, rows: int} a private temporary file: the caller sends then deletes it */
    public function build(Organization $organization, InvoiceRegisterFilters $filters): array
    {
        $asOf = now();
        $rows = $this->register->rows($organization, $filters, $asOf);
        abort_if($rows->isEmpty(), 422, 'Aucune facture ne correspond aux filtres sélectionnés.');

        $identity = $this->sellerProfile->reportIdentity($organization);
        $logo = $this->logos->resolve($organization);
        $accent = strtoupper(ltrim($identity['accent_color'], '#'));

        $path = tempnam(sys_get_temp_dir(), 'finance_invoice_register_');
        if ($path === false) {
            throw new RuntimeException('Impossible de préparer le fichier Excel.');
        }
        // Also covers a request killed before the response removed the file.
        register_shutdown_function(static fn () => is_file($path) && @unlink($path));

        $options = new Options;
        $options->setPageSetup(new PageSetup(PageOrientation::LANDSCAPE, PaperSize::A4, 0, 1));
        $options->setPageMargin(new PageMargin(0.5, 0.35, 0.6, 0.35, 0.2, 0.3));
        $options->setHeaderFooter(new HeaderFooter(oddFooter: $this->footer($identity['legal_name'])));
        $writer = new Writer($options);

        try {
            $writer->openToFile($path);
            $sheet = $writer->getCurrentSheet();
            $sheet->setName('Factures');
            foreach (self::WIDTHS as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }

            $line = 0;
            $add = function (array $cells, float $height = 0) use ($writer, &$line): int {
                $row = new Row($cells);
                if ($height > 0) {
                    $row->setHeight($height);
                }
                $writer->addRow($row);

                return ++$line;
            };

            $this->masthead($add, $options, $identity, $logo !== null, $filters, $accent, BusinessTime::now($organization)->format('d/m/Y H:i'));

            $divider = (new Style)->setBorder(new Border(new BorderPart(Border::BOTTOM, $accent, Border::WIDTH_MEDIUM, Border::STYLE_SOLID)));
            $add(array_map(fn () => new EmptyCell(null, $divider), self::WIDTHS), 8);

            $label = (new Style)->setFontSize(10)->setFontColor(self::MUTED)->setCellVerticalAlignment(CellVerticalAlignment::TOP);
            $value = (new Style)->setFontSize(10)->setFontBold()->setFontColor(self::INK)->setShouldWrapText()->setCellAlignment(CellAlignment::LEFT)->setCellVerticalAlignment(CellVerticalAlignment::TOP);
            $meta = [
                ...InvoiceRegisterReportScope::lines($filters),
                ['Nombre de factures', (string) $rows->count()],
                ['Soldes arrêtés au', InvoiceRegisterReportScope::date($asOf->toDateString())],
            ];
            foreach ($meta as [$name, $content]) {
                $number = $add([$this->text($name, $label), $this->text($content, $value)], 16);
                $options->mergeCells(1, $number, 7, $number);
            }
            $add([], 8);

            $head = (new Style)->setFontBold()->setFontSize(10)->setFontColor('FFFFFF')->setBackgroundColor($accent)
                ->setShouldWrapText()->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
            $headRight = (clone $head)->setCellAlignment(CellAlignment::RIGHT);
            $headCenter = (clone $head)->setCellAlignment(CellAlignment::CENTER);
            $headerRow = $add(array_values(array_map(fn (string $key, array $column) => $this->text($column['label'], match (true) {
                $column['money'] => $headRight, $key === 'status' => $headCenter, default => $head,
            }), InvoiceRegisterColumns::keys(), InvoiceRegisterColumns::all())), 28);
            $sheet->setSheetView((new SheetView)->setFreezeRow($headerRow + 1));
            $sheet->setAutoFilter(new AutoFilter(0, $headerRow, self::LAST, $headerRow + $rows->count()));
            $sheet->setPrintTitleRows('$'.$headerRow.':$'.$headerRow);

            $styles = [];
            foreach ($rows->values() as $index => $row) {
                $stripe = $index % 2;
                $currency = $row['currency_code'];
                $styles["text{$stripe}"] ??= $this->bodyStyle($stripe === 1);
                $styles["wrap{$stripe}"] ??= $this->bodyStyle($stripe === 1)->setShouldWrapText();
                $styles["status{$stripe}"] ??= $this->bodyStyle($stripe === 1)->setCellAlignment(CellAlignment::CENTER);
                $styles["date{$stripe}"] ??= $this->bodyStyle($stripe === 1)->setFormat('dd/mm/yyyy')->setCellAlignment(CellAlignment::LEFT);
                $styles["money{$stripe}{$currency}"] ??= $this->bodyStyle($stripe === 1)->setFormat($this->moneyFormat($currency));

                $cells = [];
                foreach (InvoiceRegisterColumns::all() as $key => $column) {
                    $cells[] = match (true) {
                        $column['money'] => $this->number(InvoiceRegisterColumns::amount($row, $key), $styles["money{$stripe}{$currency}"]),
                        $key === 'invoice_date', $key === 'due_date' => $this->date($row[$column['field']], $styles["date{$stripe}"]),
                        $key === 'customer' => $this->text(InvoiceRegisterColumns::customer($row), $styles["wrap{$stripe}"]),
                        $key === 'status' => $this->text(InvoiceRegisterColumns::STATUS_LABELS[$row['settlement_status']], $styles["status{$stripe}"]),
                        default => $this->text((string) $row[$column['field']], $styles["text{$stripe}"]),
                    };
                }
                // A long customer name gets the height to wrap; spreadsheet programs do not size rows of a generated file.
                $add($cells, 17 * max(1, (int) ceil(mb_strlen(InvoiceRegisterColumns::customer($row)) / 36)));
            }

            // Separated by an empty row so a filter or a sort never takes the totals for an invoice.
            $add([], 8);
            $total = fn () => (new Style)->setFontBold()->setFontSize(11)->setBackgroundColor(self::TOTAL_FILL)->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
                ->setBorder(new Border(new BorderPart(Border::TOP, self::INK, Border::WIDTH_MEDIUM, Border::STYLE_SOLID), new BorderPart(Border::BOTTOM, self::INK, Border::WIDTH_THIN, Border::STYLE_SOLID)));
            $totalText = $total();
            foreach (InvoiceRegisterColumns::totals($rows) as $currency => $totals) {
                $money = $total()->setFormat($this->moneyFormat($currency));
                $cells = [];
                foreach (InvoiceRegisterColumns::all() as $key => $column) {
                    $cells[] = match (true) {
                        $key === 'number' => $this->text('Totaux '.$currency, $totalText),
                        $column['money'] => $this->number($totals[$key], $money),
                        default => new EmptyCell(null, $totalText),
                    };
                }
                $add($cells, 20);
            }
            $writer->close();

            if ($logo !== null) {
                XlsxHeaderImage::embed($path, $logo, self::LOGO_WIDTH_PX, self::LOGO_HEIGHT_PX);
            }
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return ['path' => $path, 'filename' => "Facturation_{$filters->period->month}.xlsx", 'rows' => $rows->count()];
    }

    /**
     * At least four rows: the logo (when there is one) on the left, the company identity beside it, or from the first
     * column when there is none, and the report title block on the right.
     *
     * @param  callable(list<Cell>, float): int  $add
     * @param  array<string, mixed>  $identity
     */
    private function masthead(callable $add, Options $options, array $identity, bool $hasLogo, InvoiceRegisterFilters $filters, string $accent, string $generatedAt): void
    {
        $from = $hasLogo ? self::LOGO_COLUMNS : 0;
        $small = (new Style)->setFontSize(9)->setFontColor(self::MUTED)->setShouldWrapText()->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $company = [[$identity['legal_name'], (new Style)->setFontBold()->setFontSize($hasLogo ? 14 : 18)->setFontColor(self::INK)->setShouldWrapText()->setCellVerticalAlignment(CellVerticalAlignment::CENTER)]];
        foreach ([$identity['address'], implode('   ·   ', $identity['contacts']), implode('   ·   ', $identity['identifiers'])] as $content) {
            if ($content !== null && $content !== '') {
                $company[] = [trim((string) preg_replace('/\s*\R\s*/u', ', ', $content)), $small];
            }
        }
        $right = (new Style)->setFontSize(10)->setFontColor(self::INK)->setCellAlignment(CellAlignment::RIGHT)->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $report = [
            ['RAPPORT DE FACTURATION', (new Style)->setFontBold()->setFontSize(16)->setFontColor($accent)->setCellAlignment(CellAlignment::RIGHT)->setCellVerticalAlignment(CellVerticalAlignment::CENTER)],
            [$filters->period->label(), (clone $right)->setFontBold()],
            [$filters->store?->name ?? 'Tous les magasins', $right],
            ['Généré le '.$generatedAt, $right],
        ];

        // Characters that fit on one line of the company block, to give long names and addresses the height they need.
        $perLine = (int) (array_sum(array_slice(self::WIDTHS, $from, self::REPORT_FROM - $from)) * 0.9);
        for ($index = 0; $index < max(count($company), count($report)); $index++) {
            $cells = array_map(fn () => new EmptyCell(null, null), self::WIDTHS);
            $height = self::HEADER_ROW_HEIGHT;
            if (isset($company[$index])) {
                [$content, $style] = $company[$index];
                $cells[$from] = $this->text($content, $style);
                $capacity = $index === 0 ? intdiv($perLine * 2, 3) : $perLine;
                $height = max($height, ($index === 0 ? 22 : 14) * (int) ceil(mb_strlen($content) / max(1, $capacity)));
            }
            if (isset($report[$index])) {
                $cells[self::REPORT_FROM] = $this->text($report[$index][0], $report[$index][1]);
                $height = max($height, $index === 0 ? 24 : self::HEADER_ROW_HEIGHT);
            }
            $number = $add($cells, $height);
            if (isset($company[$index])) {
                $options->mergeCells($from, $number, self::REPORT_FROM - 1, $number);
            }
            if (isset($report[$index])) {
                $options->mergeCells(self::REPORT_FROM, $number, self::LAST, $number);
            }
        }
    }

    /** Printed footer. "&" introduces a code in a spreadsheet footer, and the writer inserts the text as raw XML. */
    private function footer(string $company): string
    {
        $name = str_replace('&', '&&', mb_substr($company, 0, 80));
        // A leading digit would be read as a font size.
        $footer = '&L&8 '.$name.'&C&8 Rapport de facturation · Généré par 10xScale ERP&R&8 Page &P / &N';

        return htmlspecialchars($footer, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function bodyStyle(bool $striped): Style
    {
        $style = (new Style)->setFontSize(10)->setFontColor(self::INK)->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->setBorder(new Border(new BorderPart(Border::BOTTOM, self::LINE, Border::WIDTH_THIN, Border::STYLE_SOLID)));

        return $striped ? $style->setBackgroundColor(self::STRIPE) : $style;
    }

    private function text(string $value, ?Style $style = null): Cell
    {
        // An explicit string cell: Cell::fromValue() would turn a leading "=" into a formula.
        return new StringCell((string) SpreadsheetSafeText::escape($value), $style);
    }

    private function date(?string $isoDate, Style $style): Cell
    {
        return $isoDate === null ? new EmptyCell(null, $style) : new DateTimeCell(new DateTimeImmutable($isoDate, new DateTimeZone('UTC')), $style);
    }

    private function number(string $decimal, Style $style): Cell
    {
        // The file format stores IEEE doubles; no calculation is ever made on this value (totals are summed in decimals).
        return new NumericCell((float) $decimal, $style);
    }

    private function moneyFormat(string $currency): string
    {
        return '#,##0.00" '.preg_replace('/[^A-Z]/', '', $currency).'"';
    }
}
