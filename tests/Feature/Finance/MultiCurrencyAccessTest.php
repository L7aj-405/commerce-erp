<?php

namespace Tests\Feature\Finance;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\CustomerFinancialPositionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/**
 * UX-R06 reconciliation — the per-currency figures of a multi-currency customer follow EXACTLY the visibility rules of the scalar ones:
 * a viewer who cannot see a document type, or only sees another store, gets nothing (null, never zero), and another organization never leaks in.
 */
class MultiCurrencyAccessTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $storeA;

    private Store $storeB;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->storeA = $this->createStore($this->org, $this->owner);
        $this->storeB = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->storeA);
        $this->customer = $this->createCustomer($this->org, 'Client multi-devises');
        $this->actingAs($this->owner);
        $this->order($this->storeA, '300.0000', 'MAD');
        $this->order($this->storeB, '90.0000', 'EUR');
    }

    private function order(Store $store, string $total, string $currency): void
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $store, $this->customer, ['sale_date' => now()->subDays(20)->toDateString(), 'currency_code' => $currency]);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => now()->subDays(2)->toDateString()]);
    }

    private function member(array $permissions, Store ...$stores): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions, 'active', 'M'.Str::random(5));
        foreach ($stores as $store) {
            $this->addStoreMember($store, $user);
        }
        $this->activate($user, $this->org, $stores[0]);

        return $user;
    }

    private function position(User $viewer): array
    {
        return app(CustomerFinancialPositionService::class)->forCustomers($this->org->fresh(), [$this->customer->id], $viewer)[$this->customer->id];
    }

    private const FULL = ['finance.view', 'customers.view', 'invoices.view', 'payments.view', 'sales_orders.view'];

    public function test_a_full_viewer_gets_each_currency_apart_and_no_scalar(): void
    {
        $p = $this->position($this->member(self::FULL, $this->storeA, $this->storeB));

        $this->assertTrue($p['mixed_currency']);
        $this->assertNull($p['total_to_collect'], 'never a sum across currencies');
        $this->assertNull($p['overdue']);
        $this->assertSame(['EUR', 'MAD'], array_keys($p['by_currency']));
        $this->assertSame('300.0000', $p['by_currency']['MAD']['total_to_collect']);
        $this->assertSame('90.0000', $p['by_currency']['EUR']['total_to_collect']);
        $this->assertSame('90.0000', $p['by_currency']['EUR']['overdue']);
        $this->assertSame('overdue', $p['financial_status'], 'a customer overdue in one currency is never shown as normal');
    }

    public function test_a_viewer_limited_to_one_store_only_sees_that_stores_currency_and_is_then_single_currency(): void
    {
        $p = $this->position($this->member(self::FULL, $this->storeA));

        $this->assertFalse($p['mixed_currency'], 'store B (EUR) is invisible to this member, so the customer is MAD-only for them');
        $this->assertNull($p['by_currency']);
        $this->assertSame('300.0000', $p['total_to_collect']);
    }

    public function test_a_viewer_without_payment_or_order_visibility_gets_no_per_currency_figures_rather_than_zeros(): void
    {
        foreach ([['finance.view', 'customers.view', 'invoices.view', 'sales_orders.view'], ['finance.view', 'customers.view', 'invoices.view', 'payments.view']] as $permissions) {
            $p = $this->position($this->member($permissions, $this->storeA, $this->storeB));
            $this->assertNull($p['by_currency'], 'a hidden document type is "not visible", never "0"');
            $this->assertNull($p['total_to_collect']);
        }
    }

    public function test_another_organization_never_adds_a_currency_to_this_customer(): void
    {
        $stranger = User::factory()->create();
        $otherOrg = $this->createOrganization($stranger);
        $otherStore = $this->createStore($otherOrg, $stranger);
        $this->activate($stranger, $otherOrg, $otherStore);
        $other = $this->createCustomer($otherOrg, 'Intrus');
        $order = $this->createDraftOrder($stranger, $otherOrg, $otherStore, $other, ['sale_date' => now()->subDays(20)->toDateString(), 'currency_code' => 'USD']);
        $this->addCustomLine($stranger, $order, ['unit_price_excl_tax' => '5000.0000']);
        app(ConfirmSalesOrderAction::class)->execute($stranger, $order);
        $this->actingAs($this->owner);

        $p = $this->position($this->member(self::FULL, $this->storeA, $this->storeB));

        $this->assertSame(['EUR', 'MAD'], array_keys($p['by_currency']), 'no USD from the other organization');
    }
}
