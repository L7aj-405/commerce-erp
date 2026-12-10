<?php

namespace Tests\Feature\Finance;

use Illuminate\Support\Facades\DB;
use Tests\Support\InvoiceRegisterTestCase;

/**
 * UX-21 — receipts and credit notes are tracked on the ORDER. The register must say so when an order carries several effective
 * invoices (billed complements), without changing any calculated amount. Clock: 2026-11-30.
 */
class InvoicePaymentScopeTest extends InvoiceRegisterTestCase
{
    public function test_orders_with_several_issued_invoices_are_flagged_and_amounts_are_unchanged(): void
    {
        $first = $this->invoice(['invoice_number' => 'FAC-2026-0700'], '300.0000');
        $single = $this->invoice(['invoice_number' => 'FAC-2026-0701'], '120.0000');
        $this->pay($first, '100.0000');

        $before = $this->get('/finance/clients/facturation?month=2026-11')->assertOk()->viewData('page')['props']['invoices']['data'];
        $beforeById = collect($before)->keyBy('id');

        // A billed complement: a second issued invoice on the same order.
        $copy = (array) DB::table('invoices')->where('id', $first->id)->first();
        unset($copy['id']);
        $copy['invoice_number'] = 'FAC-2026-0702';
        $copy['version'] = 2;
        $copy['total_incl_tax'] = '50.0000';
        DB::table('invoices')->insert($copy);

        $rows = collect($this->get('/finance/clients/facturation?month=2026-11')->assertOk()->viewData('page')['props']['invoices']['data'])->keyBy('invoice_number');

        $this->assertSame(2, $rows['FAC-2026-0700']['order_invoice_count']);
        $this->assertSame(2, $rows['FAC-2026-0702']['order_invoice_count']);
        $this->assertSame(1, $rows['FAC-2026-0701']['order_invoice_count']);
        // Presentation flag only: the original invoice keeps exactly its previous amounts and status.
        foreach (['paid_amount', 'outstanding', 'net_total_incl_tax', 'settlement_status'] as $field) {
            $this->assertSame($beforeById[$first->id][$field], $rows['FAC-2026-0700'][$field], $field);
            $this->assertSame($beforeById[$single->id][$field], $rows['FAC-2026-0701'][$field], $field);
        }
    }
}
