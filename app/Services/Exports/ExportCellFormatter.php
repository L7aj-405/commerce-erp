<?php

namespace App\Services\Exports;

use App\Services\DocumentValueFormatter;

/** The printed text of a cell, shared by the PDF report and the spreadsheet preview. */
class ExportCellFormatter
{
    private const NUMERIC = [ExportColumn::MONEY, ExportColumn::QUANTITY, ExportColumn::INTEGER];

    public function __construct(private readonly DocumentValueFormatter $format) {}

    /**
     * @param  array<string, mixed>  $row
     * @param  array{key: string, type: string}  $column
     */
    public function text(ExportDocument $document, array $row, array $column): string
    {
        if (isset($row['label']) && $column['key'] === $document->columns[0]['key']) {
            return $row['label'];
        }
        $value = $row['cells'][$column['key']] ?? null;
        if ($value === null || $value === '') {
            return '';
        }

        return match ($column['type']) {
            ExportColumn::MONEY => $this->format->money((string) $value).($document->mixedCurrency && $row['currency'] ? ' '.$row['currency'] : ''),
            ExportColumn::QUANTITY => $this->format->decimal((string) $value),
            ExportColumn::DATE => implode('/', array_reverse(explode('-', substr((string) $value, 0, 10)))),
            default => (string) $value,
        };
    }

    /**
     * The spreadsheet preview: the first `$limit` body rows and every total, as text.
     *
     * @return array<string, mixed>
     */
    public function preview(ExportDocument $document, ExportConfig $config, int $limit): array
    {
        $rows = [];
        $body = 0;
        foreach ($document->rows as $row) {
            if (! in_array($row['kind'], ['total', 'total_label'], true) && ++$body > $limit) {
                continue;
            }
            $rows[] = ['kind' => $row['kind'], 'cells' => array_map(fn (array $column) => $this->text($document, $row, $column), $document->columns)];
        }

        return [
            'mode' => $config->mode,
            'title' => $config->mode === 'raw' ? null : $document->title,
            'identity' => $document->identity,
            'logo' => $document->logo && $config->mode !== 'raw' ? 'data:image/png;base64,'.base64_encode($document->logo->png) : null,
            'accent' => $document->accent,
            'facts' => $document->facts,
            'columns' => array_map(fn (array $c) => ['label' => $c['label'], 'width' => $c['width'], 'numeric' => in_array($c['type'], self::NUMERIC, true)], $document->columns),
            'rows' => $rows,
            'notes' => $document->notes,
            'records' => $document->records,
            'truncated' => $body > $limit,
            'shown' => min($body, $limit),
            'body_rows' => $body,
        ];
    }
}
