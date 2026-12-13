<?php

namespace App\Services\Exports;

use App\Models\Organization;
use App\Services\DocumentSellerProfile;
use App\Services\Finance\Export\ReportLogoResolver;
use App\Support\BusinessTime;
use App\Support\Decimal;

/** Applies a configuration to an authorized dataset: column choice and order, identity, grouping, subtotals and totals. */
class ExportDocumentBuilder
{
    public function __construct(
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly ReportLogoResolver $logos,
    ) {}

    /** @param  list<ExportColumn>  $available */
    public function build(Organization $organization, ExportReport $report, ExportDataset $data, ExportConfig $config, array $available): ExportDocument
    {
        $byKey = [];
        foreach ($available as $column) {
            $byKey[$column->key] = $column;
        }
        $columns = [];
        foreach ($config->columns as $choice) {
            if ($choice['visible'] && isset($byKey[$choice['key']])) {
                $column = $byKey[$choice['key']];
                $columns[$column->key] = ['key' => $column->key, 'label' => $column->label, 'type' => $column->type, 'width' => $choice['width']];
            }
        }

        $raw = $config->mode === 'raw';
        $currencies = array_values(array_unique(array_filter(array_column($data->records, 'currency'))));
        sort($currencies);

        $identity = $this->sellerProfile->reportIdentity($organization);
        $lines = [];
        if ($config->branding['address'] && $identity['address']) {
            $lines[] = trim((string) preg_replace('/\s*\R\s*/u', ', ', $identity['address']));
        }
        foreach (['contacts', 'identifiers'] as $part) {
            if ($config->branding[$part] && $identity[$part] !== []) {
                $lines[] = implode('   ·   ', $identity[$part]);
            }
        }

        return new ExportDocument(
            title: $config->title ?? $report->label(),
            identity: ['name' => $raw || ! $config->branding['name'] ? null : $identity['legal_name'], 'lines' => $raw ? [] : $lines],
            logo: $config->mode === 'professional' && $config->branding['logo'] ? $this->logos->resolve($organization) : null,
            accent: $identity['accent_color'],
            facts: $raw ? [] : $data->facts,
            columns: array_values($columns),
            rows: $this->rows($data, $config, $columns, $byKey, $currencies),
            records: count($data->records),
            mixedCurrency: count($currencies) > 1,
            notes: $raw ? [] : $data->notes,
            fileStem: $data->fileStem,
            generatedAt: BusinessTime::now($organization)->format('d/m/Y H:i'),
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns  visible columns, in order
     * @param  array<string, ExportColumn>  $byKey
     * @param  list<string>  $currencies
     * @return list<array<string, mixed>>
     */
    private function rows(ExportDataset $data, ExportConfig $config, array $columns, array $byKey, array $currencies): array
    {
        $visible = array_keys($columns);
        $blank = array_fill_keys($visible, null);
        $summed = array_values(array_filter($visible, fn (string $key) => $byKey[$key]->summable));
        $detail = array_values(array_filter($visible, fn (string $key) => $byKey[$key]->line));

        $groups = ['' => $data->records];
        if ($config->subtotalBy !== null) {
            $groups = [];
            foreach ($data->records as $record) {
                $groups['g'.($record['cells'][$config->subtotalBy] ?? '')][] = $record;
            }
            ksort($groups);
        }

        $rows = [];
        foreach ($groups as $group => $records) {
            if ($config->subtotalBy !== null) {
                $value = substr((string) $group, 1);
                if ($byKey[$config->subtotalBy]->type === ExportColumn::DATE && $value !== '') {
                    $value = implode('/', array_reverse(explode('-', $value)));
                }
                $rows[] = ['kind' => 'group', 'cells' => $blank, 'currency' => null, 'label' => $byKey[$config->subtotalBy]->label.' : '.($value === '' ? '—' : $value)];
            }
            foreach ($records as $record) {
                $cells = [];
                foreach ($visible as $key) {
                    $cells[$key] = $record['cells'][$key] ?? null;
                }
                $rows[] = ['kind' => 'row', 'cells' => $cells, 'currency' => $record['currency']];
                if ($detail === []) {
                    continue;
                }
                foreach ($record['lines'] ?? [] as $line) {
                    $cells = $blank;
                    foreach ($detail as $key) {
                        $cells[$key] = $line[$key] ?? null;
                    }
                    $rows[] = ['kind' => 'line', 'cells' => $cells, 'currency' => $record['currency']];
                }
            }
            if ($config->subtotalBy !== null && $config->totals && $summed !== []) {
                foreach ($this->sums($records, $summed) as $currency => $sums) {
                    $rows = [...$rows, ...$this->totalRows('subtotal', 'Sous-total', (string) $currency, $sums, $visible)];
                }
            }
        }

        if ($config->totals && $summed !== []) {
            $totals = $this->sums($data->records, $summed);
            foreach ($data->totals as $currency => $authoritative) {
                foreach ($summed as $key) {
                    if (isset($authoritative[$key])) {
                        $totals[$currency][$key] = $authoritative[$key];
                    }
                }
            }
            ksort($totals);
            foreach ($totals as $currency => $sums) {
                $rows = [...$rows, ...$this->totalRows('total', 'Total', (string) $currency, $sums, $visible)];
            }
        }

        return $rows;
    }

    /**
     * Exact decimal sums per currency; amounts of different currencies are never added together.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  list<string>  $summed
     * @return array<string, array<string, string>>
     */
    private function sums(array $records, array $summed): array
    {
        $totals = [];
        foreach ($records as $record) {
            if (! ($record['counted'] ?? true)) {
                continue;
            }
            $currency = (string) ($record['currency'] ?? '');
            foreach ($summed as $key) {
                $value = $record['cells'][$key] ?? null;
                $totals[$currency][$key] = Decimal::add($totals[$currency][$key] ?? '0', $value === null || $value === '' ? '0' : (string) $value);
            }
        }
        ksort($totals);

        return $totals;
    }

    /**
     * The label takes the first column; when that column is itself summed, the label gets a row of its own.
     *
     * @param  array<string, string>  $sums
     * @param  list<string>  $visible
     * @return list<array<string, mixed>>
     */
    private function totalRows(string $kind, string $word, string $currency, array $sums, array $visible): array
    {
        $label = trim($word.' '.$currency);
        $cells = array_fill_keys($visible, null);
        foreach ($sums as $key => $sum) {
            $cells[$key] = $sum;
        }
        $rows = [];
        if ($cells[$visible[0]] !== null) {
            $rows[] = ['kind' => 'total_label', 'cells' => array_fill_keys($visible, null), 'currency' => $currency, 'label' => $label];
            $label = null;
        }
        $rows[] = ['kind' => $kind, 'cells' => $cells, 'currency' => $currency] + ($label === null ? [] : ['label' => $label]);

        return $rows;
    }
}
