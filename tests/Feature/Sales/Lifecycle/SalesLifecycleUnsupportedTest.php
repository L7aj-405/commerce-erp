<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Models\DeliveryNote;
use App\Models\Invoice;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SalesLifecycleUatTestCase;

/**
 * FC-03.3-UAT group H: partial invoicing is UNSUPPORTED. The public interfaces are given partial instructions and the
 * current guards are pinned; no unsupported record is ever inserted directly.
 */
class SalesLifecycleUnsupportedTest extends SalesLifecycleUatTestCase
{
    public function test_h01_a_quantity_sent_to_invoice_creation_or_update_is_ignored_and_the_full_order_is_invoiced(): void
    {
        $order = $this->sale($this->company);
        $partial = ['lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '4']], 'quantity' => '4', 'total_incl_tax' => '4800'];

        $this->draftHttp($order, $partial)->assertSessionHasNoErrors();
        $draft = Invoice::query()->sole();
        $this->assertSame(['10.0000', '12000.0000'], [$this->money($draft->lines()->sole()->quantity), $this->money($draft->total_incl_tax)]);

        $this->web()->patch(route('invoices.update', $draft), $partial + ['invoice_date' => '2026-11-30']);
        $this->assertSame(['10.0000', '12000.0000'], [$this->money($draft->lines()->sole()->quantity), $this->money($draft->fresh()->total_incl_tax)]);

        $line = $draft->lines()->sole();
        $this->web()->patch(route('invoices.correction-lines.update', [$draft, $line]), ['quantity' => '4'])->assertForbidden();
        $this->web()->delete(route('invoices.correction-lines.destroy', [$draft, $line]))->assertForbidden();
        $this->assertSame($this->expected(), $this->snapshot($order));
    }

    public function test_h02_h03_a_second_invoice_for_the_same_order_is_refused_as_draft_and_after_issue(): void
    {
        $order = $this->sale($this->company);
        $draft = $this->draft($order);
        $this->draftHttp($order, ['quantity' => '6'])->assertSessionHasErrors('order');
        $this->issue($draft);
        $before = $this->writeFootprint();

        $this->draftHttp($order, ['quantity' => '6'])->assertSessionHasErrors('order');

        $this->assertSame($before, $this->writeFootprint());
        $this->assertSame($this->expected(issued: true), $this->snapshot($order));
    }

    public function test_h04_a_payment_is_allocated_to_the_order_and_cannot_target_an_invoice(): void
    {
        $order = $this->sale($this->company);
        $invoice = $this->issue($this->draft($order));
        $this->payHttp($order, '4800.0000', overrides: ['invoice_id' => $invoice->id])->assertSessionHasNoErrors();

        $this->assertFalse(Schema::hasColumn('payment_allocations', 'invoice_id'));
        $this->assertSame($this->expected('4800', issued: true), $this->snapshot($order));
    }

    public function test_h05_a_partial_delivery_note_is_not_available_through_the_full_document_workflow(): void
    {
        $order = $this->sale($this->individual);
        $payload = ['lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '4']], 'quantity' => '4'];

        $this->web()->post(route('sales.orders.delivery-notes.store', $order), $payload)->assertSessionHasNoErrors();
        $note = DeliveryNote::query()->sole();
        $this->assertSame('10.0000', $this->money($note->lines()->sole()->quantity));
        $before = $this->writeFootprint();
        $this->web()->post(route('sales.orders.delivery-notes.store', $order), $payload)->assertSessionHasErrors('order');
        $this->assertSame($before, $this->writeFootprint());
        $this->assertSame($this->expected(), $this->snapshot($order), 'a delivery note moves no stock');
    }
}
