<?php

namespace Tests\Feature\Sales;

use App\Actions\Documents\CreateFullDeliveryNoteFromSalesOrderAction;
use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Documents\UpdateInvoiceDraftAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\CustomerStatementService;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Sales\CustomerAssignmentEligibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Support\DocumentTestCase;

/** Identification of the customer of a confirmed "Client comptoir" order, and its invoices. */
class SalesOrderCustomerAssignmentTest extends DocumentTestCase
{
    // ── Association from the order ──────────────────────────────────────────

    public function test_an_existing_customer_is_assigned_to_a_paid_delivered_order_without_touching_money_or_stock(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder(stock: true, fulfill: true);
        $account = $this->createFinancialAccount($organization, ['code' => 'BANK', 'type' => 'bank', 'name' => 'Bank']);
        $this->recordPayment($owner, $order, $account, '100.0000', ['method' => 'bank_transfer']);
        $order = $order->fresh();
        $customer = $this->createCustomer($organization, 'Société ABC', ['type' => 'company', 'company_name' => 'Société ABC']);
        $before = $this->financialSnapshot($order);
        $this->assertSame('fulfilled', $order->fulfillment_status->value);

        $this->assign($owner, $order, ['customer_id' => $customer->id])->assertOk()->assertJsonPath('data.customer_id', $customer->id);

        $fresh = $order->fresh();
        $this->assertSame([$customer->id, 'Société ABC', 'Société ABC'], [$fresh->customer_id, $fresh->customer_name, $fresh->customer_company]);
        $this->assertSame($before, $this->financialSnapshot($fresh));
        $this->assertSame(1, Customer::query()->count());

        $audit = AuditLog::query()->where('event', 'sales_order.customer_assigned')->sole();
        $this->assertEquals([$owner->id, $organization->id, $order->store_id, $order->id], [$audit->actor_id, $audit->organization_id, $audit->store_id, $audit->auditable_id]);
        $this->assertNull($audit->old_values['customer_id']);
        $this->assertSame([$customer->id, false, 'Facture demandée', 'sales_order'], [
            $audit->new_values['customer_id'], $audit->new_values['customer_created'], $audit->new_values['reason'], $audit->new_values['source'],
        ]);

        $statement = app(CustomerStatementService::class)->build($organization, $customer, $owner, now()->subYear()->toDateString(), now()->toDateString());
        $this->assertStringContainsString($order->order_number, json_encode($statement));
    }

    public function test_a_new_individual_and_a_new_company_are_created_and_assigned(): void
    {
        [$owner, $organization, $store, $first] = $this->anonymousOrder();
        $second = $this->anotherOrder($owner, $organization, $store);

        $this->assign($owner, $first, ['customer' => ['type' => 'individual', 'display_name' => ' Amina Idrissi ', 'phone' => '0612345678']])->assertOk();
        $this->assign($owner, $second, ['customer' => [
            'type' => 'company', 'company_name' => 'Atlas SARL', 'contact_name' => 'Karim', 'tax_identifier' => '001234567000089',
            'billing_address' => '1 Rue Atlas', 'email' => 'compta@atlas.test',
        ]])->assertOk();

        $individual = $first->fresh()->customer;
        $this->assertSame(['individual', 'Amina Idrissi', null], [$individual->type->value, $individual->display_name, $individual->company_name]);
        $company = $second->fresh()->customer;
        $this->assertSame(['company', 'Atlas SARL', 'Atlas SARL', '001234567000089', '1 Rue Atlas'], [
            $company->type->value, $company->display_name, $company->company_name, $company->tax_identifier, $company->billing_address,
        ]);
        $this->assertSame(2, Customer::query()->count());
        $this->assertTrue(AuditLog::query()->where('event', 'sales_order.customer_assigned')->latest('id')->first()->new_values['customer_created']);
    }

    public function test_deferred_and_partially_paid_orders_attribute_the_balance_to_the_customer(): void
    {
        [$owner, $organization, $store, $deferred] = $this->anonymousOrder();
        $partial = $this->anotherOrder($owner, $organization, $store);
        $this->recordPayment($owner, $partial, $this->createFinancialAccount($organization), '40.0000');
        $customer = $this->createCustomer($organization, 'Debtor');
        $receivables = app(FinanceReceivablesService::class);
        $this->assertSame([], array_filter($receivables->customerPositionsAsOf($organization, [$customer->id], [$store->id])));

        $this->assign($owner, $deferred, ['customer_id' => $customer->id])->assertOk();
        $this->assign($owner, $partial, ['customer_id' => $customer->id])->assertOk();

        $this->assertSame('160.0000', $receivables->customerPositionsAsOf($organization, [$customer->id], [$store->id])[$customer->id]['unbilled']);
        $this->assertSame(['unpaid', 'partially_paid'], [$deferred->fresh()->payment_status->value, $partial->fresh()->payment_status->value]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertNull(DB::table('payments')->value('customer_id'));
    }

    public function test_resubmissions_create_one_customer_and_one_association(): void
    {
        [$owner, , , $order] = $this->anonymousOrder();
        $operation = (string) Str::uuid();
        $new = ['operation_id' => $operation, 'customer' => ['type' => 'individual', 'display_name' => 'Once Only']];

        $this->assign($owner, $order, $new)->assertOk();
        $this->assign($owner, $order, $new)->assertOk();
        $this->assign($owner, $order, ['customer_id' => $order->fresh()->customer_id])->assertOk();

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'sales_order.customer_assigned')->count());

        // A different request cannot replace the identified customer.
        $this->assign($owner, $order, ['customer' => ['type' => 'individual', 'display_name' => 'Intruder']])
            ->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_viewing_and_searching_change_nothing(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $this->createCustomer($organization, 'Searchable');
        $invoice = $this->createInvoice($owner, $order);
        $audits = AuditLog::query()->count();
        $before = [$order->fresh()->getAttributes(), $invoice->fresh()->getAttributes()];

        $this->actingAs($owner)->get(route('sales.orders.show', $order))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('customerAssignment.permitted', true)->where('customerAssignment.blockers', []));
        $this->actingAs($owner)->get(route('invoices.show', $invoice))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('identityLocked', true)->where('customerAssignment.order_number', $order->order_number));
        $this->actingAs($owner)->getJson(route('sales.orders.customer-assignment.search', [$order, 'search' => 'Search']))
            ->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame($before, [$order->fresh()->getAttributes(), $invoice->fresh()->getAttributes()]);
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_invalid_input_creates_and_changes_nothing(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $customer = $this->createCustomer($organization, 'Existing');
        $inactive = $this->createCustomer($organization, 'Inactive', ['status' => 'inactive']);

        $this->assign($owner, $order, ['customer' => ['type' => 'individual', 'display_name' => '']])
            ->assertUnprocessable()->assertJsonValidationErrors('customer.display_name');
        $this->assign($owner, $order, ['customer' => ['type' => 'company']])->assertUnprocessable();
        $this->assign($owner, $order, ['customer_id' => $customer->id, 'reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assign($owner, $order, ['customer_id' => $customer->id, 'reason' => '   '])->assertUnprocessable();
        $this->assign($owner, $order, [])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->assign($owner, $order, ['customer_id' => $customer->id, 'customer' => ['type' => 'individual', 'display_name' => 'Both']])->assertUnprocessable();
        $this->assign($owner, $order, ['customer_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $this->assertNull($order->fresh()->customer_id);
        $this->assertSame(2, Customer::query()->count());
    }

    public function test_a_failure_after_the_customer_is_created_rolls_everything_back(): void
    {
        [$owner, , , $order] = $this->anonymousOrder();
        $invoice = $this->createInvoice($owner, $order);
        Invoice::saving(function (Invoice $saving) use ($invoice) {
            if ($saving->getKey() === $invoice->getKey() && $saving->customer_id !== null) {
                throw new RuntimeException('Injected invoice failure.');
            }
        });

        $this->assign($owner, $order, ['source' => 'invoice', 'invoice_id' => $invoice->id, 'customer' => ['type' => 'individual', 'display_name' => 'Orphan']])
            ->assertStatus(500);

        $this->assertSame(0, Customer::query()->count());
        $this->assertNull($order->fresh()->customer_id);
        $this->assertNull($invoice->fresh()->customer_id);
        $this->assertSame(0, AuditLog::query()->whereIn('event', ['customer.created', 'sales_order.customer_assigned'])->count());
    }

    public function test_the_credit_policy_still_applies_to_an_unpaid_balance(): void
    {
        [$owner, $organization, $store, $unpaid] = $this->anonymousOrder();
        $paid = $this->anotherOrder($owner, $organization, $store);
        $this->recordPayment($owner, $paid, $this->createFinancialAccount($organization), '100.0000');
        $organization->settings = ['customer_credit' => ['enforcement' => 'block']];
        $organization->save();
        $customer = $this->createCustomer($organization, 'Limited');
        DB::table('customer_financial_terms')->insert([
            'organization_id' => $organization->id, 'customer_id' => $customer->id, 'credit_enabled' => true, 'credit_limit' => '10.0000',
            'overdue_tolerance_days' => 0, 'policy' => 'block', 'financial_status' => 'normal', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assign($owner, $unpaid, ['customer_id' => $customer->id])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->assertNull($unpaid->fresh()->customer_id);

        // Nothing is due on a paid order: no new exposure, so no refusal.
        $this->assign($owner, $paid, ['customer_id' => $customer->id])->assertOk();
    }

    public function test_orders_that_cannot_be_assigned_safely_are_refused(): void
    {
        [$owner, $organization, $store, $order] = $this->anonymousOrder();
        $customer = $this->createCustomer($organization, 'Target');

        $draft = $this->createDraftOrder($owner, $organization, $store);
        $this->assign($owner, $draft, ['customer_id' => $customer->id])->assertUnprocessable()->assertJsonValidationErrors('order');

        DB::table('customer_credit_exceptions')->insert([
            'organization_id' => $organization->id, 'customer_id' => $customer->id, 'sales_order_id' => $order->id,
            'authorized_amount' => '1', 'reason' => 'Existing', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assign($owner, $order, ['customer_id' => $customer->id])->assertUnprocessable();
        DB::table('customer_credit_exceptions')->delete();

        DB::table('finance_month_reviews')->insert([
            'organization_id' => $organization->id, 'period' => $order->sale_date->format('Y-m').'-01', 'status' => 'closed',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $response = $this->assign($owner, $order, ['customer_id' => $customer->id])->assertUnprocessable();
        $this->assertStringContainsString('clôturée', $response->json('errors.order.0'));
        $this->assertNull($order->fresh()->customer_id);

        $test = $order->fresh();
        $test->sandbox_id = 999;
        $this->assertSame([CustomerAssignmentEligibility::TEST_MODE], array_keys(app(CustomerAssignmentEligibility::class)->blockers($test)));
    }

    // ── Invoices ────────────────────────────────────────────────────────────

    public function test_identifying_on_the_invoice_links_customer_order_and_invoice(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $bank = $this->createFinancialAccount($organization, ['code' => 'BANK', 'type' => 'bank', 'name' => 'Bank']);
        $this->recordPayment($owner, $order, $bank, '100.0000', ['method' => 'bank_transfer']);
        $invoice = $this->createInvoice($owner, $order->fresh());
        $note = app(CreateFullDeliveryNoteFromSalesOrderAction::class)->execute($owner, $order->fresh());
        $amounts = $invoice->only(['subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax', 'payment_method_summary', 'version']);

        $this->assign($owner, $order, ['source' => 'invoice', 'invoice_id' => $invoice->id, 'customer' => [
            'type' => 'company', 'company_name' => 'Société ABC', 'tax_identifier' => 'ICE-ABC', 'billing_address' => '10 Avenue ABC', 'phone' => '0522000000',
        ]])->assertOk();

        $customer = Customer::query()->sole();
        $order = $order->fresh();
        $invoice = $invoice->fresh();
        $this->assertSame([$customer->id, $customer->id], [$order->customer_id, $invoice->customer_id]);
        $this->assertSame(['Société ABC', 'Société ABC', 'ICE-ABC', '10 Avenue ABC', '0522000000'], [
            $invoice->customer_name, $invoice->customer_company, $invoice->customer_tax_identifier, $invoice->billing_address, $invoice->customer_phone,
        ]);
        $this->assertSame($amounts, $invoice->only(array_keys($amounts)));
        $this->assertSame(['Société ABC', '10 Avenue ABC'], [$note->fresh()->recipient_name, $note->fresh()->delivery_address]);

        $issued = app(IssueInvoiceAction::class)->execute($owner, $invoice);
        $html = $this->actingAs($owner)->get(route('invoices.print', $issued))->assertOk()->getContent();
        // The v1 template prints no sales order reference: the link is held by the invoice record.
        foreach (['Société ABC', 'ICE-ABC', '10 Avenue ABC', 'VIREMENT', $issued->invoice_number, '100,00'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertSame([$customer->id, $order->id], [$issued->customer_id, $issued->sales_order_id]);
    }

    public function test_an_anonymous_draft_cannot_name_a_customer_in_free_text(): void
    {
        [$owner, , , $order] = $this->anonymousOrder();
        $invoice = $this->createInvoice($owner, $order);
        $date = $invoice->invoice_date->toDateString();

        $this->actingAs($owner)->patch(route('invoices.update', $invoice), ['invoice_date' => $date, 'customer_name' => 'Société ABC', 'customer_tax_identifier' => 'ICE-9'])
            ->assertSessionHasErrors(['customer_name', 'customer_tax_identifier']);
        $this->assertNull($invoice->fresh()->customer_name);

        // Everything that is not an identity stays editable, with the empty identity fields resent.
        $this->actingAs($owner)->patch(route('invoices.update', $invoice), ['invoice_date' => $date, 'customer_name' => '', 'notes' => 'Merci'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Merci', $invoice->fresh()->notes);
    }

    public function test_a_draft_saved_earlier_with_free_text_cannot_be_issued_until_identified_or_cleared(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $this->recordPayment($owner, $order, $this->createFinancialAccount($organization), '100.0000');
        $invoice = $this->createInvoice($owner, $order->fresh());
        DB::table('invoices')->where('id', $invoice->id)->update(['customer_name' => 'Typed by hand']);
        $date = $invoice->invoice_date->toDateString();

        $this->actingAs($owner)->patch(route('invoices.update', $invoice), ['invoice_date' => $date, 'customer_name' => 'Typed by hand', 'notes' => 'Kept'])
            ->assertSessionHasNoErrors();
        try {
            app(IssueInvoiceAction::class)->execute($owner, $invoice->fresh());
            $this->fail('Issuance should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Identifier le client', $exception->errors()['invoice'][0]);
        }

        app(UpdateInvoiceDraftAction::class)->execute($owner, $invoice->fresh(), ['invoice_date' => $date, 'customer_name' => null]);
        $this->assertSame('issued', app(IssueInvoiceAction::class)->execute($owner, $invoice->fresh())->status->value);
    }

    public function test_the_invoice_page_does_not_lock_the_fields_of_an_identified_order(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $invoice = $this->createInvoice($owner, $order);
        // An older draft left unlinked although its order has a customer.
        DB::table('sales_orders')->where('id', $order->id)->update(['customer_id' => $this->createCustomer($organization, 'Known')->id]);

        $this->actingAs($owner)->get(route('invoices.show', $invoice))->assertInertia(fn (Assert $page) => $page->where('identityLocked', false));
    }

    public function test_billing_details_edited_on_an_invoice_do_not_change_the_customer_or_the_order(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $customer = $this->createCustomer($organization, 'Master', ['billing_address' => 'Master address']);
        $invoice = $this->createInvoice($owner, $order);
        $this->assign($owner, $order, ['source' => 'invoice', 'invoice_id' => $invoice->id, 'customer_id' => $customer->id])->assertOk();
        $orderBefore = $order->fresh()->getAttributes();

        app(UpdateInvoiceDraftAction::class)->execute($owner, $invoice->fresh(), [
            'invoice_date' => $invoice->invoice_date->toDateString(), 'billing_address' => 'Delivery office', 'customer_name' => 'Master (siège)',
        ]);

        $this->assertSame('Master address', $customer->fresh()->billing_address);
        $this->assertSame('Master', $customer->fresh()->display_name);
        $this->assertSame($orderBefore, $order->fresh()->getAttributes());
        $this->assertSame($customer->id, $invoice->fresh()->customer_id);
    }

    public function test_an_official_invoice_blocks_the_association_and_stays_untouched(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $this->recordPayment($owner, $order, $this->createFinancialAccount($organization), '100.0000');
        $invoice = $this->createInvoice($owner, $order->fresh());
        // The historical inconsistency: an official document naming someone nobody is linked to.
        $issued = app(IssueInvoiceAction::class)->execute($owner, $invoice);
        DB::table('invoices')->where('id', $issued->id)->update(['customer_name' => 'Historical Name']);
        $before = $issued->fresh()->getAttributes();
        $customer = $this->createCustomer($organization, 'Late');

        foreach (['issued', 'superseded'] as $status) {
            DB::table('invoices')->where('id', $issued->id)->update(['status' => $status]);
            $response = $this->assign($owner, $order, ['customer_id' => $customer->id])->assertUnprocessable();
            $this->assertStringContainsString('facture officielle', $response->json('errors.order.0'));
        }
        DB::table('invoices')->where('id', $issued->id)->update(['status' => 'issued']);

        $this->assertNull($order->fresh()->customer_id);
        $this->assertSame($before, $issued->fresh()->getAttributes());

        $this->artisan('sales:customer-consistency-report', ['--organization' => $organization->id])
            ->expectsOutputToContain('named_without_customer')->assertSuccessful();
        $this->assertSame($before, $issued->fresh()->getAttributes());
    }

    public function test_the_consistency_report_is_silent_when_orders_and_invoices_agree(): void
    {
        [$owner, , , $order] = $this->anonymousOrder();
        app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order);

        $this->artisan('sales:customer-consistency-report')->expectsOutputToContain('No customer inconsistency found.')->assertSuccessful();
    }

    // ── Authorization and isolation ─────────────────────────────────────────

    public function test_only_the_owner_holds_the_new_permission_by_default(): void
    {
        [, $organization] = $this->anonymousOrder();
        $holds = fn (string $slug) => $organization->roles()->where('slug', $slug)->firstOrFail()
            ->permissions()->where('key', 'sales_orders.assign_customer')->exists();

        $this->assertTrue($holds('owner'));
        $this->assertFalse($holds('admin'));
        $this->assertFalse($holds('sales-employee'));
    }

    public function test_permissions_are_enforced_by_the_server(): void
    {
        [, $organization, $store, $order] = $this->anonymousOrder();
        $invoiceOwner = $organization->memberships()->first()->user;
        $customer = $this->createCustomer($organization, 'Target');
        $base = ['sales_orders.view', 'customers.view', 'customers.create'];

        $without = $this->member($organization, $store, [...$base, 'sales_orders.update', 'invoices.update_draft']);
        $this->assign($without, $order, ['customer_id' => $customer->id])->assertForbidden();
        $this->actingAs($without)->getJson(route('sales.orders.customer-assignment.search', $order))->assertForbidden();
        $this->actingAs($without)->get(route('sales.orders.show', $order))
            ->assertInertia(fn (Assert $page) => $page->where('customerAssignment.permitted', false)->where('customerAssignment.can_create', false));

        $noCreate = $this->member($organization, $store, ['sales_orders.view', 'sales_orders.assign_customer', 'customers.view']);
        $this->assign($noCreate, $order, ['customer' => ['type' => 'individual', 'display_name' => 'Nope']])->assertForbidden();

        $invoice = $this->createInvoice($invoiceOwner, $order);
        // A draft invoice would be rewritten: its permission is required from either entry point.
        $this->assign($noCreate, $order, ['customer_id' => $customer->id])->assertForbidden();
        $this->assign($noCreate, $order, ['customer_id' => $customer->id, 'source' => 'invoice', 'invoice_id' => $invoice->id])->assertForbidden();

        $this->assertNull($order->fresh()->customer_id);
        $this->assertSame(1, Customer::query()->count());

        $allowed = $this->member($organization, $store, ['sales_orders.view', 'sales_orders.assign_customer', 'customers.view', 'invoices.update_draft']);
        $this->assign($allowed, $order, ['customer_id' => $customer->id])->assertOk();
    }

    public function test_other_organizations_and_stores_are_isolated(): void
    {
        [$owner, $organization, , $order] = $this->anonymousOrder();
        $stranger = User::factory()->create();
        $otherOrganization = $this->createOrganization($stranger);
        $otherStore = $this->createStore($otherOrganization, $stranger);
        $foreign = $this->createCustomer($otherOrganization, 'Foreign');
        $local = $this->createCustomer($organization, 'Local');

        $this->activate($owner, $organization, $order->store);
        $this->assign($owner, $order, ['customer_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->actingAs($owner)->getJson(route('sales.orders.customer-assignment.search', [$order, 'search' => 'Foreign']))->assertJsonCount(0, 'data');

        $this->activate($stranger, $otherOrganization, $otherStore);
        $this->assertContains($this->assign($stranger, $order, ['customer_id' => $foreign->id])->status(), [403, 404]);

        $secondStore = $this->createStore($organization, $owner, 'Second');
        $this->activate($owner, $organization, $secondStore);
        $this->assertContains($this->assign($owner, $order, ['customer_id' => $local->id])->status(), [403, 404]);

        $this->assertNull($order->fresh()->customer_id);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $overrides */
    private function assign(User $actor, SalesOrder $order, array $overrides)
    {
        return $this->actingAs($actor)->postJson(route('sales.orders.customer-assignment.store', $order->getKey()), array_replace([
            'operation_id' => (string) Str::uuid(), 'reason' => 'Facture demandée', 'source' => 'sales_order',
        ], $overrides));
    }

    /** @return array{User, Organization, Store, SalesOrder} */
    private function anonymousOrder(bool $stock = false, bool $fulfill = false): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $this->activate($owner, $organization, $store);
        if (! $stock) {
            return [$owner, $organization, $store, $this->anotherOrder($owner, $organization, $store)];
        }
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Stocked', 'STOCKED', ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($owner, $organization, $warehouse, $variant);
        $order = $this->createDraftOrder($owner, $organization, $store);
        $this->addCatalogLine($owner, $order, $variant, $warehouse, ['quantity' => '1.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();
        if ($fulfill) {
            $order = app(FulfillSalesOrderAction::class)->execute($owner, $order)->fresh();
        }

        return [$owner, $organization, $store, $order];
    }

    private function anotherOrder(User $owner, Organization $organization, Store $store): SalesOrder
    {
        $order = $this->createDraftOrder($owner, $organization, $store);
        $this->addCustomLine($owner, $order, ['unit_price_excl_tax' => '100.0000']);

        return app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();
    }

    /** @param list<string> $permissions */
    private function member(Organization $organization, Store $store, array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($organization, $user, $permissions, roleName: 'Role '.Str::random(6));
        $this->addStoreMember($store, $user);
        $this->activate($user, $organization, $store);

        return $user;
    }

    /** Everything identification must leave exactly as it was. @return array<string, mixed> */
    private function financialSnapshot(SalesOrder $order): array
    {
        $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        return [
            'order' => array_intersect_key($order->getAttributes(), array_flip(['order_number', 'status', 'payment_status', 'fulfillment_status', 'subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax', 'sale_date', 'due_date', 'confirmed_at'])),
            'orders' => DB::table('sales_orders')->count(),
            'lines' => $rows('sales_order_lines'),
            'payments' => $rows('payments'),
            'allocations' => $rows('payment_allocations'),
            'accounts' => $rows('financial_accounts'),
            'balances' => $rows('inventory_balances'),
            'movements' => $rows('inventory_movements'),
            'reservations' => $rows('inventory_reservations'),
            'fulfillments' => $rows('fulfillments'),
        ];
    }
}
