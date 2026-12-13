<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\Export\UnbilledOrderColumns;
use App\Services\Finance\Export\UnbilledOrderReportScope;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use Illuminate\Validation\ValidationException;

/** « Commandes clients non facturées »: the unbilled sales register, with its own filters and column list. */
class UnbilledOrdersReport extends FinanceReport
{
    public function __construct(private readonly FinanceUnbilledOrderRegister $register) {}

    public function key(): string
    {
        return 'unbilled_orders';
    }

    public function label(): string
    {
        return 'Commandes clients non facturées';
    }

    public function columns(User $user, Organization $organization): array
    {
        $simple = ['number', 'sale_date', 'customer', 'ttc', 'outstanding'];
        $columns = [];
        foreach (UnbilledOrderColumns::all() as $key => $column) {
            $type = match ($column['type']) {
                'money' => ExportColumn::MONEY,
                'date' => ExportColumn::DATE,
                'integer' => ExportColumn::INTEGER,
                'wrap' => ExportColumn::WRAP,
                default => ExportColumn::TEXT,
            };
            $columns[] = new ExportColumn($key, $column['label'], $type, $column['sheet'], $column['default'], in_array($key, $simple, true),
                $column['type'] === 'money', in_array($key, ['sale_date', 'customer', 'store', 'delivery_status', 'payment_status'], true));
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->monthFilter($organization, $input),
            $this->storeFilter($organization, $input),
            $this->selectFilter('u_period', 'Portée', $filters->period === null ? 'all' : 'month', ['month' => 'Mois sélectionné', 'all' => 'Toutes les périodes']),
            $this->selectFilter('u_category', 'Catégorie', $filters->category, UnbilledOrderColumns::CATEGORY_LABELS),
            $this->inputFilter('u_search', 'Recherche', $filters->search),
            $this->selectFilter('u_payment', 'Statut de règlement', $filters->payment, UnbilledOrderColumns::PAYMENT_LABELS),
            $this->selectFilter('u_delivery', 'Statut de livraison', $filters->delivery, UnbilledOrderColumns::DELIVERY_LABELS),
            $this->selectFilter('u_date_type', 'Type de date', $filters->dateType, ['sale' => 'Date de vente', 'delivery' => 'Livraison complète', 'settlement' => 'Règlement intégral']),
            $this->inputFilter('u_date_from', 'Du', $filters->dateFrom, 'date'),
            $this->inputFilter('u_date_to', 'Au', $filters->dateTo, 'date'),
            $this->selectFilter('u_age', 'Ancienneté', $filters->age, ['0_7' => '0 à 7 jours', '8_15' => '8 à 15 jours', '16_30' => '16 à 30 jours', '31_plus' => 'Plus de 30 jours']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $selection = $this->register->selection($organization, $filters);
        $rows = $selection['rows'];
        $this->within($rows->count(), $limit);

        $records = $rows->map(function (array $row): array {
            $cells = [];
            foreach (array_keys(UnbilledOrderColumns::all()) as $key) {
                $value = UnbilledOrderColumns::value($row, $key);
                $cells[$key] = str_ends_with($key, '_date') && $value !== null ? substr((string) $value, 0, 10) : $value;
            }

            return ['currency' => (string) $row['currency_code'], 'cells' => $cells];
        })->values()->all();

        $totals = [];
        foreach ($selection['indicators'] as $indicator) {
            $totals[$indicator['currency_code']] = [
                'ttc' => $indicator['total_incl_tax'], 'net' => $indicator['net'],
                'collected' => $indicator['collected'], 'outstanding' => $indicator['outstanding'],
            ];
        }

        return new ExportDataset(
            records: $records,
            facts: [...UnbilledOrderReportScope::lines($filters), ['Situation au', implode('/', array_reverse(explode('-', $selection['as_of'])))]],
            fileStem: 'Commandes_non_facturees_'.($filters->period?->month ?? 'toutes_periodes'),
            totals: $totals,
        );
    }

    private function validated(Organization $organization, array $input): UnbilledOrderFilters
    {
        [$filters, $errors] = UnbilledOrderFilters::fromInput($this->period($organization, $input), $this->store($organization, $input), $input);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $filters;
    }
}
