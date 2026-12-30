<?php

namespace Tests\Feature\Uat;

use App\Actions\Finance\Customers\SaveCustomerFinancialTermsAction;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\CustomerCreditGuard;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Tests\Support\PosTestCase;

/**
 * UAT-FIX-03 FIX-10: a "warn" credit policy must reach the operator (POS and sales order alike), and credit monitoring must
 * count exposure the way the credit check itself does.
 */
class Round03CreditMonitoringTest extends PosTestCase
{
    private const EXCEEDED = 'Attention : le plafond de crédit de ce client est dépassé.';

    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $this->activate($this->owner, $this->org, $this->store);
        $this->customer = $this->createCustomer($this->org, 'Client QA');
        $this->actingAs($this->owner);
    }

    public function test_warn_mode_completes_the_pos_sale_and_shows_the_warning(): void
    {
        $this->policy('warn', limit: '100.0000', customerPolicy: 'block');

        $this->sellOnCredit('500.0000')->assertSessionHasNoErrors()->assertSessionHas('credit_warning', self::EXCEEDED);

        $this->get(route('pos.index'))->assertInertia(fn ($page) => $page->where('flash.creditWarning', self::EXCEEDED));
        $this->assertSame(1, $this->confirmedOrders());
    }

    public function test_block_mode_refuses_the_pos_sale_without_a_warning(): void
    {
        $this->policy('block', limit: '100.0000', customerPolicy: 'block');

        $this->sellOnCredit('500.0000')->assertSessionHasErrors('order')->assertSessionMissing('credit_warning');

        $this->assertSame(0, $this->confirmedOrders());
    }

    public function test_off_mode_and_a_sale_within_the_limit_stay_silent(): void
    {
        $this->policy('off', limit: '100.0000', customerPolicy: 'block');
        $this->sellOnCredit('500.0000')->assertSessionHasNoErrors()->assertSessionMissing('credit_warning');

        $this->policy('warn', limit: '100000.0000', customerPolicy: 'warn');
        $this->sellOnCredit('10.0000')->assertSessionHasNoErrors()->assertSessionMissing('credit_warning');
    }

    public function test_a_financially_blocked_customer_is_named_as_blocked_not_as_over_limit(): void
    {
        $this->policy('warn', limit: '100000.0000', customerPolicy: 'warn', status: 'blocked');

        $this->sellOnCredit('10.0000')->assertSessionHas('credit_warning', 'Attention : ce client est bloqué financièrement.');
    }

    public function test_monitoring_counts_advances_the_same_way_as_the_credit_check(): void
    {
        $this->policy('block', limit: '1000.0000', customerPolicy: 'block');
        $this->sellOnCredit('900.0000')->assertSessionHasNoErrors();
        $account = $this->createPosAccount($this->org, 'bank', 'BNK');
        $this->post(route('finance.clients.accounts.settlement.store', $this->customer), [
            'client_operation_id' => (string) Str::uuid(), 'financial_account_id' => $account->id, 'method' => 'bank_transfer',
            'amount' => '300.0000', 'payment_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        foreach ([false => '900.0000', true => '600.0000'] as $deduct => $expected) {
            $this->org->settings = array_replace_recursive($this->org->settings ?? [], ['customer_credit' => ['deduct_advances' => (bool) $deduct]]);
            $this->org->save();
            $guard = app(CustomerCreditGuard::class);
            $this->assertSame($expected, $guard->exposureInfo($this->org->fresh(), $this->customer->id, 'MAD')['exposure']);
            $this->assertSame($expected, $guard->exposures($this->org->fresh(), [$this->customer->id])[$this->customer->id]['exposure']);
        }

        $stranger = $this->createOrganization(User::factory()->create(), 'Autre organisation');
        $stranger->settings = ['customer_credit' => ['deduct_advances' => true]];
        $this->assertSame('0.0000', app(CustomerCreditGuard::class)->exposures($stranger, [$this->customer->id])[$this->customer->id]['exposure']);
    }

    private function policy(string $enforcement, string $limit, string $customerPolicy, string $status = 'normal'): void
    {
        $this->org->settings = array_replace_recursive($this->org->settings ?? [], ['customer_credit' => ['enforcement' => $enforcement]]);
        $this->org->save();
        app(SaveCustomerFinancialTermsAction::class)->execute($this->owner, $this->customer, [
            'credit_enabled' => true, 'credit_limit' => $limit, 'policy' => $customerPolicy, 'financial_status' => $status,
        ]);
    }

    /** A POS sale with no tender: the whole amount becomes the customer's commitment. */
    private function sellOnCredit(string $amount)
    {
        return $this->post(route('pos.sales.store'), $this->posPayload(
            $this->warehouse, [$this->posCustomLine(['unit_price_excl_tax' => $amount])], ['customer_id' => $this->customer->id, 'payments' => []],
        ));
    }

    private function confirmedOrders(): int
    {
        return SalesOrder::query()->where('organization_id', $this->org->id)->where('status', 'confirmed')->count();
    }
}
