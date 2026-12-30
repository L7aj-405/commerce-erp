<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Services\DocumentSellerProfile;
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
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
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
 * The accounting workbook shared by the Finance registers: the organization's identity (embedded logo, or its legal name),
 * the scope, every row and one totals row per currency; ready to print in landscape, one page wide, and left fully
 * editable.
 *
 * Amounts are numeric cells, dates are date cells, every piece of text (document numbers and customer names included) is
 * an explicit, formula-safe string cell. Totals are computed in exact decimals by the ERP, never by spreadsheet formulas.
 */
class RegisterWorkbook
{
    /** The company block ends, and the report block starts, this many columns before the right edge. */
    private const REPORT_COLUMNS = 4;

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
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly ReportLogoResolver $logos,
    ) {}

    /**
     * `columns`: label, width (characters) and type: `text`, `wrap`, `center`, `date` (`Y-m-d` or null), `money` (decimal
     * string), `integer` (int or null). `rows` hold one value per column, in that order, and their currency. `totals`:
     * currency => column index => decimal string; the label goes in the first column.
     *
     * @param  array{prefix: string, sheet: string, title: string, footer: string, period: string, store: string, paper?: PaperSize,
     *     meta: list<array{string, string}>, columns: list<array{label: string, width: int, type: string}>,
     *     rows: iterable<int, array{currency: string, cells: list<mixed>}>, count: int, totals: array<string, array<int, string>>} $report
     * @return string the path of a private temporary file: the caller sends then deletes it
     */
    public function write(Organization $organization, array $report): string
    {
        $identity = $this->sellerProfile->reportIdentity($organization);
        $logo = $this->logos->resolve($organization);
        $accent = strtoupper(ltrim($identity['accent_color'], '#'));
        $columns = $report['columns'];
        $widths = array_column($columns, 'width');
        $last = count($columns) - 1;

        $path = tempnam(sys_get_temp_dir(), $report['prefix']);
        if ($path === false) {
            throw new RuntimeException('Impossible de préparer le fichier Excel.');
        }
        // Also covers a request killed before the response removed the file.
        register_shutdown_function(static fn () => is_file($path) && @unlink($path));

        $options = new Options(
            pageMargin: new PageMargin(0.5, 0.35, 0.6, 0.35, 0.2, 0.3),
            pageSetup: new PageSetup(PageOrientation::LANDSCAPE, $report['paper'] ?? PaperSize::A4, 0, 1),
            headerFooter: new HeaderFooter(oddFooter: $this->footer($identity['legal_name'], $report['footer'])),
        );
        $writer = new Writer($options);

        try {
            $writer->openToFile($path);
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($report['sheet']);
            foreach ($widths as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }

            $line = 0;
            $add = function (array $cells, float $height = 0) use ($writer, &$line): int {
                $writer->addRow(new Row($cells, $height));

                return ++$line;
            };

            $block = [$report['title'], $report['period'], $report['store'], 'Généré le '.BusinessTime::now($organization)->format('d/m/Y H:i')];
            $this->masthead($add, $options, $identity, $logo !== null, $widths, $block, $accent);

            $divider = $this->base()->withBorder(new Border(new BorderPart(BorderName::BOTTOM, $accent, BorderWidth::MEDIUM, BorderStyle::SOLID)));
            $add(array_map(fn () => new EmptyCell(null, $divider), $widths), 8);

            $label = $this->base()->withFontSize(10)->withFontColor(self::MUTED)->withCellVerticalAlignment(CellVerticalAlignment::TOP);
            $value = $this->base()->withFontSize(10)->withFontBold(true)->withFontColor(self::INK)->withShouldWrapText(true)->withCellAlignment(CellAlignment::LEFT)->withCellVerticalAlignment(CellVerticalAlignment::TOP);
            foreach ($report['meta'] as [$name, $content]) {
                $number = $add([$this->text($name, $label), $this->text($content, $value)], 16);
                $options->mergeCells(1, $number, min(7, $last), $number);
            }
            $add([], 8);

            $head = $this->base()->withFontBold(true)->withFontSize(10)->withFontColor('FFFFFF')->withBackgroundColor($accent)
                ->withShouldWrapText(true)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);
            $headRight = $head->withCellAlignment(CellAlignment::RIGHT);
            $headCenter = $head->withCellAlignment(CellAlignment::CENTER);
            $headerRow = $add(array_values(array_map(fn (array $column) => $this->text($column['label'], match ($column['type']) {
                'money', 'integer' => $headRight, 'center' => $headCenter, default => $head,
            }), $columns)), 28);
            $sheet->setSheetView(new SheetView(freezeRow: $headerRow + 1));
            $sheet->setAutoFilter(new AutoFilter(0, $headerRow, $last, $headerRow + $report['count']));
            $sheet->setPrintTitleRows('$'.$headerRow.':$'.$headerRow);

            $styles = [];
            $index = 0;
            foreach ($report['rows'] as $row) {
                $stripe = $index++ % 2;
                $currency = $row['currency'];
                $styles["text{$stripe}"] ??= $this->bodyStyle($stripe === 1);
                $styles["wrap{$stripe}"] ??= $this->bodyStyle($stripe === 1)->withShouldWrapText(true);
                $styles["center{$stripe}"] ??= $this->bodyStyle($stripe === 1)->withCellAlignment(CellAlignment::CENTER);
                $styles["date{$stripe}"] ??= $this->bodyStyle($stripe === 1)->withFormat('dd/mm/yyyy')->withCellAlignment(CellAlignment::LEFT);
                $styles["integer{$stripe}"] ??= $this->bodyStyle($stripe === 1)->withFormat('0')->withCellAlignment(CellAlignment::RIGHT);
                $styles["money{$stripe}{$currency}"] ??= $this->bodyStyle($stripe === 1)->withFormat($this->moneyFormat($currency));

                $cells = [];
                $lines = 1;
                foreach ($columns as $position => $column) {
                    $content = $row['cells'][$position];
                    $type = $column['type'];
                    $cells[] = match ($type) {
                        'money' => $this->number($content, $styles["money{$stripe}{$currency}"]),
                        'integer' => $content === null ? new EmptyCell(null, $styles["integer{$stripe}"]) : new NumericCell($content, $styles["integer{$stripe}"]),
                        'date' => $this->date($content, $styles["date{$stripe}"]),
                        default => $this->text((string) $content, $styles["{$type}{$stripe}"]),
                    };
                    // A long name gets the height to wrap; spreadsheet programs do not size rows of a generated file.
                    if ($type === 'wrap') {
                        $lines = max($lines, (int) ceil(mb_strlen((string) $content) / ($column['width'] + 2)));
                    }
                }
                $add($cells, 17 * $lines);
            }

            // Separated by an empty row so a filter or a sort never takes the totals for a row.
            $add([], 8);
            $totalText = $this->base()->withFontBold(true)->withFontSize(11)->withBackgroundColor(self::TOTAL_FILL)->withCellVerticalAlignment(CellVerticalAlignment::CENTER)
                ->withBorder(new Border(new BorderPart(BorderName::TOP, self::INK, BorderWidth::MEDIUM, BorderStyle::SOLID), new BorderPart(BorderName::BOTTOM, self::INK, BorderWidth::THIN, BorderStyle::SOLID)));
            foreach ($report['totals'] as $currency => $totals) {
                $money = $totalText->withFormat($this->moneyFormat($currency));
                $cells = [];
                foreach (array_keys($columns) as $position) {
                    $cells[] = match (true) {
                        $position === 0 => $this->text('Totaux '.$currency, $totalText),
                        isset($totals[$position]) => $this->number($totals[$position], $money),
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

        return $path;
    }

    /**
     * At least four rows: the logo (when there is one) on the left, the company identity beside it, or from the first
     * column when there is none, and the report title block on the right.
     *
     * @param  callable(list<Cell>, float): int  $add
     * @param  array<string, mixed>  $identity
     * @param  list<int>  $widths
     * @param  array{string, string, string, string}  $block  title, period, store, generation date
     */
    private function masthead(callable $add, Options $options, array $identity, bool $hasLogo, array $widths, array $block, string $accent): void
    {
        $from = $hasLogo ? self::LOGO_COLUMNS : 0;
        $reportFrom = count($widths) - self::REPORT_COLUMNS;
        $last = count($widths) - 1;
        $small = $this->base()->withFontSize(9)->withFontColor(self::MUTED)->withShouldWrapText(true)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $company = [[$identity['legal_name'], $this->base()->withFontBold(true)->withFontSize($hasLogo ? 14 : 18)->withFontColor(self::INK)->withShouldWrapText(true)->withCellVerticalAlignment(CellVerticalAlignment::CENTER)]];
        foreach ([$identity['address'], implode('   ·   ', $identity['contacts']), implode('   ·   ', $identity['identifiers'])] as $content) {
            if ($content !== null && $content !== '') {
                $company[] = [trim((string) preg_replace('/\s*\R\s*/u', ', ', $content)), $small];
            }
        }
        $right = $this->base()->withFontSize(10)->withFontColor(self::INK)->withCellAlignment(CellAlignment::RIGHT)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $title = $this->base()->withFontBold(true)->withFontSize(mb_strlen($block[0]) > 30 ? 13 : 16)->withFontColor($accent)->withShouldWrapText(true)
            ->withCellAlignment(CellAlignment::RIGHT)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $report = [[$block[0], $title], [$block[1], $right->withFontBold(true)], [$block[2], $right], [$block[3], $right]];

        // Characters that fit on one line of each block, to give long names, titles and addresses the height they need.
        $perLine = (int) (array_sum(array_slice($widths, $from, $reportFrom - $from)) * 0.9);
        $titleLine = (int) (array_sum(array_slice($widths, $reportFrom)) * 0.75);
        for ($index = 0; $index < max(count($company), count($report)); $index++) {
            $cells = array_map(fn () => new EmptyCell(null, null), $widths);
            $height = self::HEADER_ROW_HEIGHT;
            if (isset($company[$index])) {
                [$content, $style] = $company[$index];
                $cells[$from] = $this->text($content, $style);
                $capacity = $index === 0 ? intdiv($perLine * 2, 3) : $perLine;
                $height = max($height, ($index === 0 ? 22 : 14) * (int) ceil(mb_strlen($content) / max(1, $capacity)));
            }
            if (isset($report[$index])) {
                $cells[$reportFrom] = $this->text($report[$index][0], $report[$index][1]);
                $height = max($height, $index === 0 ? 24 * (int) ceil(mb_strlen($block[0]) / max(1, $titleLine)) : self::HEADER_ROW_HEIGHT);
            }
            $number = $add($cells, $height);
            if (isset($company[$index])) {
                $options->mergeCells($from, $number, $reportFrom - 1, $number);
            }
            if (isset($report[$index])) {
                $options->mergeCells($reportFrom, $number, $last, $number);
            }
        }
    }

    /** Printed footer. "&" introduces a code in a spreadsheet footer, and the writer inserts the text as raw XML. */
    private function footer(string $company, string $report): string
    {
        $name = str_replace('&', '&&', mb_substr($company, 0, 80));
        // A leading digit would be read as a font size.
        $footer = '&L&8 '.$name.'&C&8 '.$report.' · Généré par 10xScale ERP&R&8 Page &P / &N';

        return htmlspecialchars($footer, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** A cell style renders on its own in OpenSpout 5, so it carries the workbook font unless it sets another. */
    private function base(): Style
    {
        return new Style(fontSize: Options::DEFAULT_FONT_SIZE, fontName: Options::DEFAULT_FONT_NAME);
    }

    private function bodyStyle(bool $striped): Style
    {
        $style = $this->base()->withFontSize(10)->withFontColor(self::INK)->withCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->withBorder(new Border(new BorderPart(BorderName::BOTTOM, self::LINE, BorderWidth::THIN, BorderStyle::SOLID)));

        return $striped ? $style->withBackgroundColor(self::STRIPE) : $style;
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
