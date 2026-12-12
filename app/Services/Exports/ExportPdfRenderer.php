<?php

namespace App\Services\Exports;

use App\Contracts\PdfGenerator;
use Illuminate\Validation\ValidationException;

/**
 * The PDF of an ExportDocument through the existing Dompdf pipeline.
 *
 * Legibility is a rule: every column gets the width its longest unbreakable value needs. When the selection does not fit
 * the page, the type size steps down to a floor; below it the export is refused rather than clipped or overlapped.
 * Arabic and Hebrew are refused: Dompdf neither shapes nor reorders them.
 */
class ExportPdfRenderer
{
    private const MIN_FONT = 5.5;

    /** DejaVu Sans advance widths in millimetres per point of type size: digit, capital, anything else. */
    private const GLYPHS = [0.225, 0.273, 0.155];

    private const PADDING_MM = 2.8;

    private const PAGES = ['landscape' => 297, 'portrait' => 210];

    public function __construct(private readonly PdfGenerator $pdf, private readonly ExportCellFormatter $formatter) {}

    /** @return array{bytes: string, font_size: float} */
    public function render(ExportDocument $document, ExportConfig $config): array
    {
        $rows = array_map(fn (array $row) => [
            'kind' => $row['kind'],
            'label' => $row['label'] ?? null,
            // The label is printed by the view; it must not size the first column.
            'text' => array_map(fn (array $column) => isset($row['label']) && $column['key'] === $document->columns[0]['key']
                ? '' : $this->formatter->text($document, $row, $column), $document->columns),
        ], $document->rows);
        $this->refuseUnsupported($document, $rows);
        $layout = $this->layout($document, $config, $rows);

        $html = view('exports.report-pdf', [
            'document' => $document,
            'config' => $config,
            'rows' => $rows,
            'widths' => $layout['widths'],
            'fontSize' => $layout['font'],
        ])->render();

        return [
            'bytes' => $this->pdf->generate($html, [
                'pageNumbers' => $config->pageNumbers,
                'orientation' => $config->orientation,
                'pagination' => ['margin_x_mm' => $config->margin, 'margin_y_mm' => 4],
            ]),
            'font_size' => $layout['font'],
        ];
    }

    /**
     * @param  list<array{kind: string, label: ?string, text: list<string>}>  $rows
     * @return array{widths: list<float>, font: float} widths in percent
     */
    private function layout(ExportDocument $document, ExportConfig $config, array $rows): array
    {
        // Millimetres of layout, not money.
        $available = self::PAGES[$config->orientation] - 2 * $config->margin;
        $font = $config->fontSize;
        while (true) {
            $required = [];
            foreach ($document->columns as $index => $column) {
                // Headings wrap between words, never inside one.
                $longest = 0.0;
                foreach (preg_split('/\s+/u', $column['label']) ?: [] as $word) {
                    $longest = max($longest, $this->width($word, $font));
                }
                foreach ($rows as $row) {
                    if ($row['kind'] === 'group' || $row['kind'] === 'total_label') {
                        continue;
                    }
                    $value = $row['text'][$index];
                    if ($column['type'] === ExportColumn::WRAP) {
                        $longest = max($longest, min(18.0, $this->width($value, $font)));
                    } elseif ($column['type'] === ExportColumn::TEXT) {
                        foreach (preg_split('/\s+/u', $value) ?: [] as $word) {
                            $longest = max($longest, min(34.0, $this->width($word, $font)));
                        }
                    } else {
                        $longest = max($longest, $this->width($value, $font));
                    }
                }
                $required[$index] = $longest + self::PADDING_MM;
            }
            $needed = array_sum($required);
            if ($needed <= $available) {
                break;
            }
            if ($font - 0.5 < self::MIN_FONT) {
                throw ValidationException::withMessages(['columns' => 'Trop de colonnes pour une page lisible : masquez des colonnes'
                    .($config->orientation === 'portrait' ? ', passez en paysage' : '').' ou exportez en Excel.']);
            }
            $font -= 0.5;
        }

        // The spare room is shared according to the configured widths.
        $spare = $available - $needed;
        $weight = array_sum(array_column($document->columns, 'width')) ?: 1;
        $widths = [];
        foreach ($document->columns as $index => $column) {
            $widths[$index] = ($required[$index] + $spare * $column['width'] / $weight) * 100 / $available;
        }

        return ['widths' => $widths, 'font' => $font];
    }

    private function width(string $value, float $font): float
    {
        [$digit, $capital, $other] = self::GLYPHS;
        $digits = preg_match_all('/[0-9]/', $value);
        $capitals = preg_match_all('/[A-Z]/', $value);

        return ($digits * $digit + $capitals * $capital + (mb_strlen($value) - $digits - $capitals) * $other) * $font;
    }

    /** @param  list<array{label: ?string, text: list<string>}>  $rows */
    private function refuseUnsupported(ExportDocument $document, array $rows): void
    {
        $text = [$document->title, (string) $document->identity['name'], ...$document->identity['lines'], ...array_column($document->facts, 1)];
        foreach ($rows as $row) {
            $text = [...$text, (string) $row['label'], ...$row['text']];
        }
        if (preg_match('/[\p{Arabic}\p{Hebrew}]/u', implode(' ', $text)) === 1) {
            throw ValidationException::withMessages(['content' => 'Le contenu comporte des caractères arabes ou hébreux que le moteur PDF actuel afficherait de façon illisible : exportez en Excel ou masquez la colonne concernée.']);
        }
    }
}
