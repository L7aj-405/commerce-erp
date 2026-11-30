<?php

namespace App\Services\Finance\Export;

/**
 * The columns of the unbilled sales register as the exports print them. One list for the XLSX, the PDF report, the server
 * allow-list and the column picker of the page.
 *
 * `width`: narrowest legible PDF width in millimetres; `sheet`: XLSX width in characters. `money` columns are the only
 * ones ever totalled. `pdf` false: spreadsheet only (the detail behind the net collected amount).
 */
final class UnbilledOrderColumns
{
    private const COLUMNS = [
        'number' => ['label' => 'N° commande', 'field' => 'order_number', 'type' => 'text', 'width' => 21, 'sheet' => 18, 'default' => true],
        'sale_date' => ['label' => 'Date de vente', 'field' => 'sale_date', 'type' => 'date', 'width' => 16, 'sheet' => 15, 'default' => true],
        'customer' => ['label' => 'Client', 'field' => 'customer', 'type' => 'wrap', 'width' => 27, 'sheet' => 32, 'default' => true],
        'store' => ['label' => 'Magasin', 'field' => 'store', 'type' => 'wrap', 'width' => 18, 'sheet' => 18, 'default' => false],
        'delivery_date' => ['label' => 'Livraison complète', 'field' => 'delivery_date', 'type' => 'date', 'width' => 16, 'sheet' => 15, 'default' => false],
        'settlement_date' => ['label' => 'Règlement intégral', 'field' => 'settlement_date', 'type' => 'date', 'width' => 16, 'sheet' => 15, 'default' => false],
        'ht' => ['label' => 'Montant HT', 'field' => 'net_excl_tax', 'type' => 'money', 'width' => 18, 'sheet' => 16, 'default' => true],
        'tva' => ['label' => 'TVA', 'field' => 'tax_total', 'type' => 'money', 'width' => 17, 'sheet' => 14, 'default' => true],
        'ttc' => ['label' => 'Montant TTC', 'field' => 'total_incl_tax', 'type' => 'money', 'width' => 18, 'sheet' => 16, 'default' => true],
        'returns' => ['label' => 'Retours', 'field' => 'returned', 'type' => 'money', 'width' => 17, 'sheet' => 15, 'default' => false],
        'net' => ['label' => 'Vente nette TTC', 'field' => 'net', 'type' => 'money', 'width' => 18, 'sheet' => 17, 'default' => true],
        'collections' => ['label' => 'Encaissements enregistrés', 'field' => 'collections', 'type' => 'money', 'width' => 20, 'sheet' => 17, 'default' => false, 'pdf' => false],
        'refunds' => ['label' => 'Remboursements', 'field' => 'refunds', 'type' => 'money', 'width' => 20, 'sheet' => 17, 'default' => false, 'pdf' => false],
        'collected' => ['label' => 'Encaissé net', 'field' => 'collected', 'type' => 'money', 'width' => 18, 'sheet' => 16, 'default' => true],
        'outstanding' => ['label' => 'Reste à payer', 'field' => 'outstanding', 'type' => 'money', 'width' => 18, 'sheet' => 16, 'default' => true],
        'delivery_status' => ['label' => 'Livraison', 'field' => 'delivery_status', 'type' => 'center', 'width' => 20, 'sheet' => 26, 'default' => true],
        'payment_status' => ['label' => 'Règlement', 'field' => 'payment_status', 'type' => 'center', 'width' => 19, 'sheet' => 23, 'default' => true],
        'invoice_status' => ['label' => 'Facturation', 'field' => 'invoice_status', 'type' => 'center', 'width' => 17, 'sheet' => 20, 'default' => false],
        'age' => ['label' => 'Ancienneté (j)', 'field' => 'age_days', 'short' => 'Âge (j)', 'type' => 'integer', 'width' => 14, 'sheet' => 14, 'default' => false],
    ];

    public const DELIVERY_LABELS = [
        'not_delivered' => 'Non livrée', 'partial' => 'Partiellement livrée', 'in_transit' => 'Expédiée / en transit',
        'delivered' => 'Livrée intégralement', 'direct' => 'Remise directe confirmée', 'unknown' => 'Non établie (historique)',
    ];

    public const PAYMENT_LABELS = [
        'unpaid' => 'Non réglée', 'partial' => 'Partiellement réglée', 'paid' => 'Réglée',
        'fully_returned' => 'Retournée intégralement', 'zero_value' => 'Montant nul',
    ];

    public const INVOICE_LABELS = ['none' => 'Non facturée', 'draft' => 'Brouillon non émis'];

    public const CATEGORY_LABELS = [
        'finalized' => 'Ventes finalisées', 'to_collect' => 'À encaisser', 'to_finalize' => 'À finaliser', 'all' => 'Toutes',
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::COLUMNS;
    }

    /** @return array<string, array<string, mixed>> the columns the PDF report offers */
    public static function pdf(): array
    {
        return array_filter(self::COLUMNS, fn (array $column) => $column['pdf'] ?? true);
    }

    /** @return list<string> */
    public static function defaults(): array
    {
        return array_keys(array_filter(self::pdf(), fn (array $column) => $column['default']));
    }

    /** @return array{columns: list<array{key: string, width: int, default: bool}>, pageWidths: array<string, int>, dense: int} the picker's rules */
    public static function layout(): array
    {
        $columns = self::pdf();

        return [
            'columns' => array_values(array_map(fn (string $key, array $column) => ['key' => $key, 'width' => $column['width'], 'default' => $column['default']],
                array_keys($columns), $columns)),
            'pageWidths' => InvoiceRegisterColumns::PAGE_WIDTHS,
            // A selection that does not fit at the normal type size may be printed smaller, at this share (%) of the widths.
            'dense' => 84,
        ];
    }

    /**
     * The value of a cell: a signed decimal string for money (returns reduce the sale), `Y-m-d` or null for dates, a day
     * count or null for the age, otherwise the printed text.
     *
     * @param  array<string, mixed>  $row  a register row
     */
    public static function value(array $row, string $key): mixed
    {
        $value = $row[self::COLUMNS[$key]['field']];

        return match ($key) {
            'returns', 'refunds' => trim((string) $value, '0.') !== '' ? '-'.$value : $value,
            'delivery_status' => self::DELIVERY_LABELS[$value],
            'payment_status' => self::PAYMENT_LABELS[$value],
            // R05: the complement of an invoiced order that no issued invoice covers yet.
            'invoice_status' => $value === 'complement' ? 'Complément non facturé' : self::INVOICE_LABELS[$value],
            default => $value,
        };
    }
}
