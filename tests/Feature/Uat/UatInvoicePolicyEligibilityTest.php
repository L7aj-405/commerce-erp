<?php

namespace Tests\Feature\Uat;

use App\Models\Customer;
use App\Models\Invoice;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-01 T05/T06/T07: organization default, 30 % deposit rule and customer override must drive invoice issuance on
 * every surface (order page, invoice page, issue action, sourced invoices), never a hard-coded "fully paid" rule.
 * Scenario of the UAT: a 10 000 MAD order of an individual customer, 3 000 MAD posted (= 30 %).
 */
class UatInvoicePolicyEligibilityTest extends CommercialFlowTestCase
{
    private Customer $individual;

    protected function setUp(): void
    {
        parent::setUp();
        $this->individual = $this->createCustomer($this->organization, 'Samira Alaoui', ['type' => 'individual', 'email' => 'samira@example.test',
            'phone' => '0661000000', 'billing_address' => '4 Rue Atlas, Rabat']);
        $this->actingAs($this->owner);
    }

    private function organizationDeposit(string $percent = '30'): void
    {
        $this->put('/settings/commercial-policies/invoicing', ['individual' => 'after_deposit', 'deposit_percent' => $percent, 'reason' => 'UAT T05/T06'])
            ->assertSessionHasNoErrors();
    }

    private function pay(Customer $customer, $order, string $amount): void
    {
        $previous = $this->customer;
        $this->customer = $customer;
        $this->receipt($amount, [[$order, $amount]]);
        $this->customer = $previous;
        $this->actingAs($this->owner);
    }

    private function draftAndIssue($order): Invoice
    {
        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->where('status', 'draft')->sole();
        $this->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn ($page) => $page->where('issuePolicyBlock', null));
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();

        return $invoice->fresh();
    }

    public function test_t05_t06_organization_deposit_default_allows_issuing_a_full_invoice_at_30_percent(): void
    {
        $this->organizationDeposit();
        $order = $this->order('10', $this->individual);
        $this->pay($this->individual, $order, '3000');

        $this->assertSame('issued', $this->draftAndIssue($order)->status->value, '3 000 of 10 000 = the 30 % deposit');
    }

    public function test_t06_below_the_deposit_issuance_is_refused_with_the_deposit_reason_not_full_payment(): void
    {
        $this->organizationDeposit();
        $order = $this->order('10', $this->individual);
        $this->pay($this->individual, $order, '2000');
        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->sole();

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn ($page) => $page->where('issuePolicyBlock', fn ($reason) => str_contains((string) $reason, '30.00 %')));
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasErrors('invoice');
        $this->assertSame('draft', $invoice->fresh()->status->value);
    }

    public function test_t07_customer_override_saved_from_the_finance_form_allows_issuing_at_the_deposit(): void
    {
        $this->post("/finance/clients/comptes/{$this->individual->id}/conditions", [
            'invoicing_policy' => 'after_deposit', 'min_deposit_percent' => '30', 'policy' => 'warn', 'financial_status' => 'normal',
        ])->assertSessionHasNoErrors();
        $order = $this->order('10', $this->individual);
        $this->pay($this->individual, $order, '3000');

        $this->assertSame('issued', $this->draftAndIssue($order)->status->value);
    }

    public function test_sourced_partial_invoice_follows_the_same_deposit_rule(): void
    {
        $this->organizationDeposit();
        $this->put('/settings/commercial-policies/section/invoicing_modes', ['partial_invoices' => '1', 'consolidated_invoices' => '1', 'reason' => 'UAT T15'])
            ->assertSessionHasNoErrors();
        $order = $this->order('10', $this->individual);
        $this->ship($order, '4');
        $this->pay($this->individual, $order, '3000');
        $line = $order->lines()->first();

        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '4']]])
            ->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->sole();
        $this->assertSame(Invoice::SCOPE_PARTIAL, $invoice->scope);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame('issued', $invoice->fresh()->status->value);
    }

    public function test_invoice_page_resolves_the_real_customer_category_not_the_anonymous_default(): void
    {
        // Company customers invoice before payment by platform default; the page used to drop customer_id and apply the
        // individual (full payment) rule to them.
        $order = $this->order('2');
        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->sole();

        $this->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn ($page) => $page->where('issuePolicyBlock', null));
    }

    public function test_order_page_states_the_policy_verdict_from_the_resolver(): void
    {
        $this->organizationDeposit();
        $order = $this->order('10', $this->individual);
        $this->pay($this->individual, $order, '2000');
        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('invoicePolicy.requirement', 'after_deposit')->where('invoicePolicy.deposit_percent', '30.00')
            ->where('invoicePolicy.issue_refusal', fn ($reason) => str_contains((string) $reason, '30.00 %')));

        $this->pay($this->individual, $order, '1000');
        $this->get("/sales/orders/{$order->id}")->assertInertia(fn ($page) => $page->where('invoicePolicy.issue_refusal', null));
    }

    public function test_unbilled_register_blocks_on_the_policy_not_on_the_balance(): void
    {
        $this->organizationDeposit();
        $below = $this->order('10', $this->individual);
        $this->pay($this->individual, $below, '2000');
        $reached = $this->order('10', $this->individual);
        $this->pay($this->individual, $reached, '3000');

        $this->get('/finance/facturation?section=unbilled&u_category=all&period=all')->assertOk()->assertInertia(fn ($page) => $page
            ->where("invoiceBlockers.{$below->id}", fn ($reason) => str_contains((string) $reason, '30.00 %'))
            ->missing("invoiceBlockers.{$reached->id}"));
    }

    /** UAT-FIX-01 T35: every screen gets the refusal as data (worded per language in the UI); the French sentence is unchanged. */
    public function test_t35_policy_refusals_reach_the_screens_as_translatable_data(): void
    {
        $this->organizationDeposit();
        $order = $this->order('10', $this->individual);
        $this->pay($this->individual, $order, '2000');
        $expected = ['code' => 'after_deposit', 'source' => 'organization', 'percent' => '30.00', 'required' => '3000.00', 'paid' => '2000.00', 'currency' => 'MAD'];
        $sentence = 'Un acompte minimum de 30.00 % (3000.00 MAD) doit être encaissé avant l’émission (règle de l’organisation). '
            .'Encaissé à ce jour : 2000.00 MAD. Les chèques et effets en portefeuille ne comptent qu’une fois compensés.';

        $this->get("/sales/orders/{$order->id}")->assertInertia(fn ($page) => $page
            ->where('invoicePolicy.issue_refusal_detail', $expected)->where('invoicePolicy.issue_refusal', $sentence));
        $this->get('/finance/facturation?section=unbilled&u_category=all&period=all')->assertInertia(fn ($page) => $page
            ->where("invoicePolicyBlockers.{$order->id}", $expected)->where("invoiceBlockers.{$order->id}", $sentence));
        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->sole();
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn ($page) => $page
            ->where('issuePolicyRefusal', $expected)->where('issuePolicyBlock', $sentence));
    }
}
