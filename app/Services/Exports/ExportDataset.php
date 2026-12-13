<?php

namespace App\Services\Exports;

/**
 * The authorized data of one report for one filter selection, as raw values: text, `Y-m-d` dates, exact decimal strings.
 *
 * A record is `['currency' => ?string, 'cells' => [column => value], 'lines' => [[column => value], …], 'counted' => bool]`.
 * `lines` carry detail columns only. A record with `counted` false (e.g. a cancelled obligation) is listed but never summed.
 * `totals` (currency => column => decimal) are the authoritative service totals; columns absent from it are summed
 * from the records in exact decimals.
 */
final class ExportDataset
{
    /**
     * @param  list<array<string, mixed>>  $records
     * @param  list<array{string, string}>  $facts  what the selection is, for the report header
     * @param  array<string, array<string, string>>  $totals
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly array $records,
        public readonly array $facts,
        public readonly string $fileStem,
        public readonly array $totals = [],
        public readonly array $notes = [],
    ) {}
}
