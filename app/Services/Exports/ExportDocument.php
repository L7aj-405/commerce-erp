<?php

namespace App\Services\Exports;

use App\Services\Finance\Export\ReportLogo;

/**
 * The laid-out report: the single model the PDF renderer, the XLSX writer and the spreadsheet preview all read, so a
 * preview cannot differ from the file.
 *
 * `rows`: `kind` is row, line (detail continuation), group, subtotal, total_label or total. `cells` hold raw values.
 */
final class ExportDocument
{
    /**
     * @param  array{name: ?string, lines: list<string>}  $identity
     * @param  list<array{string, string}>  $facts
     * @param  list<array{key: string, label: string, type: string, width: int}>  $columns
     * @param  list<array{kind: string, cells: array<string, mixed>, currency: ?string, label?: string}>  $rows
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly string $title,
        public readonly array $identity,
        public readonly ?ReportLogo $logo,
        public readonly string $accent,
        public readonly array $facts,
        public readonly array $columns,
        public readonly array $rows,
        public readonly int $records,
        public readonly bool $mixedCurrency,
        public readonly array $notes,
        public readonly string $fileStem,
        public readonly string $generatedAt,
    ) {}
}
