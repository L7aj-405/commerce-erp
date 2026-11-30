<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\InvoiceRegisterFilters;

/**
 * The filtered invoice register as an accounting workbook (RegisterWorkbook): every matching invoice with all twelve
 * columns, on A4 landscape.
 */
class FinanceInvoiceRegisterExcelExport
{
    private const WIDTHS = [18, 15, 34, 15, 16, 14, 16, 14, 16, 16, 16, 21];

    public function __construct(
        private readonly FinanceInvoiceRegister $register,
        private readonly RegisterWorkbook $workbook,
    ) {}

    /** @return array{path: string, filename: string, rows: int} a private temporary file: the caller sends then deletes it */
    public function build(Organization $organization, InvoiceRegisterFilters $filters): array
    {
        $asOf = now();
        $rows = $this->register->rows($organization, $filters, $asOf);
        abort_if($rows->isEmpty(), 422, 'Aucune facture ne correspond aux filtres sélectionnés.');

        $keys = InvoiceRegisterColumns::keys();
        $columns = array_map(fn (string $key, int $width) => [
            'label' => InvoiceRegisterColumns::all()[$key]['label'], 'width' => $width,
            'type' => match (true) {
                InvoiceRegisterColumns::all()[$key]['money'] => 'money',
                $key === 'invoice_date', $key === 'due_date' => 'date',
                $key === 'customer' => 'wrap',
                $key === 'status' => 'center',
                default => 'text',
            },
        ], $keys, self::WIDTHS);

        $path = $this->workbook->write($organization, [
            'prefix' => 'finance_invoice_register_', 'sheet' => 'Factures', 'title' => 'RAPPORT DE FACTURATION',
            'footer' => 'Rapport de facturation', 'period' => $filters->period->label(), 'store' => $filters->store?->name ?? 'Tous les magasins',
            'meta' => [
                ...InvoiceRegisterReportScope::lines($filters),
                ['Nombre de factures', (string) $rows->count()],
                ['Soldes arrêtés au', InvoiceRegisterReportScope::date($asOf->toDateString())],
            ],
            'columns' => $columns,
            'count' => $rows->count(),
            'rows' => $rows->values()->map(fn (array $row) => [
                'currency' => $row['currency_code'],
                'cells' => array_map(fn (string $key) => match (true) {
                    InvoiceRegisterColumns::all()[$key]['money'] => InvoiceRegisterColumns::amount($row, $key),
                    $key === 'customer' => InvoiceRegisterColumns::customer($row),
                    $key === 'status' => InvoiceRegisterColumns::STATUS_LABELS[$row['settlement_status']],
                    default => $row[InvoiceRegisterColumns::all()[$key]['field']],
                }, $keys),
            ]),
            'totals' => array_map(fn (array $totals) => collect($keys)->filter(fn (string $key) => isset($totals[$key]))
                ->mapWithKeys(fn (string $key, int $position) => [$position => $totals[$key]])->all(), InvoiceRegisterColumns::totals($rows)),
        ]);

        return ['path' => $path, 'filename' => "Facturation_{$filters->period->month}.xlsx", 'rows' => $rows->count()];
    }
}
