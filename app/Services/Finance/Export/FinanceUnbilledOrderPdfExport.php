<?php

namespace App\Services\Finance\Export;

use App\Contracts\PdfGenerator;
use App\Models\Organization;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentValueFormatter;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * "Registre des commandes non facturées" as a printable report, with the columns the user chose (kept in register order),
 * through the same Dompdf pipeline and layout rules as the invoice report. Only the chosen columns carry amounts, totals
 * included. French only; Arabic and Hebrew content is refused rather than printed corrupted.
 */
class FinanceUnbilledOrderPdfExport
{
    /**
     * Synchronous ceiling: Dompdf lays out the whole table in memory, and this register's many columns come close to the
     * server's 512 MB at 500 rows (see the benchmark in the FC-03.2 document). A larger selection is refused, never
     * truncated.
     */
    public const MAX_ROWS = 300;

    private const WRAPPING = ['customer', 'store', 'delivery_status', 'payment_status', 'invoice_status'];

    public function __construct(
        private readonly PdfGenerator $pdf,
        private readonly FinanceUnbilledOrderRegister $register,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentValueFormatter $format,
        private readonly RegisterPdfLayout $layout,
    ) {}

    /**
     * @param  list<string>  $columns  allow-listed column keys, in any order
     * @return array{bytes: string, filename: string, rows: int}
     */
    public function build(Organization $organization, UnbilledOrderFilters $filters, array $columns, string $orientation, bool $showTotals): array
    {
        ['rows' => $rows, 'as_of' => $asOf] = $this->register->selection($organization, $filters);
        abort_if($rows->isEmpty(), 422, 'Aucune commande ne correspond aux filtres sélectionnés.');
        abort_if($rows->count() > self::MAX_ROWS, 422, sprintf(
            'Le rapport PDF est limité à %d commandes (%d sélectionnées). Réduisez la sélection ou exportez en Excel.',
            self::MAX_ROWS, $rows->count(),
        ));

        $bytes = $this->pdf->generate($this->html($organization, $filters, $rows, $columns, $orientation, $showTotals, $asOf), [
            'pageNumbers' => true, 'orientation' => $orientation,
            'pagination' => ['margin_x_mm' => 10, 'margin_y_mm' => 6],
        ]);

        return ['bytes' => $bytes, 'filename' => UnbilledOrderReportScope::filename($filters, 'pdf'), 'rows' => $rows->count()];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $columns
     */
    public function html(Organization $organization, UnbilledOrderFilters $filters, Collection $rows, array $columns, string $orientation, bool $showTotals, string $asOf): string
    {
        $all = UnbilledOrderColumns::pdf();
        $selected = array_values(array_intersect(array_keys($all), $columns));
        $currencies = $rows->pluck('currency_code')->unique()->sort()->values()->all();
        $mixed = count($currencies) > 1;
        $money = array_values(array_filter($selected, fn (string $key) => $all[$key]['type'] === 'money'));

        $cells = [];
        $sums = [];
        foreach ($rows as $row) {
            $line = [];
            foreach ($selected as $key) {
                $value = UnbilledOrderColumns::value($row, $key);
                $line[$key] = match ($all[$key]['type']) {
                    'money' => $this->format->money($value).($mixed ? ' '.$row['currency_code'] : ''),
                    'date' => InvoiceRegisterReportScope::date($value) ?: '—',
                    'integer' => $value === null ? '—' : (string) $value,
                    default => (string) $value,
                };
                if ($all[$key]['type'] === 'money') {
                    $sums[$row['currency_code']][$key] = Decimal::add($sums[$row['currency_code']][$key] ?? '0', $value);
                }
            }
            $cells[] = $line;
        }
        $totals = [];
        if ($showTotals && $money !== []) {
            ksort($sums);
            foreach ($sums as $currency => $amounts) {
                $totals[$currency] = array_map(fn (string $amount) => $this->format->money($amount), $amounts);
            }
        }

        $seller = $this->sellerProfile->reportIdentity($organization);
        $scope = UnbilledOrderReportScope::lines($filters);
        $this->layout->refuseUnsupportedHeader($seller, $scope);
        $this->refuseUnsupportedRows($rows, $selected);
        $layout = $this->layout->columns(
            array_combine($selected, array_map(fn (string $key) => $all[$key]['width'], $selected)),
            self::WRAPPING, in_array('customer', $selected, true) ? 'customer' : $selected[0], $cells, $totals, $orientation, true,
        );

        return view('finance.register-pdf', [
            'seller' => $seller,
            'logo' => $this->layout->logo($organization),
            'title' => 'REGISTRE DES COMMANDES NON FACTURÉES',
            'footerTitle' => 'Registre des commandes non facturées',
            'facts' => [
                ['Période', UnbilledOrderReportScope::period($filters)],
                ['Magasin', $filters->store?->name ?? 'Tous les magasins'],
                ['Catégorie', UnbilledOrderColumns::CATEGORY_LABELS[$filters->category]],
                ['Commandes', $rows->count()],
                [$mixed ? 'Devises' : 'Devise', implode(', ', $currencies)],
                ['Situation au', InvoiceRegisterReportScope::date($asOf)],
                ['Généré le', BusinessTime::now($organization)->format('d/m/Y H:i')],
            ],
            'orientation' => $orientation,
            'scope' => $scope,
            'columns' => array_map(fn (string $key) => ['key' => $key, 'label' => $all[$key]['short'] ?? $all[$key]['label'], 'money' => $all[$key]['type'] === 'money'], $selected),
            'wrapping' => self::WRAPPING,
            'widths' => $layout['widths'],
            'dense' => $layout['dense'],
            'rows' => $cells,
            'totals' => $totals,
        ])->render();
    }

    /**
     * Looks only at what this report would print.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $selected
     */
    private function refuseUnsupportedRows(Collection $rows, array $selected): void
    {
        foreach (['customer' => 'client', 'store' => 'magasin'] as $key => $noun) {
            if (! in_array($key, $selected, true)) {
                continue;
            }
            $affected = $rows->filter(fn (array $row) => $this->layout->unsupported((string) $row[$key]))->pluck('order_number');
            if ($affected->isNotEmpty()) {
                $this->layout->refuse(sprintf(
                    '%d commande(s) ont un nom de %s en caractères arabes ou hébreux (%s%s).', $affected->count(), $noun,
                    $affected->take(5)->implode(', '), $affected->count() > 5 ? '…' : '',
                ), $key === 'customer' ? ' ou décochez la colonne Client' : ' ou décochez la colonne Magasin');
            }
        }
    }
}
