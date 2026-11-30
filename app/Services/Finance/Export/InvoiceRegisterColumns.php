<?php

namespace App\Services\Finance\Export;

use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * The twelve columns of the invoice register, in register order, as the exports print them. One list for the XLSX, the
 * PDF report, the server allow-list and the column picker of the page.
 *
 * `width` is the narrowest width in millimetres at which the column stays legible in the PDF report; `money` columns are
 * the only ones that are ever totalled.
 */
final class InvoiceRegisterColumns
{
    /** Printable width in millimetres of an A4 page with the report's 10 mm side margins. */
    public const PAGE_WIDTHS = ['landscape' => 277, 'portrait' => 190];

    private const COLUMNS = [
        'number' => ['label' => 'N° facture', 'field' => 'invoice_number', 'width' => 20, 'default' => true, 'money' => false],
        'invoice_date' => ['label' => 'Date de facturation', 'field' => 'invoice_date', 'width' => 18, 'default' => true, 'money' => false],
        'customer' => ['label' => 'Client', 'field' => 'customer', 'width' => 30, 'default' => true, 'money' => false],
        'due_date' => ['label' => 'Date d’échéance', 'field' => 'due_date', 'width' => 18, 'default' => false, 'money' => false],
        'ht' => ['label' => 'Montant HT', 'field' => 'net_excl_tax', 'width' => 21, 'default' => true, 'money' => true],
        'tva' => ['label' => 'TVA', 'field' => 'tax_total', 'width' => 21, 'default' => true, 'money' => true],
        'ttc' => ['label' => 'Montant TTC', 'field' => 'total_incl_tax', 'width' => 21, 'default' => true, 'money' => true],
        'credit_notes' => ['label' => 'Avoirs', 'field' => 'credited_amount', 'width' => 21, 'default' => false, 'money' => true],
        'net' => ['label' => 'Facturé net', 'field' => 'net_total_incl_tax', 'width' => 21, 'default' => false, 'money' => true],
        'paid' => ['label' => 'Montant réglé', 'field' => 'paid_amount', 'width' => 21, 'default' => true, 'money' => true],
        'outstanding' => ['label' => 'Reste à payer', 'field' => 'outstanding', 'width' => 21, 'default' => true, 'money' => true],
        'status' => ['label' => 'Statut', 'field' => 'settlement_status', 'width' => 24, 'default' => false, 'money' => false],
    ];

    public const STATUS_LABELS = [
        'paid' => 'Réglée', 'partial' => 'Partiellement réglée', 'unpaid' => 'Non réglée',
        'settled_by_credit_note' => 'Soldée par avoir', 'settled_mixed' => 'Soldée mixte',
    ];

    /** @return array<string, array{label: string, field: string, width: int, default: bool, money: bool}> */
    public static function all(): array
    {
        return self::COLUMNS;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::COLUMNS);
    }

    /** @return list<string> */
    public static function defaults(): array
    {
        return array_keys(array_filter(self::COLUMNS, fn (array $column) => $column['default']));
    }

    /** @return array{columns: list<array{key: string, width: int, default: bool}>, pageWidths: array<string, int>} the picker's rules */
    public static function layout(): array
    {
        return [
            'columns' => array_values(array_map(fn (string $key, array $column) => ['key' => $key, 'width' => $column['width'], 'default' => $column['default']],
                self::keys(), self::COLUMNS)),
            'pageWidths' => self::PAGE_WIDTHS,
        ];
    }

    /**
     * The text of a non-monetary cell, exactly as the register means it.
     *
     * @param  array<string, mixed>  $row  a register summary row
     */
    public static function customer(array $row): string
    {
        return (string) ($row['customer_company'] ?: $row['customer_name'] ?: '—');
    }

    /**
     * The signed decimal string shown in a monetary column: a credit note reduces the invoice, as on the register.
     *
     * @param  array<string, mixed>  $row
     */
    public static function amount(array $row, string $key): string
    {
        $value = (string) $row[self::COLUMNS[$key]['field']];

        return $key === 'credit_notes' && trim($value, '0.') !== '' ? '-'.$value : $value;
    }

    /**
     * Totals of the monetary columns, one set per currency: different currencies are never added together.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, array<string, string>> currency => column key => exact decimal total
     */
    public static function totals(Collection $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $currency = (string) $row['currency_code'];
            foreach (self::COLUMNS as $key => $column) {
                if ($column['money']) {
                    $totals[$currency][$key] = Decimal::add($totals[$currency][$key] ?? '0', self::amount($row, $key));
                }
            }
        }
        ksort($totals);

        return $totals;
    }
}
