<?php

namespace Tests\Feature\Finance;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\FinanceBillingReconciliation;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Facades\DB;
use Tests\Support\InvoiceRegisterTestCase;

/**
 * UX-21 — the HT / TVA / TTC billing reconciliation reads STORED issued-document values (no rate inferred from TTC), handles several
 * VAT rates and discounts, nets issued credit notes, and agrees on TTC with the monthly report. Clock: 2026-11-30.
 */
class BillingReconciliationTest extends InvoiceRegisterTestCase
{
    private function taxedInvoice(string $number, array $lines, string $date = '2026-11-10'): Invoice
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-01']);
        foreach ($lines as [$price, $rateId, $discount]) {
            $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $price, 'tax_rate_id' => $rateId, 'discount_type' => $discount === null ? 'none' : 'fixed', 'discount_value' => $discount ?? '0.0000']);
        }
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order));

        return $this->alter($invoice, ['invoice_number' => $number, 'invoice_date' => $date, 'customer_name' => 'Nadia Client']);
    }

    private function build(string $month = '2026-11'): array
    {
        return app(FinanceBillingReconciliation::class)->build($this->org, FinancePeriod::fromMonth($month), null);
    }

    public function test_gross_credit_and_net_are_split_into_ht_tva_ttc_with_several_vat_rates_and_a_discount(): void
    {
        $vat20 = $this->createTaxRate($this->org, 'TVA 20', '20.0000');
        $vat10 = $this->createTaxRate($this->org, 'TVA 10', '10.0000');
        // 100 HT @20% + 50 HT @10%, then a 10.00 discount on a 200 HT @20% line.
        $this->taxedInvoice('FAC-2026-0001', [['100.0000', $vat20->id, null], ['50.0000', $vat10->id, null]]);
        $this->taxedInvoice('FAC-2026-0002', [['200.0000', $vat20->id, '10.0000']]);

        $r = $this->build();
        $stored = DB::table('invoices')->where('status', 'issued')->selectRaw('SUM(subtotal_excl_tax) s, SUM(discount_total) d, SUM(tax_total) t, SUM(total_incl_tax) g')->first();

        $this->assertSame(2, $r['gross']['count']);
        // Authoritative: the stored document values, not a recomputation from a rate.
        $this->assertSame(number_format((float) $stored->t, 4, '.', ''), $r['gross']['tva']);
        $this->assertSame(number_format((float) $stored->g, 4, '.', ''), $r['gross']['ttc']);
        $this->assertSame(number_format((float) $stored->s - (float) $stored->d, 4, '.', ''), $r['gross']['ht']);
        $this->assertSame('0.0000', $r['gross']['gap'], 'HT + TVA = TTC on every issued document');
        $this->assertSame('10.0000', $r['gross']['discount']);
        $this->assertSame(['10.0000', '20.0000'], array_column($r['by_rate'], 'rate'));
        $byRate = collect($r['by_rate'])->keyBy('rate');
        $this->assertSame('50.0000', $byRate['10.0000']['gross_ht']);
        $this->assertSame('5.0000', $byRate['10.0000']['gross_tva']);
        $this->assertSame('290.0000', $byRate['20.0000']['gross_ht'], '100 + (200 - 10 discount)');
        $this->assertSame('58.0000', $byRate['20.0000']['gross_tva']);
        $this->assertSame('0.0000', $r['lines_gap']['ttc']);
    }

    public function test_issued_credit_notes_are_netted_and_agree_with_the_monthly_report(): void
    {
        $invoice = $this->returnableInvoice('FAC-2026-0100');
        $this->creditUnits($invoice, '1.0000');
        $this->invoice(['invoice_number' => 'FAC-2026-0101'], '300.0000');

        $r = $this->build();
        $period = FinancePeriod::fromMonth('2026-11');
        $report = app(FinanceMonthlyReportService::class);

        $this->assertGreaterThan(0, $r['credit_notes']['count']);
        $this->assertSame($report->facturationTotal($this->org, $period, null), $r['gross']['ttc']);
        $this->assertSame($report->creditNotesTotal($this->org, $period, null), $r['credit_notes']['ttc']);
        $this->assertSame(bcsub($r['gross']['ttc'], $r['credit_notes']['ttc'], 4), $r['net']['ttc']);
        $this->assertSame(bcsub($r['gross']['tva'], $r['credit_notes']['tva'], 4), $r['net']['tva']);
        $this->assertSame(bcsub($r['gross']['ht'], $r['credit_notes']['ht'], 4), $r['net']['ht']);
        $this->assertSame('0.0000', $r['net']['gap']);
    }

    public function test_other_months_drafts_and_other_stores_never_leak_into_the_month(): void
    {
        $this->invoice(['invoice_number' => 'FAC-2026-0200', 'invoice_date' => '2026-11-30'], '100.0000');
        $this->invoice(['invoice_number' => 'FAC-2026-0201', 'invoice_date' => '2026-10-31'], '999.0000');
        $this->invoice(['invoice_number' => 'FAC-2026-0202', 'invoice_date' => '2026-12-01'], '888.0000');
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-01']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => '777.0000']);
        $this->createInvoice($this->owner, app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh()); // draft: not issued

        $this->assertSame('100.0000', $this->build('2026-11')['gross']['ttc'], 'month boundaries are inclusive of the 30th, exclusive of 31 Oct and 1 Dec');
        $this->assertSame('999.0000', $this->build('2026-10')['gross']['ttc']);
        $this->assertSame('0.0000', $this->build('2026-09')['gross']['ttc']);
    }

    public function test_the_page_exposes_the_reconciliation_and_the_legacy_summary_url_opens_it(): void
    {
        $this->invoice(['invoice_number' => 'FAC-2026-0300'], '250.0000');

        $props = $this->get('/finance/clients/facturation?month=2026-11&section=summary')->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['reconciliationOpen']);
        $this->assertSame('250.0000', $props['reconciliation']['net']['ttc']);
        $this->assertCount(1, $props['invoices']['data'], 'the legacy summary URL lands on the invoice register, not on a placeholder');

        $plain = $this->get('/finance/clients/facturation?month=2026-11')->assertOk()->viewData('page')['props'];
        $this->assertFalse($plain['reconciliationOpen']);
    }

    public function test_another_organization_sees_none_of_these_documents(): void
    {
        $this->invoice(['invoice_number' => 'FAC-2026-0400'], '500.0000');
        $other = $this->createOrganization(User::factory()->create(), 'Autre société');

        $r = app(FinanceBillingReconciliation::class)->build($other, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame(['0.0000', 0], [$r['gross']['ttc'], $r['gross']['count']]);
        $this->assertSame('500.0000', $this->build()['gross']['ttc']);
    }

    public function test_opposite_gross_and_credit_note_gaps_are_reported_per_side_and_never_cancel_in_the_net(): void
    {
        $invoice = $this->returnableInvoice('FAC-2026-0500');
        $this->creditUnits($invoice, '1.0000');
        // Corrupt both stored totals by the same +10 (HT and TVA untouched): each side is off by 10, the net looks fine.
        DB::table('invoices')->where('id', $invoice->id)->increment('total_incl_tax', 10);
        DB::table('credit_notes')->where('status', 'issued')->increment('total_incl_tax', 10);

        $r = $this->build();

        $this->assertSame('10.0000', $r['gross']['gap']);
        $this->assertSame('10.0000', $r['credit_notes']['gap']);
        $this->assertSame('0.0000', $r['net']['gap'], 'the net alone would hide both discrepancies');
        $this->assertSame('0.0000', $r['lines_gap']['ttc'], 'net lines gap cancels too');
        $this->assertSame('10.0000', $r['lines_gap_sides']['gross']['ttc']);
        $this->assertSame('10.0000', $r['lines_gap_sides']['credit_notes']['ttc']);
        $this->assertSame('0.0000', $r['lines_gap_sides']['gross']['ht']);
    }

    public function test_the_reconciliation_follows_the_selected_store_and_month_not_the_register_filters(): void
    {
        $other = $this->createStore($this->org, $this->owner, 'Boutique B');
        $this->invoice(['invoice_number' => 'FAC-2026-0600'], '100.0000');
        $this->invoice(['invoice_number' => 'FAC-2026-0601'], '40.0000', $other);

        $period = FinancePeriod::fromMonth('2026-11');
        $service = app(FinanceBillingReconciliation::class);
        $this->assertSame('140.0000', $service->build($this->org, $period, null)['gross']['ttc']);
        $this->assertSame('100.0000', $service->build($this->org, $period, $this->store)['gross']['ttc']);
        $this->assertSame('40.0000', $service->build($this->org, $period, $other)['gross']['ttc']);

        // Register search / settlement status narrow the register, never the reconciliation of the month.
        $props = $this->get('/finance/clients/facturation?month=2026-11&search=introuvable&status=paid')->assertOk()->viewData('page')['props'];
        $this->assertSame('140.0000', $props['reconciliation']['gross']['ttc']);
    }

    public function test_a_member_without_finance_view_cannot_read_the_reconciliation(): void
    {
        $this->invoice([], '100.0000');
        $this->actingAs($this->member(['sales_orders.view']))->get('/finance/clients/facturation?month=2026-11&section=summary')->assertForbidden();
        $this->assertInstanceOf(SalesOrder::class, SalesOrder::query()->first());
    }
}
