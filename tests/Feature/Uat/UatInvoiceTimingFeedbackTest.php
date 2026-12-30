<?php

namespace Tests\Feature\Uat;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-02 (T09 evidence note): under "invoice after complete delivery", creating the invoice of an undelivered order "returned to
 * the order without a persistent explanatory message". CreateFullInvoiceFromSalesOrderAction refused it (timing policy), but the
 * order page's invoiceBlockedReason ignored that policy, so the button was offered and the refusal (key "order") never shown.
 */
class UatInvoiceTimingFeedbackTest extends CommercialFlowTestCase
{
    public function test_after_complete_delivery_the_order_page_explains_the_block_until_everything_is_delivered(): void
    {
        DB::table('customer_financial_terms')->updateOrInsert(
            ['organization_id' => $this->organization->id, 'customer_id' => $this->customer->id],
            ['invoice_timing' => 'after_complete_delivery', 'created_at' => now(), 'updated_at' => now()],
        );
        $order = $this->order('10');
        $this->actingAs($this->owner);

        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoiceBlockedReason', fn ($reason) => str_contains((string) $reason, 'livraison complète')));
        $this->from("/sales/orders/{$order->id}")->post("/sales/orders/{$order->id}/invoices")
            ->assertRedirect("/sales/orders/{$order->id}")->assertSessionHasErrors('order');
        $this->assertSame(0, Invoice::query()->where('sales_order_id', $order->id)->count());

        // Partly delivered: still blocked.
        $this->ship($order, '4');
        $this->actingAs($this->owner);
        $this->get("/sales/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page->whereNot('invoiceBlockedReason', null));

        // Fully delivered: the block disappears and the draft is created.
        $this->ship($order, '6');
        $this->actingAs($this->owner);
        $this->get("/sales/orders/{$order->id}")->assertInertia(fn (Assert $page) => $page->where('invoiceBlockedReason', null));
        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $this->assertSame(1, Invoice::query()->where('sales_order_id', $order->id)->count());
    }

    public function test_the_default_timing_never_blocks_an_undelivered_order(): void
    {
        $order = $this->order('10');
        $this->actingAs($this->owner);

        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('invoiceBlockedReason', null));
    }
}
