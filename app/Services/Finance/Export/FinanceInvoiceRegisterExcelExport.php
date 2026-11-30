<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Services\DocumentSellerProfile;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Support\BusinessTime;
use App\Support\SpreadsheetSafeText;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * The filtered invoice register as XLSX: every matching invoice, all twelve columns. Amounts are numeric cells, dates are
 * date cells, every piece of text (invoice numbers and customer names included) is written as an explicit, formula-safe
 * string cell. Totals are computed in exact decimals, one row per currency.
 */
class FinanceInvoiceRegisterExcelExport
{
    private const WIDTHS = [24, 18, 32, 18, 17, 15, 17, 15, 17, 17, 17, 22];

    public function __construct(
        private readonly FinanceInvoiceRegister $register,
        private readonly DocumentSellerProfile $sellerProfile,
    ) {}

    /** @return array{path: string, filename: string, rows: int} a private temporary file: the caller sends then deletes it */
    public function build(Organization $organization, InvoiceRegisterFilters $filters): array
    {
        $asOf = now();
        $rows = $this->register->rows($organization, $filters, $asOf);
        abort_if($rows->isEmpty(), 422, 'Aucune facture ne correspond aux filtres sélectionnés.');

        $path = tempnam(sys_get_temp_dir(), 'finance_invoice_register_');
        if ($path === false) {
            throw new RuntimeException('Impossible de préparer le fichier Excel.');
        }
        $writer = new Writer;
        try {
            $writer->openToFile($path);
            $sheet = $writer->getCurrentSheet();
            $sheet->setName('Factures');
            foreach (self::WIDTHS as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }

            $bold = (new Style)->setFontBold();
            $meta = [
                [$this->sellerProfile->organizationIdentity($organization)['legal_name']],
                ['Rapport de facturation'],
                ...InvoiceRegisterReportScope::lines($filters),
                ['Nombre de factures', (string) $rows->count()],
                ['Soldes arrêtés au', InvoiceRegisterReportScope::date($asOf->toDateString())],
                ['Généré le', BusinessTime::now($organization)->format('d/m/Y H:i')],
            ];
            foreach ($meta as $index => $line) {
                $writer->addRow(new Row(array_map(fn (string $value) => $this->text($value, $index === 0 ? (new Style)->setFontBold()->setFontSize(13) : ($index === 1 ? $bold : null)), $line)));
            }
            $writer->addRow(new Row([]));

            $headerRow = count($meta) + 2;
            $header = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('243B31')->setShouldWrapText();
            $writer->addRow(new Row(array_values(array_map(fn (array $column) => $this->text($column['label'], $header), InvoiceRegisterColumns::all()))));
            $sheet->setSheetView((new SheetView)->setFreezeRow($headerRow + 1));
            $sheet->setAutoFilter(new AutoFilter(0, $headerRow, count(self::WIDTHS) - 1, $headerRow + $rows->count()));

            $date = (new Style)->setFormat('dd/mm/yyyy');
            $money = [];
            foreach ($rows as $row) {
                $style = $money[$row['currency_code']] ??= $this->moneyStyle($row['currency_code']);
                $cells = [];
                foreach (InvoiceRegisterColumns::all() as $key => $column) {
                    $cells[] = match (true) {
                        $column['money'] => $this->number(InvoiceRegisterColumns::amount($row, $key), $style),
                        $key === 'invoice_date', $key === 'due_date' => $this->date($row[$column['field']], $date),
                        $key === 'customer' => $this->text(InvoiceRegisterColumns::customer($row)),
                        $key === 'status' => $this->text(InvoiceRegisterColumns::STATUS_LABELS[$row['settlement_status']]),
                        default => $this->text((string) $row[$column['field']]),
                    };
                }
                $writer->addRow(new Row($cells));
            }

            // Separated by an empty row so a filter or a sort never takes the totals for an invoice.
            $writer->addRow(new Row([]));
            foreach (InvoiceRegisterColumns::totals($rows) as $currency => $totals) {
                $style = $this->moneyStyle($currency)->setFontBold();
                $cells = [];
                foreach (InvoiceRegisterColumns::all() as $key => $column) {
                    $cells[] = match (true) {
                        $key === 'number' => $this->text('Totaux '.$currency, $bold),
                        $column['money'] => $this->number($totals[$key], $style),
                        default => new EmptyCell(null, null),
                    };
                }
                $writer->addRow(new Row($cells));
            }
            $writer->close();
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return ['path' => $path, 'filename' => "Facturation_{$filters->period->month}.xlsx", 'rows' => $rows->count()];
    }

    private function text(string $value, ?Style $style = null): Cell
    {
        // An explicit string cell: Cell::fromValue() would turn a leading "=" into a formula.
        return new StringCell((string) SpreadsheetSafeText::escape($value), $style);
    }

    private function date(?string $isoDate, Style $style): Cell
    {
        return $isoDate === null ? new EmptyCell(null, null) : new DateTimeCell(new DateTimeImmutable($isoDate, new DateTimeZone('UTC')), $style);
    }

    private function number(string $decimal, Style $style): Cell
    {
        // The file format stores IEEE doubles; no calculation is ever made on this value (totals are summed in decimals).
        return new NumericCell((float) $decimal, $style);
    }

    private function moneyStyle(string $currency): Style
    {
        $code = preg_replace('/[^A-Z]/', '', $currency);

        return (new Style)->setFormat('#,##0.00" '.$code.'"');
    }
}
