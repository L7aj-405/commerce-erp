<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Models\Store;
use App\Services\Finance\CurrencyTotals;
use App\Services\Finance\FinanceCaEncaisseService;
use App\Services\Finance\FinancePeriod;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * CA encaissé workbook: one sheet, one visual group per authoritative
 * SalesOrder/Invoice. Sold items appear once; posted Payments inside the
 * selected payment_date period appear as sub-lines with their own number,
 * date, method and "Montant partiel". Same OpenSpout pipeline as
 * FinanceSituationExcelExport — streamed to a temp file, never buffering rows
 * in a spreadsheet-library object graph, so an arbitrarily large month never
 * blows up memory.
 *
 * Visual grouping: shared group columns (Date de vente,
 * N° facture/commande, Nature, Client, Montant encaissé, Statut) are written
 * only on the group's first row and merged via OpenSpout's native
 * `Options::mergeCells()` (0-indexed columns, 1-indexed rows — never manual
 * XLSX/XML manipulation), across every row the group occupies. Payment
 * columns and item columns stay unmerged so payment sub-lines and sold-line
 * details remain individually visible.
 *
 * The MONETARY "Montant encaissé" column is the one column where merging is
 * also a financial-integrity requirement, not just cosmetics: writing it on
 * every line row (instead of once, merged) would make a naive `=SUM()` over
 * the column silently multiply CA encaissé by the line count — exactly the
 * double-counting the spec forbids. The monthly total below is always
 * computed independently from FinanceCaEncaisseService::total() (a single
 * payment-grain SUM), never by re-summing this sheet's cells.
 *
 * Borders: every item row keeps a light bottom border across its own
 * columns; the LAST row of each transaction (whichever row that is — the
 * only row for a single-item group, or the bottom of the merge otherwise)
 * gets a stronger separator border spanning every column instead, so
 * consecutive transactions are always visually closed off and the border
 * never breaks discontinuously around a merged region (merged cells inherit
 * their edge borders from the cell actually occupying that edge position —
 * middle rows of a merge carry no border at all, since Excel hides their
 * content and edges anyway).
 *
 * Filter/sort note (documented limitation, §14): once a transaction's
 * identifying columns are merged, Excel's AutoFilter/sort on those columns
 * only "sees" a value on the merged range's top-left row — the item rows
 * beneath read as blank for that column. Qté/Référence/Désignation remain
 * fully filterable/sortable on every row since they are never merged.
 *
 * No logo: this workbook was designed on openspout/openspout 4.32, which had
 * no image-embedding API, so it leans on a strong text header instead; the
 * PDF export carries the actual logo branding. Unchanged since the 5.x
 * upgrade (security fix), which made no layout change.
 *
 * Dates are written as plain formatted strings ("12/09/2026"), not native
 * Excel date cells: OpenSpout only assigns a display number format when the
 * cell's Style explicitly sets one (there is no automatic date-shaped
 * default for a DateTimeCell), so a bare Carbon value would otherwise
 * render as a raw serial number. A formatted string keeps the exact same
 * "always readable" guarantee as FinanceSituationExcelExport's own date
 * columns, with zero risk of an unstyled numeric date.
 */
class FinanceCaEncaisseExcelExport
{
    private const HEADER_LABELS = [
        'N° paiement', 'Date de vente', 'Date de paiement', 'N° facture / commande', 'Nature', 'Qté', 'Référence', 'Désignation',
        'Client', 'Mode de paiement', 'Montant partiel', 'Montant encaissé', 'Statut paiement',
    ];

    /** Excel column widths, in character units, matching HEADER_LABELS order. */
    private const COLUMN_WIDTHS = [14, 13, 13, 20, 17, 7, 14, 36, 24, 16, 16, 16, 20];

    /** 0-indexed position of the "Qté" column. */
    private const QUANTITY_COLUMN_INDEX = 5;

    /** 0-indexed position of the "Référence" column. */
    private const REFERENCE_COLUMN_INDEX = 6;

    /** 0-indexed position of the "Désignation" column. */
    private const DESIGNATION_COLUMN_INDEX = 7;

    /** 0-indexed position of the payment sub-line "Montant partiel" column. */
    private const PARTIAL_AMOUNT_COLUMN_INDEX = 10;

    /** 0-indexed position of the shared "Montant encaissé" column. */
    private const AMOUNT_COLUMN_INDEX = 11;

    /** 0-indexed positions of every TRANSACTION-level column — merged across a multi-item group, item columns excluded. */
    private const TRANSACTION_COLUMN_INDEXES = [1, 3, 4, 8, 11, 12];

    /** 1-indexed row the first data row (right after the header) lands on. */
    private const FIRST_DATA_ROW = 7;

    /** @var array<string, Style> */
    private array $sharedStyles = [];

    public function __construct(private readonly FinanceCaEncaisseService $caEncaisse) {}

    /** @return string raw XLSX file bytes */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'finance_ca_encaisse_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($tempPath);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName('CA encaissé');
        foreach (self::COLUMN_WIDTHS as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }

        $writer->addRow(Row::fromValuesWithStyle(['CA encaissé — '.$period->label()], $this->titleStyle()));
        $writer->addRow(Row::fromValues(['Organisation', $organization->name]));
        $writer->addRow(Row::fromValues(['Boutique', $store?->name ?? 'Toutes les boutiques']));
        $writer->addRow(Row::fromValues(['Généré le', now()->format('d/m/Y H:i')]));
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValuesWithStyle(self::HEADER_LABELS, $this->headerStyle()));
        // Freeze the 5 metadata rows + blank + the header itself (row 6), so
        // the header stays visible while scrolling a long month.
        $sheet->setSheetView(new SheetView(freezeRow: 7));

        $currentRow = self::FIRST_DATA_ROW;
        foreach ($this->groups($organization, $period, $store) as $group) {
            $lines = $group['lines'] !== [] ? $group['lines'] : [['quantity' => null, 'designation' => '—', 'reference' => null, 'variant' => null]];
            $payments = $group['payments'];
            $rowCount = max(count($lines), count($payments));
            $lastIndex = $rowCount - 1;
            $startRow = $currentRow;

            for ($index = 0; $index < $rowCount; $index++) {
                $isFirst = $index === 0;
                $isLast = $index === $lastIndex;
                $line = $lines[$index] ?? null;
                $payment = $payments[$index] ?? null;
                $designation = $line ? $line['designation'].($line['variant'] ? ' — '.$line['variant'] : '') : '';

                $values = [
                    $payment['payment_number'] ?? '',
                    $isFirst ? Carbon::parse($group['sale_date'])->format('d/m/Y') : '',
                    $payment ? Carbon::parse($payment['payment_date'])->format('d/m/Y') : '',
                    $isFirst ? $group['reference'] : '',
                    $isFirst ? $group['nature_label'] : '',
                    $line && $line['quantity'] !== null ? $this->quantity($line['quantity']) : '',
                    $line['reference'] ?? '',
                    $designation,
                    $isFirst ? $group['customer'] : '',
                    $payment['method_label'] ?? '',
                    $payment ? $this->amount($payment['amount']) : '',
                    $isFirst ? $this->amount($group['amount']) : '',
                    $isFirst ? $group['status_label'] : '',
                ];
                $styles = [
                    0 => $this->paymentSublineStyle($isLast),
                    1 => $this->transactionCenterStyle($isLast),
                    2 => $this->paymentSublineStyle($isLast),
                    3 => $this->transactionCenterStyle($isLast),
                    4 => $this->transactionCenterStyle($isLast),
                    self::QUANTITY_COLUMN_INDEX => $this->quantityStyle($isLast),
                    self::REFERENCE_COLUMN_INDEX => $this->itemTextStyle($isLast),
                    self::DESIGNATION_COLUMN_INDEX => $this->itemTextStyle($isLast),
                    8 => $this->transactionLeftStyle($isLast),
                    9 => $this->paymentSublineStyle($isLast),
                    self::PARTIAL_AMOUNT_COLUMN_INDEX => $this->partialAmountStyle($isLast, $group['currency_code']),
                    self::AMOUNT_COLUMN_INDEX => $this->transactionAmountStyle($isLast, $group['currency_code']),
                    12 => $this->transactionCenterStyle($isLast),
                ];
                $writer->addRow(Row::fromValuesWithStyles($values, $styles));
                $currentRow++;
            }

            // §5 — never merge a single-item transaction; N > 1 only.
            if ($rowCount > 1) {
                $endRow = $currentRow - 1;
                foreach (self::TRANSACTION_COLUMN_INDEXES as $column) {
                    $writer->getOptions()->mergeCells($column, $startRow, $column, $endRow);
                }
            }
        }

        $totals = $this->caEncaisse->totalsByCurrency($organization, $period, $store) ?: [CurrencyTotals::platformCurrency() => '0.0000'];
        $writer->addRow(Row::fromValues([]));
        foreach ($totals as $currency => $total) {
            $writer->addRow(Row::fromValuesWithStyles(
                [count($totals) > 1 ? 'CA encaissé du mois ('.$currency.')' : 'CA encaissé du mois', '', '', '', '', '', '', '', '', '', '', $this->amount($total), ''],
                array_replace(
                    array_fill(0, count(self::HEADER_LABELS), $this->totalLabelStyle()),
                    [self::AMOUNT_COLUMN_INDEX => $this->totalAmountStyle($currency)],
                ),
            ));
        }

        $writer->close();

        $bytes = file_get_contents($tempPath);
        @unlink($tempPath);

        return $bytes === false ? '' : $bytes;
    }

    /** A cell style renders on its own in OpenSpout 5, so it carries the workbook font unless it sets another. */
    private function base(): Style
    {
        return new Style(fontSize: Options::DEFAULT_FONT_SIZE, fontName: Options::DEFAULT_FONT_NAME);
    }

    /** The writer registers one style per object, so identical looks must share one instance. */
    private function shared(Style $style): Style
    {
        return $this->sharedStyles[serialize($style)] ??= $style;
    }

    private function headerStyle(): Style
    {
        return $this->shared($this->base()
            ->withFontBold(true)
            ->withFontColor(Color::WHITE)
            ->withBackgroundColor('2B3A30')
            ->withCellAlignment(CellAlignment::LEFT));
    }

    private function titleStyle(): Style
    {
        return $this->shared($this->base()->withFontBold(true)->withFontSize(13));
    }

    /** Right-aligned numeric style in the transaction's currency (UX-R11), shared by data and total rows. */
    private function amountStyle(string $currency): Style
    {
        return $this->base()
            ->withCellAlignment(CellAlignment::RIGHT)
            ->withFormat($this->moneyFormat($currency));
    }

    /** MAD keeps the historical « DH » suffix; any other currency is written with its ISO code. */
    private function moneyFormat(string $currency): string
    {
        return '#,##0.00" '.($currency === 'MAD' ? 'DH' : preg_replace('/[^A-Z]/', '', $currency)).'"';
    }

    private function totalAmountStyle(string $currency): Style
    {
        return $this->shared($this->amountStyle($currency)
            ->withFontBold(true)
            ->withFontSize(11)
            ->withBorder($this->totalBorder()));
    }

    private function totalLabelStyle(): Style
    {
        return $this->shared($this->base()
            ->withFontBold(true)
            ->withFontSize(11)
            ->withBorder($this->totalBorder()));
    }

    private function totalBorder(): Border
    {
        return new Border(new BorderPart(BorderName::TOP, Color::BLACK, BorderWidth::MEDIUM, BorderStyle::SOLID));
    }

    private function amount(?string $value): float
    {
        // Presentation-only: the authoritative DECIMAL(19,4) string is never
        // used for calculation past this point — see
        // FinanceSituationExcelExport::amount() for the same convention.
        return round((float) ($value ?? '0'), 2);
    }

    /** @return list<array<string, mixed>> */
    private function groups(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $groups = [];

        foreach ($this->caEncaisse->cursor($organization, $period, $store) as $row) {
            $key = $row['reference_type'] === 'invoice' && $row['invoice_id'] ? 'invoice:'.$row['invoice_id'] : 'order:'.$row['sales_order_id'];
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'sale_date' => $row['sale_date'],
                    'reference' => $row['reference'],
                    'nature_label' => $row['nature_label'],
                    'lines' => $row['lines'],
                    'customer' => $row['customer'],
                    'amount' => '0.0000',
                    'status_label' => $row['status_label'],
                    'currency_code' => $row['currency_code'],
                    'payments' => [],
                ];
            }

            $groups[$key]['amount'] = Decimal::add($groups[$key]['amount'], $row['amount']);
            $groups[$key]['payments'][] = [
                'payment_number' => $row['payment_number'],
                'payment_date' => $row['payment_date'],
                'method_label' => $row['method_label'],
                'amount' => $row['amount'],
            ];
            if (in_array($row['status_label'], ['Paiement comptant', 'Solde / Reliquat'], true)) {
                $groups[$key]['status_label'] = 'Paiement complété';
            }
        }

        return array_values($groups);
    }

    private function quantity(string $value): float
    {
        // Presentation-only, same convention as amount(): the authoritative
        // DECIMAL(19,4) quantity string is never used for calculation here.
        return (float) $value;
    }

    /**
     * Right-aligned, trimmed-decimal numeric style for the "Qté" column —
     * an ITEM-level column, so it always keeps its own light per-row border
     * (never merged), replaced by the heavier transaction separator on the
     * group's last row.
     */
    private function quantityStyle(bool $closing): Style
    {
        return $this->shared($this->base()
            ->withCellAlignment(CellAlignment::RIGHT)
            ->withFormat('0.####')
            ->withBorder($closing ? $this->separatorBorder() : $this->lightBorder()));
    }

    /** Left-aligned ITEM-level style, shared by Référence and Désignation. */
    private function itemTextStyle(bool $closing): Style
    {
        return $this->shared($this->base()
            ->withCellAlignment(CellAlignment::LEFT)
            ->withBorder($closing ? $this->separatorBorder() : $this->lightBorder()));
    }

    /**
     * TRANSACTION-level style for a short, center-aligned value (Numéro,
     * dates, N° facture/commande, Mode, Statut) — the value itself is only
     * ever written on a group's first row (see build()); Excel displays a
     * merged range using the top-left cell's style/value, so this style is
     * what the accountant actually sees once merged. The separator border is
     * only meaningful on whichever row currently closes the transaction
     * (the merge's bottom edge, or the only row of a single-item group) —
     * a middle row of a multi-item merge carries no border at all, since
     * Excel hides its content and edges once merged over.
     */
    private function transactionCenterStyle(bool $closing): Style
    {
        $style = $this->base()
            ->withCellAlignment(CellAlignment::CENTER)
            ->withCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->withShouldWrapText(true);

        return $this->shared($closing ? $style->withBorder($this->separatorBorder()) : $style);
    }

    /** TRANSACTION-level style for a longer, left-aligned value (Client). */
    private function transactionLeftStyle(bool $closing): Style
    {
        $style = $this->base()
            ->withCellAlignment(CellAlignment::LEFT)
            ->withCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->withShouldWrapText(true);

        return $this->shared($closing ? $style->withBorder($this->separatorBorder()) : $style);
    }

    /** TRANSACTION-level, DH-formatted numeric style for "Montant encaissé" once merged/centered vertically. */
    private function transactionAmountStyle(bool $closing, string $currency): Style
    {
        $style = $this->amountStyle($currency)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);

        return $this->shared($closing ? $style->withBorder($this->separatorBorder()) : $style);
    }

    /** Payment sub-lines keep a light separator between payments inside one invoice/order group. */
    private function paymentSublineStyle(bool $closing): Style
    {
        return $this->shared($this->base()
            ->withCellAlignment(CellAlignment::CENTER)
            ->withCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->withShouldWrapText(true)
            ->withBorder($closing ? $this->separatorBorder() : $this->lightBorder()));
    }

    private function partialAmountStyle(bool $closing, string $currency): Style
    {
        return $this->shared($this->amountStyle($currency)->withBorder($closing ? $this->separatorBorder() : $this->lightBorder()));
    }

    /** The heavier rule that closes off one whole transaction from the next — spans every column on that row. */
    private function separatorBorder(): Border
    {
        return new Border(new BorderPart(BorderName::BOTTOM, '2B3A30', BorderWidth::MEDIUM, BorderStyle::SOLID));
    }

    /** The light rule between two sold lines within the SAME transaction. */
    private function lightBorder(): Border
    {
        return new Border(new BorderPart(BorderName::BOTTOM, 'E5E9F0', BorderWidth::THIN, BorderStyle::SOLID));
    }
}
