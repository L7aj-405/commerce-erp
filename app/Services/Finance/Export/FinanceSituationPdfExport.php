<?php

namespace App\Services\Finance\Export;

use App\Contracts\PdfGenerator;
use App\Models\Organization;
use App\Models\Store;
use App\Services\DocumentValueFormatter;
use App\Services\Finance\CurrencyTotals;
use App\Services\Finance\FinanceInvoiceReadModel;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Multi-month Situation mensuelle PDF, reusing the existing PdfGenerator /
 * Dompdf pipeline unchanged — no FPDI or other PDF-merge dependency. One
 * complete HTML document is built (one `<section class="section">` per
 * requested month, each with `page-break-before: always` except the first),
 * then rendered in a single Dompdf pass. A long month naturally spans
 * several physical pages; the next month's `page-break-before` still forces
 * it to start on a fresh page regardless.
 */
class FinanceSituationPdfExport
{
    public function __construct(
        private readonly PdfGenerator $pdf,
        private readonly FinanceMonthlyReportService $report,
        private readonly FinanceInvoiceReadModel $invoices,
        private readonly DocumentValueFormatter $format,
    ) {}

    /**
     * @param  list<FinancePeriod>  $periods
     * @return array{bytes: string, filename: string, mime: string}
     */
    public function build(Organization $organization, array $periods, ?Store $store): array
    {
        // One section per month AND currency; a platform-currency-only organization gets exactly one per month.
        $sections = array_merge(...array_map(fn (FinancePeriod $period) => $this->sections($organization, $period, $store), $periods));

        $html = view('finance.situation-pdf', [
            'organizationName' => $organization->name,
            'storeName' => $store?->name,
            'generatedAt' => now()->format('d/m/Y H:i'),
            'sections' => $sections,
        ])->render();

        $bytes = $this->pdf->generate($html, ['pageNumbers' => true]);

        $monthsLabel = count($periods) === 1 ? $periods[0]->month : $periods[0]->month.'_a_'.end($periods)->month;

        return [
            'bytes' => $bytes,
            'filename' => "Situation-mensuelle-{$monthsLabel}.pdf",
            'mime' => 'application/pdf',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function sections(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $situation = $this->report->situation($organization, $period, $store);
        $invoices = $this->invoices->issuedInMonth($organization, $period, $store);
        $currencyOf = $invoices->pluck('currency_code', 'id');
        $enriched = $this->invoices->withPaymentSummaries($invoices, $period->end);
        $single = $situation['currencies'] === [CurrencyTotals::platformCurrency()];
        $sections = [];
        foreach ($situation['by_currency'] as $currency => $figures) {
            $sections[] = $this->section($single ? $period->label() : $period->label().' — '.$currency, $figures,
                $enriched->filter(fn (array $row) => $single || ($currencyOf[$row['id']] ?? null) === $currency)->values());
        }

        return $sections;
    }

    /** @return array<string, mixed> */
    private function section(string $label, array $situation, Collection $enriched): array
    {
        return [
            'label' => $label,
            'ventes' => $this->format->money($situation['ventes']),
            'ventes_nettes' => $this->format->money($situation['ventes_nettes']),
            'facturation' => $this->format->money($situation['facturation']),
            'facturation_brute' => $this->format->money($situation['facturation_brute']),
            'avoirs' => $this->format->money($situation['avoirs']),
            'encaissements' => $this->format->money($situation['encaissements']),
            'remboursements' => $this->format->money($situation['remboursements']),
            'net_encaisse' => $this->format->money($situation['net_encaisse']),
            'creances_debut' => $this->format->money($situation['creances_debut']),
            'creances_fin' => $this->format->money($situation['creances_fin']),
            'obligations_remboursement' => $this->format->money($situation['obligations_remboursement']),
            'obligations_remboursement_arrondis' => Decimal::compare((string) ($situation['obligations_remboursement_arrondis'] ?? '0'), '0') !== 0
                ? $this->format->money($situation['obligations_remboursement_arrondis']) : null,
            'position_nette_debut' => $this->format->money($situation['position_nette_debut']),
            'position_nette_fin' => $this->format->money($situation['position_nette_fin']),
            'has_variance' => Decimal::compare($situation['customer_position']['variance'], '0.0000') !== 0,
            'variance' => $this->format->money($situation['customer_position']['variance']),
            'invoices' => $enriched->map(fn (array $row) => [
                'invoice_number' => $row['invoice_number'],
                'invoice_date' => $row['invoice_date'],
                'customer' => trim(($row['customer_company'] ?: $row['customer_name']) ?: '') ?: '—',
                'total_incl_tax' => $this->format->money($row['total_incl_tax']),
                'status_label' => match ($row['status']) {
                    'paid' => 'Soldée',
                    'partial' => 'Partiellement payée',
                    default => 'Impayée',
                },
            ])->all(),
        ];
    }
}
