<?php

namespace App\Services\Exports;

use App\Services\Finance\Export\XlsxHeaderImage;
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
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * The XLSX of an ExportDocument. Amounts and quantities are numeric cells, dates are date cells, and every piece of text
 * is an explicit, formula-safe string cell. Totals are the ERP's exact decimals, never spreadsheet formulas.
 */
class ExportXlsxRenderer
{
    /** @return string the path of a private temporary file: the caller sends then deletes it */
    public function render(ExportDocument $document, ExportConfig $config): string
    {
        $path = tempnam(sys_get_temp_dir(), 'export_studio_');
        if ($path === false) {
            throw new RuntimeException('Impossible de préparer le fichier Excel.');
        }
        register_shutdown_function(static fn () => is_file($path) && @unlink($path));

        $raw = $config->mode === 'raw';
        $pro = $config->mode === 'professional';
        $accent = strtoupper(ltrim($document->accent, '#'));
        $writer = new Writer;
        try {
            $writer->openToFile($path);
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(trim(mb_substr((string) preg_replace('#[\\\\/?*\[\]:]+#', ' ', $document->title), 0, 31), " '") ?: 'Export');
            foreach ($document->columns as $index => $column) {
                $sheet->setColumnWidth($column['width'], $index + 1);
            }

            $line = 0;
            $add = function (array $cells, float $height = 0) use ($writer, &$line): void {
                $row = new Row($cells);
                if ($height > 0) {
                    $row->setHeight($height);
                }
                $writer->addRow($row);
                $line++;
            };

            if (! $raw) {
                // The logo sits over empty rows, so it never covers text.
                if ($document->logo !== null) {
                    for ($i = 0; $i < 4; $i++) {
                        $add([], 21);
                    }
                }
                if ($document->identity['name']) {
                    $add([$this->text($document->identity['name'], (new Style)->setFontBold()->setFontSize(14))], 20);
                }
                $muted = (new Style)->setFontSize(9)->setFontColor('5F635A');
                foreach ($document->identity['lines'] as $content) {
                    $add([$this->text($content, $muted)]);
                }
                $title = (new Style)->setFontBold()->setFontSize(13);
                $add([$this->text($document->title, $pro ? $title->setFontColor($accent) : $title)], 19);
                $label = (new Style)->setFontColor('5F635A');
                foreach ([...$document->facts, ['Généré le', $document->generatedAt]] as [$name, $value]) {
                    $add([$this->text($name.' : '.$value, $label)]);
                }
                $add([]);
            }

            $head = new Style;
            if ($pro) {
                $head->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor($accent)->setShouldWrapText()->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
            } elseif (! $raw) {
                $head->setFontBold()->setShouldWrapText()->setBorder(new Border(new BorderPart(Border::BOTTOM, '1F211D', Border::WIDTH_THIN, Border::STYLE_SOLID)));
            }
            $add(array_map(function (array $column) use ($head) {
                $style = clone $head;
                if (in_array($column['type'], [ExportColumn::MONEY, ExportColumn::QUANTITY, ExportColumn::INTEGER], true)) {
                    $style->setCellAlignment(CellAlignment::RIGHT);
                }

                return $this->text($column['label'], $style);
            }, $document->columns));
            if (! $raw) {
                $sheet->setSheetView((new SheetView)->setFreezeRow($line + 1));
            }

            $styles = [];
            foreach ($document->rows as $row) {
                $emphasis = ! in_array($row['kind'], ['row', 'line'], true);
                $cells = [];
                foreach ($document->columns as $index => $column) {
                    // Raw data carries the currency in the number format only when amounts would otherwise be ambiguous.
                    $currency = $document->mixedCurrency || ! $raw ? (string) $row['currency'] : '';
                    $key = ($emphasis ? 'total' : 'body').'|'.$column['type'].'|'.$currency;
                    $style = $styles[$key] ??= $this->style($column['type'], $currency, $emphasis, $config->mode);
                    if ($index === 0 && isset($row['label'])) {
                        $cells[] = $this->text($row['label'], $style);

                        continue;
                    }
                    $value = $row['cells'][$column['key']] ?? null;
                    $cells[] = $value === null || $value === '' ? new EmptyCell(null, $style) : match ($column['type']) {
                        // The file stores IEEE doubles; no calculation is ever made on the converted value.
                        ExportColumn::MONEY, ExportColumn::QUANTITY => new NumericCell((float) $value, $style),
                        ExportColumn::INTEGER => new NumericCell((int) $value, $style),
                        ExportColumn::DATE => new DateTimeCell(new DateTimeImmutable(substr((string) $value, 0, 10), new DateTimeZone('UTC')), $style),
                        default => $this->text((string) $value, $style),
                    };
                }
                $add($cells);
            }
            if ($document->notes !== []) {
                $add([]);
                foreach ($document->notes as $note) {
                    $add([$this->text($note, (new Style)->setFontSize(9)->setFontColor('5F635A'))]);
                }
            }
            $writer->close();

            if ($document->logo !== null && ! $raw) {
                XlsxHeaderImage::embed($path, $document->logo, 220, 84);
            }
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return $path;
    }

    private function style(string $type, string $currency, bool $emphasis, string $mode): Style
    {
        $style = (new Style)->setCellVerticalAlignment(CellVerticalAlignment::TOP);
        $code = preg_replace('/[^A-Z]/', '', $currency);
        match ($type) {
            ExportColumn::MONEY => $style->setFormat($code === '' ? '#,##0.00' : '#,##0.00" '.$code.'"'),
            ExportColumn::QUANTITY => $style->setFormat('#,##0.####'),
            ExportColumn::INTEGER => $style->setFormat('0'),
            ExportColumn::DATE => $style->setFormat('dd/mm/yyyy')->setCellAlignment(CellAlignment::LEFT),
            ExportColumn::WRAP => $style->setShouldWrapText(),
            default => null,
        };
        if ($mode !== 'raw' && $emphasis) {
            $style->setFontBold();
            if ($mode === 'professional') {
                $style->setBackgroundColor('E9EDE5');
            }
        }

        return $style;
    }

    private function text(string $value, Style $style): Cell
    {
        // An explicit string cell: Cell::fromValue() would turn a leading "=" into a formula.
        return new StringCell((string) SpreadsheetSafeText::escape($value), $style);
    }
}
