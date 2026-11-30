<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Actions\Settings\UpdateOrganizationPoliciesAction;
use App\Enums\CustomerInvoicingPolicy;
use App\Enums\InvoiceIssuancePolicy;
use App\Models\Invoice;
use App\Services\Finance\CustomerInvoicingPolicyResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-UAT group C: customer defaults, explicit exceptions, policy changes and the inactive organization setting. */
class SalesLifecycleCustomerPolicyTest extends SalesLifecycleUatTestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function customers(): iterable
    {
        yield 'C01 individual default' => ['individual', 'after_full_payment', false];
        yield 'C02 company default' => ['company', 'before_payment_allowed', true];
        yield 'C03 individual explicitly allowed' => ['individualAllowed', 'before_payment_allowed', true];
        yield 'C04 company explicitly prepaid' => ['companyStrict', 'after_full_payment', false];
    }

    #[DataProvider('customers')]
    public function test_effective_policy_decides_unpaid_issuance(string $customer, string $effective, bool $allowed): void
    {
        $this->assertSame(CustomerInvoicingPolicy::from($effective), app(CustomerInvoicingPolicyResolver::class)->forCustomer($this->{$customer}));
        $order = $this->sale($this->{$customer});
        $draft = $this->draft($order);

        $allowed ? $this->issue($draft) : $this->assertIssuanceRefused($draft);

        $this->assertSame($this->expected(issued: $allowed), $this->snapshot($order));
    }

    public function test_c05_a_policy_change_after_confirmation_applies_to_the_confirmed_order_in_both_directions(): void
    {
        $loosened = $this->sale($this->individual, '1.0000');
        $this->setPolicy($this->individual, 'before_payment_allowed')->assertSessionHasNoErrors();
        $this->issue($this->draft($loosened));

        $tightened = $this->sale($this->company, '1.0000');
        $this->setPolicy($this->company, 'after_full_payment')->assertSessionHasNoErrors();
        $this->assertIssuanceRefused($this->draft($tightened));
    }

    public function test_c06_a_draft_carries_no_policy_snapshot_the_policy_at_issuance_wins_and_clearing_it_restores_the_default(): void
    {
        $order = $this->sale($this->company);
        $draft = $this->draft($order);
        $this->setPolicy($this->company, 'after_full_payment')->assertSessionHasNoErrors();
        $this->assertIssuanceRefused($draft);

        $this->setPolicy($this->company, '')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_financial_terms', ['customer_id' => $this->company->id, 'invoicing_policy' => null]);
        $this->issue($draft);
        $this->assertSame($this->expected(issued: true), $this->snapshot($order));
    }

    public function test_c07_a_policy_change_after_issuance_leaves_the_issued_invoice_and_its_receivable_untouched(): void
    {
        $order = $this->sale($this->company);
        $invoice = $this->issue($this->draft($order));
        $invoiceRow = $invoice->getRawOriginal();
        $lineRows = $invoice->lines()->get()->map->getRawOriginal()->all();
        $before = $this->snapshot($order);

        $this->setPolicy($this->company, 'after_full_payment')->assertSessionHasNoErrors();

        $this->assertSame($invoiceRow, $invoice->fresh()->getRawOriginal());
        $this->assertSame($lineRows, $invoice->lines()->get()->map->getRawOriginal()->all());
        $this->assertSame($before, $this->snapshot($order));
        $this->assertDatabaseHas('audit_logs', ['event' => 'customer_financial_terms.saved']);
        $this->web()->get(route('invoices.show', $invoice))->assertOk();
    }

    public function test_c08_users_without_the_terms_permission_cannot_change_financial_terms(): void
    {
        $user = $this->member(['finance.view', 'customers.view', 'customers.update', 'invoices.issue', 'payments.create']);
        $this->actingAs($user);
        $before = $this->writeFootprint();

        $this->setPolicy($this->individual, 'before_payment_allowed')->assertForbidden();
        $this->setPolicy($this->companyStrict, '')->assertForbidden();

        $this->assertDatabaseMissing('customer_financial_terms', ['customer_id' => $this->individual->id]);
        $this->assertDatabaseHas('customer_financial_terms', ['customer_id' => $this->companyStrict->id, 'invoicing_policy' => 'after_full_payment']);
        $this->assertSame($before, $this->writeFootprint());
    }

    public function test_c09_the_organization_invoice_issuance_setting_changes_no_eligibility_in_either_direction(): void
    {
        foreach (InvoiceIssuancePolicy::cases() as $value) {
            if ($this->org->fresh()->getAttribute('invoice_issuance') !== $value->value) {
                app(UpdateOrganizationPoliciesAction::class)->execute($this->owner, $this->org->fresh(), ['invoice_issuance' => $value->value], 'QA FC-03.3');
            }
            $this->assertIssuanceRefused($this->draft($this->sale($this->individual, '1.0000')));
            $this->issue($this->draft($this->sale($this->company, '1.0000')));
        }
        $this->assertSame(count(InvoiceIssuancePolicy::cases()), Invoice::query()->where('status', 'issued')->count());
    }
}
