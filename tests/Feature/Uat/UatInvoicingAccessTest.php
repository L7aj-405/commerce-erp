<?php

namespace Tests\Feature\Uat;

use App\Models\Invoice;
use App\Services\Contacts\PartyIdentitySynchronizer;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-01 T15/T16: partial and consolidated invoicing (CP-04) must be reachable from the order, the customer and the
 * delivery note screens once the policy allows them; the creation itself stays the existing CP-04 routes and actions.
 */
class UatInvoicingAccessTest extends CommercialFlowTestCase
{
    private function enableModes(): void
    {
        $this->actingAs($this->owner)->put('/settings/commercial-policies/section/invoicing_modes', ['partial_invoices' => '1', 'consolidated_invoices' => '1', 'reason' => 'UAT T15/T16'])
            ->assertSessionHasNoErrors();
    }

    public function test_order_without_delivery_note_still_exposes_partial_invoicing_data(): void
    {
        $this->enableModes();
        $order = $this->order('10');
        $this->ship($order, '4'); // delivered through fulfillment, no delivery note: the old panel location was hidden

        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('documents.deliveryNotes', [])
            ->where('documents.invoicingModes.partial', true)->where('documents.invoicingModes.consolidated', true)
            ->where('documents.invoiceQuantities.0.available', '4.0000')
            ->where('can.createInvoice', true));
    }

    public function test_delivery_note_page_offers_invoicing_this_note_and_the_consolidated_invoice(): void
    {
        $this->enableDeliveries();
        $this->enableModes();
        $order = $this->order('10');
        $this->ship($order, '4');
        $note = $this->deliveryNote($order, '4');

        $this->get("/delivery-notes/{$note->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('invoicing.partial', true)->where('invoicing.consolidated', true)->where('invoicing.open', true)
            ->where('invoicing.can_create', true)->where('invoicing.order_id', $order->id)->where('invoicing.customer_id', $this->customer->id));

        // The button posts to the existing CP-04 route; once invoiced the note is no longer offered.
        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'delivery_notes', 'delivery_note_ids' => [$note->id]])->assertSessionHasNoErrors();
        $this->assertSame(Invoice::SCOPE_PARTIAL, Invoice::query()->where('sales_order_id', $order->id)->sole()->scope);
        $this->get("/delivery-notes/{$note->id}")->assertInertia(fn ($page) => $page->where('invoicing.open', false));
    }

    public function test_customer_screens_offer_the_consolidated_invoice_only_when_allowed(): void
    {
        $this->actingAs($this->owner);
        app(PartyIdentitySynchronizer::class)->syncFromLegacy($this->customer);
        $this->customer->refresh();
        $this->assertNotNull($this->customer->party_id);
        $this->get("/finance/clients/comptes/{$this->customer->id}")->assertOk()->assertInertia(fn ($page) => $page->where('can.consolidatedInvoice', false));
        $this->get("/contacts/parties/{$this->customer->party_id}")->assertOk()->assertInertia(fn ($page) => $page->missing('customer.links.consolidated_invoice'));

        $this->enableModes();
        $this->get("/finance/clients/comptes/{$this->customer->id}")->assertInertia(fn ($page) => $page->where('can.consolidatedInvoice', true));
        $this->get("/contacts/parties/{$this->customer->party_id}")->assertInertia(fn ($page) => $page
            ->where('customer.links.consolidated_invoice', "/customers/{$this->customer->id}/consolidated-invoice"));
        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertOk();
    }

    private function enableDeliveries(): void
    {
        $this->enablePartialDeliveries();
    }
}
