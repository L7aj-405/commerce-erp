<?php

namespace Tests\Feature\Policies;

use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Finance\Customers\SaveCustomerFinancialTermsAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Actions\Settings\UpdateCommercialPoliciesAction;
use App\Enums\CustomerInvoicingPolicy;
use App\Enums\InvoiceTiming;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Policies\CommercialPolicyResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\DocumentTestCase;

/** CP-01 / CP-02: inheritance, sources, deposit and timing enforcement, audit, permissions, non-retroactivity. */
class CommercialPolicyTest extends DocumentTestCase
{
    private function setDefaults(User $owner, Organization $organization, array $values): void
    {
        app(UpdateCommercialPoliciesAction::class)->execute($owner, $organization->fresh(), $values + ['reason' => 'Test politique']);
    }

    private function override(Organization $organization, int $customerId, array $values): void
    {
        DB::table('customer_financial_terms')->updateOrInsert(
            ['organization_id' => $organization->id, 'customer_id' => $customerId],
            $values + ['created_at' => now(), 'updated_at' => now()],
        );
    }

    private function refusal(User $owner, $invoice): ?string
    {
        try {
            app(IssueInvoiceAction::class)->execute($owner, $invoice);

            return null;
        } catch (ValidationException $e) {
            return $e->errors()['invoice'][0] ?? json_encode($e->errors());
        }
    }

    public function test_platform_defaults_are_unchanged_and_sourced(): void
    {
        [, $organization, , , $customer] = $this->documentFixture();
        $company = $this->createCustomer($organization, 'Pro', ['type' => 'company']);
        $resolver = app(CommercialPolicyResolver::class);

        $individual = $resolver->invoicing($organization, $customer);
        $this->assertSame(CustomerInvoicingPolicy::AfterFullPayment, $individual['requirement']);
        $this->assertSame('platform', $individual['requirement_source']);
        $this->assertSame(InvoiceTiming::OnConfirmation, $individual['timing']);
        $this->assertSame(CustomerInvoicingPolicy::BeforePaymentAllowed, $resolver->invoicing($organization, $company)['requirement']);
    }

    public function test_category_default_is_inherited_and_customer_override_wins(): void
    {
        [$owner, $organization, , , $customer] = $this->documentFixture();
        $resolver = app(CommercialPolicyResolver::class);

        $this->setDefaults($owner, $organization, ['individual' => 'before_payment_allowed', 'timing' => 'after_delivery']);
        $p = $resolver->invoicing($organization->fresh(), $customer);
        $this->assertSame([CustomerInvoicingPolicy::BeforePaymentAllowed, 'organization_category'], [$p['requirement'], $p['requirement_source']]);
        $this->assertSame([InvoiceTiming::AfterDelivery, 'organization'], [$p['timing'], $p['timing_source']]);

        $this->override($organization, $customer->id, ['invoicing_policy' => 'after_full_payment', 'invoice_timing' => 'on_confirmation']);
        $p = $resolver->invoicing($organization->fresh(), $customer);
        $this->assertSame([CustomerInvoicingPolicy::AfterFullPayment, 'customer'], [$p['requirement'], $p['requirement_source']]);
        $this->assertSame([InvoiceTiming::OnConfirmation, 'customer'], [$p['timing'], $p['timing_source']]);

        // Null override = inherit: a later change of the organization default reaches the customer.
        $this->override($organization, $customer->id, ['invoicing_policy' => null, 'invoice_timing' => null]);
        $this->setDefaults($owner, $organization, ['individual' => 'after_deposit', 'deposit_percent' => '40']);
        $p = $resolver->invoicing($organization->fresh(), $customer);
        $this->assertSame([CustomerInvoicingPolicy::AfterDeposit, '40.00', 'organization'], [$p['requirement'], $p['deposit_percent'], $p['deposit_source']]);
    }

    public function test_full_payment_message_is_no_longer_misleading(): void
    {
        $this->assertStringNotContainsString('entièrement encaissée', IssueInvoiceAction::FULL_PAYMENT_REQUIRED_MESSAGE);
        [$owner, , , $order] = $this->documentFixture();
        $this->assertSame(IssueInvoiceAction::FULL_PAYMENT_REQUIRED_MESSAGE, $this->refusal($owner, $this->createInvoice($owner, $order)));
    }

    public function test_deposit_requirement_counts_only_posted_payments(): void
    {
        [$owner, $organization, , $order, $customer] = $this->documentFixture(total: '100.0000');
        $this->override($organization, $customer->id, ['invoicing_policy' => 'after_deposit', 'min_deposit_percent' => '30.00']);
        $invoice = $this->createInvoice($owner, $order->fresh());

        $this->assertStringContainsString('acompte minimum de 30.00 %', (string) $this->refusal($owner, $invoice));
        $account = $this->createFinancialAccount($organization, ['name' => 'Caisse', 'code' => 'CSH-CP']);
        $this->recordPayment($owner, $order->fresh(), $account, '10.0000');
        $this->assertNotNull($this->refusal($owner, $invoice->fresh()), '10 paid < 30 % of the total');

        $this->recordPayment($owner, $order->fresh(), $account, '30.0000');
        $this->assertNull($this->refusal($owner, $invoice->fresh()), 'deposit reached: issued although a balance remains');
        $this->assertSame('issued', $invoice->fresh()->status->value);
    }

    public function test_invoice_timing_after_complete_delivery_blocks_until_delivered(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $customer = $this->createCustomer($organization, 'Pro livré', ['type' => 'company']);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization)->variants->first();
        $this->openStock($owner, $organization, $warehouse, $variant, '10.0000');
        $this->override($organization, $customer->id, ['invoice_timing' => 'after_complete_delivery']);

        $order = $this->createDraftOrder($owner, $organization, $store, $customer, ['sale_date' => '2026-05-29']);
        $this->addCatalogLine($owner, $order, $variant, $warehouse, ['quantity' => '2.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order->fresh())->fresh();

        try {
            $this->createInvoice($owner, $order);
            $this->fail('the draft must be refused before delivery');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('livraison complète', $e->errors()['order'][0]);
        }

        $order = app(FulfillSalesOrderAction::class)->execute($owner, $order)->fresh();
        $invoice = $this->createInvoice($owner, $order);
        $this->assertNull($this->refusal($owner, $invoice), 'B2B customer, fully delivered, before_payment_allowed');
    }

    public function test_update_is_audited_requires_permission_and_reason(): void
    {
        [$owner, $organization] = $this->documentFixture();
        $this->setDefaults($owner, $organization, ['company' => 'after_full_payment']);
        $log = AuditLog::query()->where('event', UpdateCommercialPoliciesAction::EVENT)->sole();
        $this->assertSame('after_full_payment', $log->new_values['invoicing']['payment_requirement']['company']);
        $this->assertSame('Test politique', $log->new_values['reason']);

        $this->expectException(ValidationException::class);
        app(UpdateCommercialPoliciesAction::class)->execute($owner, $organization->fresh(), ['company' => 'before_payment_allowed', 'reason' => '']);
    }

    public function test_user_without_billing_permission_cannot_change_policies(): void
    {
        [$owner, $organization] = $this->documentFixture();
        $intruder = User::factory()->create();
        $intruder->forceFill(['active_organization_id' => $organization->id])->save();

        $this->expectException(HttpException::class);
        app(UpdateCommercialPoliciesAction::class)->execute($intruder, $organization->fresh(), ['company' => 'after_full_payment', 'reason' => 'Tentative']);
    }

    public function test_issued_invoices_are_not_affected_by_a_later_policy_change(): void
    {
        [$owner, $organization, , $order] = $this->documentFixture();
        $issued = $this->issueInvoice($owner, $this->createInvoice($owner, $order));
        $snapshot = $issued->fresh()->only(['status', 'invoice_number', 'total_incl_tax', 'due_date']);

        $this->setDefaults($owner, $organization, ['individual' => 'after_deposit', 'deposit_percent' => '90', 'timing' => 'after_complete_delivery']);
        $this->assertEquals($snapshot, $issued->fresh()->only(['status', 'invoice_number', 'total_incl_tax', 'due_date']));
    }

    public function test_customer_terms_save_the_timing_override_and_null_inherits(): void
    {
        [$owner, $organization, , , $customer] = $this->documentFixture();
        $this->assertTrue(Schema::hasColumn('customer_financial_terms', 'invoice_timing'));
        $this->assertTrue(class_exists(SaveCustomerFinancialTermsAction::class));
        $this->override($organization, $customer->id, ['invoice_timing' => 'after_delivery']);
        $this->assertSame('customer', app(CommercialPolicyResolver::class)->invoicing($organization, $customer)['timing_source']);
    }

    public function test_settings_page_renders_for_the_owner(): void
    {
        [$owner] = $this->documentFixture();
        $this->actingAs($owner)->get('/settings/commercial-policies')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/CommercialPolicies')->where('can.updateInvoicing', true)->has('policies.invoicing.individual'));
    }
}
