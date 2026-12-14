<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Services\Policies\CommercialPolicyResolver;
use App\Services\Returns\ReturnConditionStock;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommercialFlowTestCase;

/** CP-03..06 Policy Center: organization switches, customer overrides, effective resolution and the HTTP entry points. */
class PolicyCenterIntegrationTest extends CommercialFlowTestCase
{
    public function test_organization_sections_save_resolve_and_reject_incompatible_combinations(): void
    {
        $this->actingAs($this->owner);
        $this->put('/settings/commercial-policies/section/invoicing_modes', ['partial_invoices' => '0', 'consolidated_invoices' => '1', 'reason' => 'Essai incohérent'])
            ->assertSessionHasErrors('invoicing_modes');
        $this->assertNull(data_get($this->organization->fresh()->settings, 'commercial_policies.invoicing_modes'), 'refused configuration is not saved');

        $this->put('/settings/commercial-policies/section/invoicing_modes', ['partial_invoices' => '1', 'consolidated_invoices' => '1', 'reason' => 'Facturation par BL'])
            ->assertSessionHasNoErrors();
        $this->put('/settings/commercial-policies/section/delivery', ['partial_delivery_notes' => '1', 'reason' => 'Livraisons échelonnées'])
            ->assertSessionHasNoErrors();
        $this->put('/settings/commercial-policies/section/unknown', ['reason' => 'Section inexistante'])->assertNotFound();

        $resolver = app(CommercialPolicyResolver::class);
        $modes = $resolver->invoicingModes($this->organization->fresh(), $this->customer);
        $this->assertSame([true, true, 'organization'], [$modes['partial'], $modes['consolidated'], $modes['source']]);
        $described = $resolver->describe($this->organization->fresh());
        $this->assertTrue($described['invoicing_modes']['consolidated_invoices']['value']);
        $this->assertSame('organization', $described['delivery']['partial_delivery_notes']['source']);

        // Customer override wins over the organization: this customer is billed in full only.
        $this->enablePartialInvoicing(false);
        $modes = $resolver->invoicingModes($this->organization->fresh(), $this->customer->fresh());
        $this->assertSame([false, 'customer'], [$modes['partial'], $modes['source']]);

        $this->get('/settings/commercial-policies')->assertOk()->assertInertia(fn ($page) => $page
            ->where('policies.invoicing_modes.partial_invoices.value', true)->where('policies.delivery.partial_delivery_notes.value', true));
    }

    public function test_user_without_billing_permission_cannot_change_a_section(): void
    {
        $intruder = User::factory()->create();
        $intruder->forceFill(['active_organization_id' => $this->organization->id])->save();
        $status = $this->actingAs($intruder)->put('/settings/commercial-policies/section/invoicing_modes', ['partial_invoices' => '1', 'reason' => 'Tentative externe'])->status();
        $this->assertContains($status, [403, 409], 'a non-member is refused (tenant guard or permission)');
        $this->assertNull(data_get($this->organization->fresh()->settings, 'commercial_policies.invoicing_modes'));
    }

    public function test_partial_invoice_is_refused_over_http_without_the_policy_and_created_with_it(): void
    {
        $this->enablePartialDeliveries();
        $order = $this->order('10');
        $this->ship($order, '4');
        $line = $order->lines()->first();
        $this->actingAs($this->owner);

        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('documents.invoicingModes.partial', false)->where('documents.invoiceQuantities.0.available', '4.0000'));
        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '4']]])
            ->assertSessionHasErrors('order');
        $this->assertSame(0, Invoice::query()->where('sales_order_id', $order->id)->count());

        $this->enablePartialInvoicing();
        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '5']]])
            ->assertSessionHasErrors('lines');
        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '4']]])
            ->assertRedirect();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->sole();
        $this->assertSame([Invoice::SCOPE_PARTIAL, '4000.0000'], [$invoice->scope, $invoice->total_incl_tax]);
    }

    public function test_consolidated_invoice_page_and_store_bill_notes_of_several_orders_once(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $first = $this->order('4');
        $this->ship($first, '4');
        $note1 = $this->deliveryNote($first);
        $second = $this->order('6');
        $this->ship($second, '6');
        $note2 = $this->deliveryNote($second);
        $this->actingAs($this->owner);

        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertOk()->assertInertia(fn ($page) => $page
            ->component('Documents/ConsolidatedInvoice')->where('modes.consolidated', true)->has('notes', 2));
        $this->post("/customers/{$this->customer->id}/consolidated-invoice", ['delivery_note_ids' => [$note1->id, $note2->id]])->assertRedirect();
        $invoice = Invoice::query()->where('scope', Invoice::SCOPE_CONSOLIDATED)->sole();
        $this->assertSame('10000.0000', $invoice->total_incl_tax);
        $this->assertSame([$first->id, $second->id], DB::table('invoice_line_sources')->where('invoice_id', $invoice->id)->distinct()->orderBy('sales_order_id')->pluck('sales_order_id')->map(fn ($id) => (int) $id)->all());

        // Notes already billed are no longer offered, and billing them again is refused.
        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertInertia(fn ($page) => $page->has('notes', 0));
        $this->post("/customers/{$this->customer->id}/consolidated-invoice", ['delivery_note_ids' => [$note1->id]])->assertSessionHasErrors();
        $this->assertSame(1, Invoice::query()->where('scope', Invoice::SCOPE_CONSOLIDATED)->count());

        // A note of another customer cannot be smuggled into this customer's invoice.
        $other = $this->createCustomer($this->organization, 'Autre client SARL', ['type' => 'company', 'company_name' => 'Autre client SARL']);
        $this->post("/customers/{$other->id}/consolidated-invoice", ['delivery_note_ids' => [$note2->id]])->assertSessionHasErrors();
    }

    public function test_invoice_page_shows_its_own_position_and_manual_settlement_goes_through_the_ledger(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $order = $this->order('10');
        $this->ship($order, '4');
        $invoice1 = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]]);
        $advance = $this->receipt('3000.0000');
        $this->actingAs($this->owner);

        $this->get("/invoices/{$invoice1->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('sourced.scope', Invoice::SCOPE_PARTIAL)->where('sourced.position.outstanding', '4000.0000')
            ->where('sourced.canSettle', true)->where('sourced.payments.0.id', $advance->id));
        $this->post("/invoices/{$invoice1->id}/settlements", ['payment_id' => $advance->id, 'amount' => '5000'])->assertSessionHasErrors('amount');
        $this->post("/invoices/{$invoice1->id}/settlements", ['payment_id' => $advance->id, 'amount' => '3000', 'reason' => 'Acompte'])->assertSessionHasNoErrors();
        $this->assertSame('1000.0000', app(InvoiceSettlementLedger::class)->invoicePosition($invoice1->fresh())['outstanding']);
    }

    public function test_return_form_offers_invoices_and_quarantine_inspection_releases_through_http(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
        $order = $this->order('10');
        $this->ship($order, '10');
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order)->id]]);
        $this->actingAs($this->owner);

        $this->get("/sales/orders/{$order->id}/returns/create")->assertOk()->assertInertia(fn ($page) => $page
            ->where('lines.0.invoice_candidates.0.invoice_id', $invoice->id));

        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
            'sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '3', 'invoice_id' => $invoice->id, 'disposition' => 'quarantine',
        ]], 'Emballage abîmé', 'restock', (string) Str::uuid());
        $return = app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return)->fresh(['lines']);
        $line = $return->lines->first();
        $before = $this->onHand();

        $this->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where("conditions.{$line->id}.held", '3.0000')->where("conditions.{$line->id}.condition", 'quarantine')->where('canInspect', true));
        $inspect = fn (array $data) => $this->post("/sales/returns/{$return->id}/lines/{$line->id}/inspect", $data + ['write_off' => '0', 'reason' => 'Contrôle qualité', 'operation_key' => 'op-1']);
        $inspect(['release' => '5'])->assertSessionHasErrors();
        // UAT-FIX-01 T24: restocking 2 of 3 keeps the third in quarantine (it used to be written off silently).
        $inspect(['release' => '2'])->assertSessionHasNoErrors();
        $this->assertSame(InventoryQuantity::add($before, '2'), $this->onHand(), '2 released to sellable stock');
        $this->assertSame('1.0000', app(ReturnConditionStock::class)->held($line), '1 still in quarantine, never written off implicitly');
        $inspect(['release' => '2'])->assertSessionHasNoErrors();
        $this->assertSame(InventoryQuantity::add($before, '2'), $this->onHand(), 'a replay (same operation key) changes nothing');
    }

    public function test_source_report_is_read_only_and_flags_an_unsourced_invoice_line(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $order = $this->order('10');
        $this->ship($order, '4');
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]]);
        $this->artisan('invoices:source-report')->expectsOutputToContain('No invoice source')->assertSuccessful();

        $line = $invoice->lines->first();
        DB::table('invoice_line_sources')->where('invoice_line_id', $line->id)->delete();
        $before = DB::table('invoice_line_sources')->count();
        $this->artisan('invoices:source-report', ['--organization' => $this->organization->id])->expectsOutputToContain('unsourced_invoice_line')->assertSuccessful();
        $this->assertSame($before, DB::table('invoice_line_sources')->count(), 'nothing repaired');
    }
}
