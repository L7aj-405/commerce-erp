<?php

namespace Tests\Feature\Finance;

use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PaymentTestCase;

/** GF-02: the unified Finance overview — permission-gated blocks, honest missing positions, no cross-currency sums. */
class FinanceOverviewTest extends PaymentTestCase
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

    private function openingPosition(string $amount): void
    {
        DB::table('financial_account_opening_positions')->insert([
            'organization_id' => $this->org->id, 'financial_account_id' => $this->account->id, 'effective_date' => '2026-01-01',
            'amount' => $amount, 'currency_code' => 'MAD', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function outgoing(string $amount, string $currency = 'MAD'): void
    {
        DB::table('finance_outgoing_payments')->insert([
            'organization_id' => $this->org->id, 'store_id' => $this->store->id, 'payment_number' => 'OUT-'.Str::random(6),
            'financial_account_id' => $this->account->id, 'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => $currency,
            'payment_date' => now()->toDateString(), 'status' => 'posted', 'idempotency_key' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_index_renders_the_overview_page(): void
    {
        $this->actingAs($this->owner)->get(route('finance.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Finance/Overview')->has('overview.flows.current')->has('trend'));
    }

    public function test_finance_view_alone_never_receives_balances_or_supplier_data(): void
    {
        $this->openingPosition('1000.0000');
        $this->outgoing('300.0000');
        $viewer = $this->member(['finance.view']);

        $this->actingAs($viewer)->get(route('finance.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.cash', null)
            ->where('overview.positions.suppliers', null)
            ->where('overview.forecast', null)
            ->where('overview.flows.disbursements_visible', false)
            ->where('overview.flows.current.disbursements', null)
            ->where('overview.flows.current.net_movement', null)
            ->whereNot('overview.positions.customers', null));
    }

    public function test_balances_need_financial_accounts_view_and_disbursements_need_the_month_end_permission(): void
    {
        $this->openingPosition('1000.0000');
        $this->outgoing('300.0000');

        $accounts = $this->member(['finance.view', 'financial_accounts.view']);
        $this->actingAs($accounts)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.cash.available', '700.0000')
            ->where('overview.flows.current.disbursements', null)
            ->where('overview.positions.suppliers', null));

        $obligations = $this->member(['finance.view', 'finance.monthly_situation.view']);
        $this->actingAs($obligations)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.cash', null)
            ->where('overview.flows.current.disbursements', '300.0000')
            ->whereNot('overview.positions.suppliers', null));
    }

    public function test_net_cash_movement_is_receipts_minus_disbursements(): void
    {
        $this->openingPosition('1000.0000');
        $this->recordPayment($this->owner, $this->order, $this->account, '200.0000');
        $this->outgoing('300.0000');

        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.flows.current.receipts', '200.0000')
            ->where('overview.flows.current.disbursements', '300.0000')
            ->where('overview.flows.current.net_movement', '-100.0000')
            ->where('overview.cash.available', '900.0000'));
    }

    public function test_an_account_without_an_opening_position_is_unavailable_never_zero(): void
    {
        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.cash.available', null)
            ->where('overview.cash.unconfigured_count', 1));
    }

    public function test_currencies_are_never_added_together(): void
    {
        $this->openingPosition('1000.0000');
        $this->outgoing('300.0000');
        $this->outgoing('50.0000', 'EUR');

        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            ->where('overview.flows.current.disbursements', ['EUR' => '50.0000', 'MAD' => '300.0000']));
    }

    public function test_the_treasury_workspace_separates_pending_instruments_from_available_cash(): void
    {
        $this->openingPosition('1000.0000');
        $this->actingAs($this->owner)->get('/finance/espaces/tresorerie')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Finance/Workspaces/Treasury')
            ->where('accounts.available', ['MAD' => '1000.0000'])
            ->has('pending.incoming')->has('pending.outgoing')->has('upcoming'));
    }

    public function test_the_treasury_workspace_withholds_what_the_member_may_not_read(): void
    {
        $viewer = $this->member(['finance.view', 'financial_accounts.view']);
        $this->actingAs($viewer)->get('/finance/espaces/tresorerie')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pending.outgoing', null)->where('flows.disbursements', null)->where('obligations', null));
    }
}
