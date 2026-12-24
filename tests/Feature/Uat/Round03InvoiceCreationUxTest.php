<?php

namespace Tests\Feature\Uat;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-03 FIX-08: invoice creation UX. The order page words the timing refusal from data, says what refuses a partial
 * invoice before it is submitted, and a repeated submit never creates a second draft.
 */
class Round03InvoiceCreationUxTest extends CommercialFlowTestCase
{
    private function afterCompleteDelivery(): void
    {
        DB::table('customer_financial_terms')->updateOrInsert(
            ['organization_id' => $this->organization->id, 'customer_id' => $this->customer->id],
            ['invoice_timing' => 'after_complete_delivery', 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function test_the_timing_refusal_reaches_the_order_page_as_translatable_data(): void
    {
        $this->afterCompleteDelivery();
        $order = $this->order('10');
        $this->actingAs($this->owner);

        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoiceBlockedDetail.code', 'after_complete_delivery')
            ->where('invoiceBlockedDetail.source', 'customer')
            ->where('partialInvoiceBlocked.detail.code', 'after_complete_delivery')
            ->whereNot('invoiceBlockedReason', null));
    }

    public function test_a_partial_invoice_announced_as_blocked_is_refused_with_the_order_error(): void
    {
        $this->afterCompleteDelivery();
        $this->actingAs($this->owner);
        $this->put('/settings/commercial-policies/section/invoicing_modes', ['partial_invoices' => '1', 'consolidated_invoices' => '0', 'reason' => 'UAT FIX-08'])
            ->assertSessionHasNoErrors();
        $order = $this->order('10');
        $this->ship($order, '4');
        $this->actingAs($this->owner);
        $line = $order->lines()->first();

        $this->get("/sales/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page
            ->where('partialInvoiceBlocked.detail.code', 'after_complete_delivery'));
        $this->from("/sales/orders/{$order->id}")
            ->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '4']]])
            ->assertSessionHasErrors('order');
        $this->assertSame(0, Invoice::query()->where('sales_order_id', $order->id)->count());
    }

    public function test_nothing_is_announced_as_blocked_under_the_default_timing(): void
    {
        $order = $this->order('10');
        $this->actingAs($this->owner);

        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoiceBlockedReason', null)->where('invoiceBlockedDetail', null)->where('partialInvoiceBlocked', null));
    }

    public function test_a_repeated_creation_keeps_one_draft_and_reports_the_order_error(): void
    {
        $order = $this->order('10');
        $this->actingAs($this->owner);

        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $this->from("/sales/orders/{$order->id}")->post("/sales/orders/{$order->id}/invoices")
            ->assertRedirect("/sales/orders/{$order->id}")->assertSessionHasErrors('order');

        $this->assertSame(1, Invoice::query()->where('sales_order_id', $order->id)->count());
    }
}
