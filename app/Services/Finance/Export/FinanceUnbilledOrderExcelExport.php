<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use App\Support\Decimal;
use OpenSpout\Writer\XLSX\Options\PaperSize;

/**
 * Every unbilled sale of the selection as an accounting workbook (RegisterWorkbook), with every register column, on A3
 * landscape: nineteen columns would not stay legible on A4.
 */
class FinanceUnbilledOrderExcelExport
{
    /** Synchronous ceiling: see the benchmark in the FC-03.2 document. A larger selection is refused, never truncated. */
    public const MAX_ROWS = 5000;

    public function __construct(
        private readonly FinanceUnbilledOrderRegister $register,
        private readonly RegisterWorkbook $workbook,
    ) {}

    /** @return array{path: string, filename: string, rows: int} a private temporary file: the caller sends then deletes it */
    public function build(Organization $organization, UnbilledOrderFilters $filters): array
    {
        ['rows' => $rows, 'as_of' => $asOf] = $this->register->selection($organization, $filters);
        abort_if($rows->isEmpty(), 422, 'Aucune commande ne correspond aux filtres sélectionnés.');
        abort_if($rows->count() > self::MAX_ROWS, 422, sprintf(
            'L’export Excel est limité à %d commandes (%d sélectionnées). Réduisez la période ou ajoutez un filtre.',
            self::MAX_ROWS, $rows->count(),
        ));

        $all = UnbilledOrderColumns::all();
        $keys = array_keys($all);
        $totals = [];
        foreach ($rows as $row) {
            foreach ($keys as $position => $key) {
                if ($all[$key]['type'] === 'money') {
                    $currency = $row['currency_code'];
                    $totals[$currency][$position] = Decimal::add($totals[$currency][$position] ?? '0', UnbilledOrderColumns::value($row, $key));
                }
            }
        }
        ksort($totals);

        $path = $this->workbook->write($organization, [
            'prefix' => 'finance_unbilled_register_',
            // One word: the writer does not quote the sheet name in the repeated-header definition.
            'sheet' => 'Registre',
            'title' => 'REGISTRE DES COMMANDES NON FACTURÉES', 'footer' => 'Registre des commandes non facturées',
            'period' => UnbilledOrderReportScope::period($filters), 'store' => $filters->store?->name ?? 'Tous les magasins',
            'paper' => PaperSize::A3,
            'meta' => [
                ...UnbilledOrderReportScope::lines($filters),
                ['Nombre de commandes', (string) $rows->count()],
                ['Situation financière au', InvoiceRegisterReportScope::date($asOf)],
            ],
            'columns' => array_values(array_map(fn (array $column) => ['label' => $column['label'], 'width' => $column['sheet'], 'type' => $column['type']], $all)),
            'count' => $rows->count(),
            'rows' => $rows->values()->map(fn (array $row) => [
                'currency' => $row['currency_code'],
                'cells' => array_map(fn (string $key) => UnbilledOrderColumns::value($row, $key), $keys),
            ]),
            'totals' => $totals,
        ]);

        return ['path' => $path, 'filename' => UnbilledOrderReportScope::filename($filters, 'xlsx'), 'rows' => $rows->count()];
    }
}
