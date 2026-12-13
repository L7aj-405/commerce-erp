<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\Export\InvoiceRegisterColumns;
use App\Services\Finance\Export\InvoiceRegisterReportScope;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\InvoiceRegisterFilters;
use Illuminate\Validation\ValidationException;

/** « Factures clients »: the Facturation register with its own filters, column list and totals. */
class InvoicesReport extends FinanceReport
{
    public function __construct(private readonly FinanceInvoiceRegister $register) {}

    public function key(): string
    {
        return 'invoices';
    }

    public function label(): string
    {
        return 'Factures clients';
    }

    public function columns(User $user, Organization $organization): array
    {
        $simple = ['number', 'invoice_date', 'customer', 'ttc', 'outstanding'];
        $columns = [];
        foreach (InvoiceRegisterColumns::all() as $key => $column) {
            $type = match (true) {
                $column['money'] => ExportColumn::MONEY,
                str_ends_with($key, 'date') => ExportColumn::DATE,
                $key === 'customer' => ExportColumn::WRAP,
                default => ExportColumn::TEXT,
            };
            $columns[] = new ExportColumn($key, $column['label'], $type, $column['money'] ? 16 : ($key === 'customer' ? 30 : 18), $column['default'],
                in_array($key, $simple, true), $column['money'], in_array($key, ['invoice_date', 'due_date', 'customer', 'status'], true));
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->monthFilter($organization, $input),
            $this->storeFilter($organization, $input),
            $this->inputFilter('search', 'Recherche', $filters->search),
            $this->selectFilter('date_type', 'Type de date', $filters->dateType, ['invoice' => 'Date de facturation', 'due' => 'Date d’échéance']),
            $this->inputFilter('date_from', 'Du', $filters->dateFrom, 'date'),
            $this->inputFilter('date_to', 'Au', $filters->dateTo, 'date'),
            $this->selectFilter('status', 'Statut de règlement', $filters->status, InvoiceRegisterColumns::STATUS_LABELS),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $asOf = now();
        $rows = $this->register->rows($organization, $filters, $asOf);
        $this->within($rows->count(), $limit);

        $records = $rows->map(function (array $row): array {
            $cells = [];
            foreach (InvoiceRegisterColumns::all() as $key => $column) {
                $cells[$key] = match (true) {
                    $column['money'] => InvoiceRegisterColumns::amount($row, $key),
                    $key === 'customer' => InvoiceRegisterColumns::customer($row),
                    $key === 'status' => InvoiceRegisterColumns::STATUS_LABELS[$row['settlement_status']],
                    $row[$column['field']] === null => null,
                    str_ends_with($key, 'date') => substr((string) $row[$column['field']], 0, 10),
                    default => (string) $row[$column['field']],
                };
            }

            return ['currency' => (string) $row['currency_code'], 'cells' => $cells];
        })->values()->all();

        return new ExportDataset(
            records: $records,
            facts: [...InvoiceRegisterReportScope::lines($filters), ['Soldes arrêtés au', $asOf->format('d/m/Y')]],
            fileStem: 'Rapport_Facturation_'.$filters->period->month,
            totals: InvoiceRegisterColumns::totals($rows),
        );
    }

    private function validated(Organization $organization, array $input): InvoiceRegisterFilters
    {
        [$filters, $errors] = InvoiceRegisterFilters::fromInput($this->period($organization, $input), $this->store($organization, $input), $input);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $filters;
    }
}
