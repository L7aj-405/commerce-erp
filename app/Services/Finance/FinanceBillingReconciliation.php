<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Models\Organization;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * UX-21 — the authoritative HT / TVA / TTC billing reconciliation of a month.
 *
 * Definitions (all values are the STORED, issued-document amounts; nothing is derived from an assumed tax rate):
 *  - Gross invoicing  = current effective invoices (status issued, Test Mode excluded) dated in the month, on `invoice_date`.
 *  - Credit notes     = issued credit notes dated in the month, on `credit_note_date`. A commercial return without an issued credit note,
 *                       an executed refund or a payment is NOT part of this reconciliation.
 *  - Net invoicing    = gross − credit notes, line by line of the table below.
 *  - HT               = subtotal_excl_tax − discount_total (HT after discount), the same presentation rule as the invoice register.
 *  - TVA / TTC        = tax_total / total_incl_tax of the document.
 *  - `gap`            = TTC − TVA − HT. It is zero when the document is internally consistent; a non-zero value is reported, never hidden.
 *  - By rate          = the document LINES grouped by their snapshotted `tax_rate` (taxable_amount, tax_amount, total_incl_tax); `lines_gap`
 *                       is document total − sum of lines, so any document-level rounding or discount outside the lines stays visible.
 * Same period and store semantics as FinanceMonthlyReportService::facturationTotal / creditNotesTotal (they must always agree on TTC).
 */
class FinanceBillingReconciliation
{
    /**
     * @return array{
     *   gross: array<string, string|int>, credit_notes: array<string, string|int>, net: array<string, string>,
     *   by_rate: list<array<string, string>>, lines_gap: array<string, string>, lines_gap_sides: array<string, array<string, string>>
     * }
     */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store, ?string $currency = null): array
    {
        $gross = $this->totals($this->documents('invoices', 'invoice_date', $organization, $period, $store)->where('invoices.status', InvoiceStatus::Issued->value)
            ->when($currency, fn ($q) => $q->where('invoices.currency_code', $currency)));
        $credit = $this->totals($this->documents('credit_notes', 'credit_note_date', $organization, $period, $store)->where('credit_notes.status', 'issued')
            ->when($currency, fn ($q) => $q->where('credit_notes.currency_code', $currency)));

        $net = [
            'ht' => Decimal::subtract($gross['ht'], $credit['ht']),
            'tva' => Decimal::subtract($gross['tva'], $credit['tva']),
            'ttc' => Decimal::subtract($gross['ttc'], $credit['ttc']),
            'discount' => Decimal::subtract($gross['discount'], $credit['discount']),
        ];
        $net['gap'] = Decimal::subtract(Decimal::subtract($net['ttc'], $net['tva']), $net['ht']);

        $rates = [];
        $lines = [
            'gross' => DB::table('invoice_lines as l')->join('invoices', 'invoices.id', '=', 'l.invoice_id')
                ->whereNull('invoices.sandbox_id')->where('invoices.status', InvoiceStatus::Issued->value)
                ->where('invoices.organization_id', $organization->getKey())->when($store, fn ($q) => $q->where('invoices.store_id', $store->getKey()))
                ->where('invoices.invoice_date', '>=', $period->start->toDateString())->where('invoices.invoice_date', '<', $period->end->copy()->addDay()->toDateString()),
            'credit' => DB::table('credit_note_lines as l')->join('credit_notes', 'credit_notes.id', '=', 'l.credit_note_id')
                ->whereNull('credit_notes.sandbox_id')->where('credit_notes.status', 'issued')
                ->where('credit_notes.organization_id', $organization->getKey())->when($store, fn ($q) => $q->where('credit_notes.store_id', $store->getKey()))
                ->where('credit_notes.credit_note_date', '>=', $period->start->toDateString())->where('credit_notes.credit_note_date', '<', $period->end->copy()->addDay()->toDateString()),
        ];
        foreach ($lines as $side => $query) {
            $table = $side === 'gross' ? 'invoices' : 'credit_notes';
            $rows = $query->when($currency, fn ($q) => $q->where("{$table}.currency_code", $currency))->groupBy('l.tax_rate')->selectRaw('l.tax_rate as rate, SUM(l.taxable_amount) as ht, SUM(l.tax_amount) as tva, SUM(l.total_incl_tax) as ttc')->get();
            foreach ($rows as $row) {
                $key = Decimal::normalize((string) $row->rate);
                $rates[$key] ??= ['rate' => $key, 'gross_ht' => '0.0000', 'gross_tva' => '0.0000', 'gross_ttc' => '0.0000', 'credit_ht' => '0.0000', 'credit_tva' => '0.0000', 'credit_ttc' => '0.0000'];
                $prefix = $side === 'gross' ? 'gross' : 'credit';
                $rates[$key]["{$prefix}_ht"] = Decimal::normalize((string) $row->ht);
                $rates[$key]["{$prefix}_tva"] = Decimal::normalize((string) $row->tva);
                $rates[$key]["{$prefix}_ttc"] = Decimal::normalize((string) $row->ttc);
            }
        }
        ksort($rates, SORT_NUMERIC);
        $byRate = array_values(array_map(fn (array $r) => $r + [
            'net_ht' => Decimal::subtract($r['gross_ht'], $r['credit_ht']),
            'net_tva' => Decimal::subtract($r['gross_tva'], $r['credit_tva']),
            'net_ttc' => Decimal::subtract($r['gross_ttc'], $r['credit_ttc']),
        ], $rates));

        $sum = fn (string $field) => array_reduce($byRate, fn (string $carry, array $r) => Decimal::add($carry, $r[$field]), '0.0000');

        // Per side, so a gross gap and an opposite credit-note gap can never cancel inside the net figure.
        $sideGap = fn (array $totals, string $prefix) => [
            'ht' => Decimal::subtract($totals['ht'], $sum("{$prefix}_ht")),
            'tva' => Decimal::subtract($totals['tva'], $sum("{$prefix}_tva")),
            'ttc' => Decimal::subtract($totals['ttc'], $sum("{$prefix}_ttc")),
        ];

        return [
            'gross' => $gross,
            'credit_notes' => $credit,
            'net' => $net,
            'by_rate' => $byRate,
            // Document totals minus the sum of their lines, per measure (net of credit notes). Non-zero = rounding / discount held outside the lines.
            'lines_gap_sides' => ['gross' => $sideGap($gross, 'gross'), 'credit_notes' => $sideGap($credit, 'credit')],
            'lines_gap' => [
                'ht' => Decimal::subtract($net['ht'], $sum('net_ht')),
                'tva' => Decimal::subtract($net['tva'], $sum('net_tva')),
                'ttc' => Decimal::subtract($net['ttc'], $sum('net_ttc')),
            ],
        ];
    }

    /**
     * UX-R11: the reconciliation shown by the invoicing page. One currency keeps the historical shape (plus `currency`);
     * several currencies give `by_currency`, one complete reconciliation each.
     *
     * @return array<string, mixed>
     */
    public function forPage(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $reports = $this->buildByCurrency($organization, $period, $store);

        return count($reports) === 1 ? $reports[0] : ['by_currency' => $reports];
    }

    /**
     * One reconciliation per document currency of the month (HT / TVA / TTC of different currencies are never added).
     *
     * @return list<array<string, mixed>>
     */
    public function buildByCurrency(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $reports = [];
        foreach (CurrencyTotals::of($organization, ['invoices', 'credit_notes']) as $currency) {
            $reports[$currency] = ['currency' => $currency] + $this->build($organization, $period, $store, $currency);
        }
        $busy = array_filter($reports, fn (array $r) => $r['gross']['count'] + $r['credit_notes']['count'] > 0);

        return array_values($busy ?: array_slice($reports, 0, 1, true));
    }

    /** @return Builder the issued-document base of the period (production only, same date and store rules as the monthly report) */
    private function documents(string $table, string $dateColumn, Organization $organization, FinancePeriod $period, ?Store $store): Builder
    {
        return DB::table($table)
            ->where("{$table}.organization_id", $organization->getKey())
            ->when($store, fn ($q) => $q->where("{$table}.store_id", $store->getKey()))
            ->whereNull("{$table}.sandbox_id")
            ->where("{$table}.{$dateColumn}", '>=', $period->start->toDateString())
            ->where("{$table}.{$dateColumn}", '<', $period->end->copy()->addDay()->toDateString());
    }

    /** @return array{count: int, subtotal: string, discount: string, ht: string, tva: string, ttc: string, gap: string} */
    private function totals(Builder $query): array
    {
        $row = $query->selectRaw('COUNT(*) as n, COALESCE(SUM(subtotal_excl_tax),0) as subtotal, COALESCE(SUM(discount_total),0) as discount, COALESCE(SUM(tax_total),0) as tva, COALESCE(SUM(total_incl_tax),0) as ttc')->first();
        $subtotal = Decimal::normalize((string) $row->subtotal);
        $discount = Decimal::normalize((string) $row->discount);
        $ht = Decimal::subtract($subtotal, $discount);
        $tva = Decimal::normalize((string) $row->tva);
        $ttc = Decimal::normalize((string) $row->ttc);

        return [
            'count' => (int) $row->n,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'ht' => $ht,
            'tva' => $tva,
            'ttc' => $ttc,
            'gap' => Decimal::subtract(Decimal::subtract($ttc, $tva), $ht),
        ];
    }
}
