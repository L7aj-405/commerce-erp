<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\FinanceAccessGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PaymentTestCase;

/** Pre-CI corrections of the unified Finance module: treasury authorization, customer and supplier balances, export gate. */
class FinancePreCiCorrectionsTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private SalesOrder $order;

    private FinancialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withFreshAuthentication();
        [$this->owner, $this->org, $this->store, $this->order, $this->account] = $this->paymentFixture('500.0000');
        $this->activate($this->owner, $this->org, $this->store);
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions, 'active', 'R'.Str::random(5));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->org, $this->store);

        return $user;
    }

    private function customerOnOrder(): int
    {
        $customer = $this->createCustomer($this->org, 'Client Atlas');
        DB::table('sales_orders')->where('id', $this->order->id)->update(['customer_id' => $customer->id]);

        return (int) $customer->id;
    }

    private function opening(string $amount): void
    {
        DB::table('financial_account_opening_positions')->insert([
            'organization_id' => $this->org->id, 'financial_account_id' => $this->account->id, 'effective_date' => '2026-01-01',
            'amount' => $amount, 'currency_code' => 'MAD', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function obligation(string $category, string $label, string $amount, string $due, string $currency = 'MAD'): void
    {
        app(ManageFinanceObligationAction::class)->create($this->owner, $this->org, [
            'store_id' => null, 'category' => $category, 'label' => $label, 'supplier_id' => null, 'beneficiary_name' => $label,
            'reference' => null, 'due_date' => $due, 'planned_amount' => $amount, 'currency_code' => $currency,
            'planned_payment_method' => 'bank_transfer', 'preferred_financial_account_id' => null, 'notes' => null,
        ]);
    }

    // ---- 1. Treasury authorization ----------------------------------------------------------------------------------------------

    public function test_obligations_without_bank_permission_never_reveal_the_balance_through_the_forecast(): void
    {
        $this->opening('7777.0000');
        $this->obligation('supplier', 'Atlas', '300.0000', now()->toDateString());
        $reader = $this->member(['finance.view', 'finance.monthly_situation.view']);

        $response = $this->actingAs($reader)->get(route('finance.index'))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('overview.cash', null)
            ->where('overview.forecast.remaining_outflows', '300.0000')
            ->where('overview.forecast.projected', null)
            ->where('overview.forecast.shortage', null));
        $this->assertStringNotContainsString('7777', $response->getContent(), 'no restricted balance, total or difference in the payload');
        $this->assertStringNotContainsString('7477', $response->getContent(), 'balance − outflows is derived from the balance');

        $workspace = $this->actingAs($reader)->get('/finance/espaces/tresorerie')->assertOk();
        $workspace->assertInertia(fn (Assert $page) => $page->where('accounts', null)
            ->where('estimate.remaining_outflows', '300.0000')->where('estimate.projected', null));
        $this->assertStringNotContainsString('7777', $workspace->getContent());
        $this->assertStringNotContainsString('7477', $workspace->getContent());
    }

    public function test_with_both_permissions_the_projection_is_balance_minus_outflows(): void
    {
        $this->opening('1000.0000');
        $this->obligation('supplier', 'Atlas', '300.0000', now()->toDateString());
        $both = $this->member(['finance.view', 'finance.monthly_situation.view', 'financial_accounts.view']);

        $this->actingAs($both)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.forecast.projected', '700.0000')->where('overview.forecast.shortage', '0.0000'));
        $this->actingAs($both)->get('/finance/espaces/tresorerie')->assertInertia(fn (Assert $page) => $page
            ->where('estimate.projected', '700.0000'));
    }

    // ---- 2. Customer balances ---------------------------------------------------------------------------------------------------

    public function test_opening_balances_are_a_separate_line_included_in_the_total_to_collect(): void
    {
        $customerId = $this->customerOnOrder();
        DB::table('customer_opening_balances')->insert([
            'organization_id' => $this->org->id, 'customer_id' => $customerId, 'effective_date' => '2026-01-01', 'amount' => '120.0000',
            'currency_code' => 'MAD', 'reference' => 'OB-1', 'reason' => 'Reprise', 'status' => 'posted', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_opening_balances')->insert([
            'organization_id' => $this->org->id, 'customer_id' => $customerId, 'effective_date' => '2026-01-01', 'amount' => '40.0000',
            'currency_code' => 'EUR', 'reference' => 'OB-2', 'reason' => 'Reprise EUR', 'status' => 'posted', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.positions.customers.outstanding', '500.0000')
            ->where('overview.positions.customers.opening_debt', ['EUR' => '40.0000', 'MAD' => '120.0000'])
            ->where('overview.positions.customers.total_to_collect', ['EUR' => '40.0000', 'MAD' => '620.0000']));

        // A store filter cannot attribute an organization-wide opening balance: it is withheld, not guessed.
        $this->actingAs($this->owner)->get(route('finance.index', ['store_id' => $this->store->id]))->assertInertia(fn (Assert $page) => $page
            ->where('overview.positions.customers.opening_debt', null)->where('overview.positions.customers.total_to_collect', null)
            ->where('overview.positions.customers.opening_store_scoped', true));
    }

    public function test_a_payment_promise_never_removes_the_contractual_overdue_debt(): void
    {
        $customerId = $this->customerOnOrder();
        DB::table('sales_orders')->where('id', $this->order->id)->update(['due_date' => now()->subDays(10)->toDateString()]);
        DB::table('customer_payment_promises')->insert([
            'organization_id' => $this->org->id, 'customer_id' => $customerId, 'sales_order_id' => $this->order->id,
            'promised_date' => now()->addDays(10)->toDateString(), 'amount' => '500.0000', 'currency_code' => 'MAD', 'status' => 'open',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.positions.customers.overdue', '500.0000')          // contractual: still late
            ->where('overview.positions.customers.expected_overdue', '0.0000')   // forecast: promised for later
            ->where('overview.positions.customers.promised_later', '500.0000')
            ->where('overview.positions.customers.upcoming_30d', '500.0000'));
    }

    // ---- 3. Supplier balances and expenses --------------------------------------------------------------------------------------

    public function test_supplier_debt_is_split_by_due_date_and_separate_from_other_charges(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(14));
        $this->obligation('supplier', 'Late', '100.0000', now()->subDays(5)->toDateString());
        $this->obligation('supplier', 'ThisMonth', '200.0000', now()->endOfMonth()->toDateString());
        $this->obligation('supplier', 'NextMonth', '400.0000', now()->addMonthNoOverflow()->startOfMonth()->addDays(3)->toDateString());
        $this->obligation('supplier', 'Later', '800.0000', now()->addMonthsNoOverflow(3)->toDateString());
        $this->obligation('supplier', 'EUR bill', '50.0000', now()->addMonthNoOverflow()->startOfMonth()->toDateString(), 'EUR');
        $this->obligation('rent', 'Loyer', '3000.0000', now()->subDays(2)->toDateString());

        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.positions.suppliers.suppliers.total', ['EUR' => '50.0000', 'MAD' => '1500.0000'])
            ->where('overview.positions.suppliers.suppliers.overdue', '100.0000')
            ->where('overview.positions.suppliers.suppliers.this_month', '200.0000')
            ->where('overview.positions.suppliers.suppliers.next_month', ['EUR' => '50.0000', 'MAD' => '400.0000'])
            ->where('overview.positions.suppliers.suppliers.later', '800.0000')
            // The rent is an operating charge: never labelled supplier debt, never inside the supplier overdue.
            ->where('overview.positions.suppliers.charges.total', '3000.0000')
            ->where('overview.positions.suppliers.charges.overdue', '3000.0000'));
    }

    public function test_the_expenses_register_carries_the_same_supplier_debt_breakdown(): void
    {
        $this->obligation('supplier', 'Later', '800.0000', now()->addMonthsNoOverflow(3)->toDateString());

        $this->actingAs($this->owner)->get(route('finance.expenses'))->assertInertia(fn (Assert $page) => $page
            ->where('supplierDebt.suppliers.total', '800.0000')->where('supplierDebt.suppliers.later', '800.0000'));
    }

    // ---- 4. Export gate ---------------------------------------------------------------------------------------------------------

    public function test_the_disbursements_sheet_needs_view_and_export_on_every_entry_point(): void
    {
        $guard = app(FinanceAccessGuard::class);
        $viewOnly = $this->member(['finance.export', 'finance.monthly_situation.view']);
        $exportOnly = $this->member(['finance.export', 'finance.monthly_situation.export']);
        $both = $this->member(['finance.export', 'finance.monthly_situation.view', 'finance.monthly_situation.export']);

        $this->assertFalse($guard->mayExportDisbursements($viewOnly, $this->org));
        $this->assertFalse($guard->mayExportDisbursements($exportOnly, $this->org));
        $this->assertTrue($guard->mayExportDisbursements($both, $this->org));

        // Legacy and new entry points all go through the same guard: none may call the sheet with a bare view permission.
        foreach (['FinanceExportController', 'FinanceAccountingPackageController'] as $controller) {
            $source = (string) file_get_contents(base_path("app/Http/Controllers/Finance/{$controller}.php"));
            $this->assertStringContainsString('mayExportDisbursements', $source, $controller);
            $this->assertStringNotContainsString("hasPermission(\$organization, 'finance.monthly_situation.view'));", $source, $controller);
        }
    }
}
