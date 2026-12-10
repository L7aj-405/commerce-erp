<?php

namespace Tests\Feature\Sales\Remediation;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\DocumentSnapshotVerifier;
use App\Services\Finance\FinanceReconciliationService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ReturnFlowTestCase;

/** FC-03.3-R2 / R01: after a received return the invoice bills what the customer keeps, once. */
class RetainedInvoiceTest extends ReturnFlowTestCase
{
    private function assertInvoice(Invoice $invoice, string $ht, string $vat, string $ttc, array $quantities): void
    {
        $this->assertSame([$ht, $vat, $ttc], [$invoice->subtotal_excl_tax, $invoice->tax_total, $invoice->total_incl_tax]);
        $this->assertSame($quantities, $invoice->lines()->pluck('quantity')->all());
        app(DocumentSnapshotVerifier::class)->verifyInvoice($invoice->fresh());
    }

    /** @return list<string> receivable, unbilled, to collect, refund owed */
    private function figures($order): array
    {
        $s = $this->snapshot($order);

        return [$s['receivable'], $s['unbilled'], $s['to_collect'], $s['refund_due']];
    }

    public function test_a_partial_return_before_invoicing_bills_the_retained_quantity(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $this->received($order, '4');
        $this->assertSame(['0.0000', '0.0000', '0.0000', '4800.0000'], $this->figures($order));

        $invoice = $this->issue($this->draft($order));

        $this->assertInvoice($invoice, '6000.0000', '1200.0000', '7200.0000', ['6.0000']);
        $this->assertSame(0, CreditNote::query()->count(), 'the invoice already excludes the return');
        $this->assertSame(['12000.0000', '10.0000'], [$order->fresh()->total_incl_tax, $order->lines()->first()->quantity], 'order history intact');
        $this->assertSame(['0.0000', '0.0000', '0.0000', '4800.0000'], $this->figures($order));
        $this->assertSame('pass', app(FinanceReconciliationService::class)->r1ReceivablesEqualExposure($this->org->fresh())['status']);
        $this->draftHttp($order)->assertSessionHasErrors('order');
        $this->assertSame(1, Invoice::query()->count(), 'no duplicate coverage');
    }

    public function test_unpaid_returned_goods_reduce_the_balance_without_any_refund(): void
    {
        $order = $this->deliveredOrder();
        $this->received($order, '4');

        $this->issue($this->draft($order));

        $this->assertSame(['7200.0000', '0.0000', '7200.0000', '0.0000'], $this->figures($order));
        $this->assertSame(0, DB::table('payment_refunds')->count());
    }

    public function test_a_pending_then_completed_refund_stays_visible_then_settles(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $return = $this->received($order, '4');
        $this->issue($this->draft($order));

        $this->refundAs($return, '1800')->assertSessionHasNoErrors();
        $this->assertSame(['0.0000', '0.0000', '0.0000', '3000.0000'], $this->figures($order));
        $this->refundAs($return, '3000')->assertSessionHasNoErrors();
        $this->assertSame(['0.0000', '0.0000', '0.0000', '0.0000'], $this->figures($order));
    }

    public function test_a_full_return_leaves_nothing_to_invoice_and_keeps_the_refund_visible(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $this->received($order, '10');
        $writes = $this->writeFootprint();

        $this->draftHttp($order)->assertSessionHasErrors(['order' => __('invoices.nothing_to_invoice')]);

        $this->assertSame($writes, $this->writeFootprint());
        $this->assertSame(['0.0000', '0.0000', '0.0000', '12000.0000'], $this->figures($order));
    }

    public function test_a_later_return_is_credited_once_against_the_net_invoice(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $this->received($order, '4');
        $invoice = $this->issue($this->draft($order));

        $this->received($order, '1');

        $this->assertSame('1200.0000', CreditNote::query()->where('status', 'issued')->sole()->total_incl_tax);
        $this->assertSame(['0.0000', '0.0000', '0.0000', '6000.0000'], $this->figures($order));
        $this->assertInvoice($invoice->fresh(), '6000.0000', '1200.0000', '7200.0000', ['6.0000']);
        $this->draftHttp($order)->assertSessionHasErrors('order');
    }

    public function test_a_draft_made_before_a_reception_is_cancelled_and_cannot_be_issued(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $return = $this->openReturn($order, '4');
        $stale = $this->draft($order);

        $this->receiveAs($return)->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $stale->fresh()->status->value);
        $this->issueHttp($stale)->assertSessionHasErrors();
        $this->assertSame(0, DB::table('invoice_families')->whereNotNull('canonical_invoice_number')->count());
        $this->assertInvoice($this->issue($this->draft($order)), '6000.0000', '1200.0000', '7200.0000', ['6.0000']);
    }

    public function test_a_stale_draft_left_in_place_is_refused_at_issuance(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $return = $this->openReturn($order, '4');
        $stale = $this->draft($order);
        $this->receiveAs($return);
        DB::table('invoices')->where('id', $stale->id)->update(['status' => 'draft']);

        $this->issueHttp($stale)->assertSessionHasErrors(['invoice' => __('invoices.draft_outdated_by_return')]);
    }

    public function test_discounts_and_rounding_reconcile_to_the_stored_return_amounts(): void
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->company, ['sale_date' => '2026-11-30']);
        $percent = $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse,
            ['quantity' => '3', 'discount_type' => 'percentage', 'discount_value' => '7.5000']);
        $fixed = $this->addCustomLine($this->owner, $order, ['description' => 'Pose', 'quantity' => '3', 'unit_price_excl_tax' => '100.0000',
            'tax_rate_id' => $this->vatRateId, 'discount_type' => 'fixed', 'discount_value' => '10.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $this->fulfillAll($order);
        $first = $this->received($order, '1', $percent->id);
        $second = $this->received($order, '1', $fixed->id);

        $invoice = $this->issue($this->draft($order));

        $this->assertSame(bcsub(bcsub($order->total_incl_tax, $first->total_incl_tax, 4), $second->total_incl_tax, 4), $invoice->total_incl_tax);
        $this->assertSame(bcsub(bcsub($order->tax_total, $first->tax_total, 4), $second->tax_total, 4), $invoice->tax_total);
        $this->assertSame(['2.0000', '2.0000'], $invoice->lines()->pluck('quantity')->all());
        app(DocumentSnapshotVerifier::class)->verifyInvoice($invoice->fresh());
        $this->assertSame($invoice->total_incl_tax, $this->figures($order)[0]);
    }

    public function test_a_replacement_version_keeps_netting_and_waits_for_pending_credit_notes(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $this->received($order, '4');
        $first = $this->issue($this->draft($order));
        $finance = $this->member(['sales_returns.view', 'sales_returns.receive']);
        $later = $this->openReturn($order, '1');
        $this->receiveAs($later, $finance)->assertSessionHasNoErrors();

        $this->web()->actingAs($this->owner)->post(route('sales.orders.invoices.store', $order))
            ->assertSessionHasErrors(['order' => __('invoices.return_awaiting_credit')]);
        $this->processAs($later)->assertSessionHasNoErrors();

        $this->draftHttp($order)->assertSessionHasErrors('order');
        $this->assertSame(['6.0000'], $first->fresh()->lines()->pluck('quantity')->all());
        $this->assertSame(['0.0000', '0.0000', '0.0000', '6000.0000'], $this->figures($order));
    }
}
