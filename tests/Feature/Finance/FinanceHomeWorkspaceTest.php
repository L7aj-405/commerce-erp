<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\ManageCustomerInstrumentAction;
use App\Actions\Finance\Customers\ManageCustomerOpeningBalanceAction;
use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\CustomerFinanceDashboard;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/**
 * UX-R05 — the Finance clients Accueil. It adds NO calculation: every figure is the output of an authoritative service. These tests
 * pin the three things a home page can get wrong: the buckets must add up to the headline, currencies must never be added or ranked
 * against each other, and a figure that is not in the total must be declared rather than silently dropped.
 */
class FinanceHomeWorkspaceTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private FinancialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->account = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['cash', 'bank_transfer', 'card', 'cheque']]);
        $this->actingAs($this->owner);
    }

    /** A confirmed, not yet invoiced order. `$dueInDays`: null = no due date; negative = already late. */
    private function order(Customer $customer, string $total, ?int $dueInDays = null, string $currency = 'MAD'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => now()->subDays(30)->toDateString(), 'currency_code' => $currency]);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        // Confirmation gives the order a default due date: set it explicitly (null = genuinely undated).
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => $dueInDays === null ? null : now()->addDays($dueInDays)->toDateString()]);

        return $order->fresh();
    }

    private function pay(Customer $customer, SalesOrder $order, string $amount): Payment
    {
        return app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
            'financial_account_id' => $this->account->id, 'method' => 'bank_transfer', 'amount' => $amount, 'payment_date' => now()->toDateString(),
            'allocations' => [['sales_order_id' => $order->id, 'amount' => $amount]],
        ], (string) Str::uuid());
    }

    /** @return array<string, mixed> */
    private function dashboard(?Store $store = null): array
    {
        return app(CustomerFinanceDashboard::class)->build($this->org->fresh(), FinancePeriod::current($this->org), $store);
    }

    public function test_overdue_upcoming_and_undated_add_up_to_the_headline_and_come_from_the_aging_report(): void
    {
        $a = $this->createCustomer($this->org, 'Atlas');
        $b = $this->createCustomer($this->org, 'Bravo');
        $this->order($a, '1000.0000', -10);   // dated, already late
        $this->order($a, '400.0000', 20);     // dated, not yet due
        $this->order($b, '300.0000');         // no due date: neither late nor upcoming

        $balances = $this->dashboard()['balances']['by_currency']['MAD'];
        $aging = app(CustomerAgingReport::class)->build($this->org, null, Carbon::today())['totals']['MAD'];

        $this->assertSame('1000.0000', $balances['overdue']);
        $this->assertSame('400.0000', $balances['upcoming']);
        $this->assertSame('300.0000', $balances['undated']);
        $this->assertSame('1700.0000', $balances['total']);
        $this->assertSame($balances['total'], Decimal::add(Decimal::add($balances['overdue'], $balances['upcoming']), $balances['undated']), 'the three buckets are the headline, nothing counted twice or left out');
        $this->assertSame($aging['not_due'], $balances['upcoming'], 'upcoming is the aging report band, not a subtraction');
        $this->assertSame($aging['total'], $balances['total']);
    }

    public function test_the_work_list_ranks_customers_inside_each_currency_and_never_across_currencies(): void
    {
        $small = $this->createCustomer($this->org, 'Petit MAD');
        $big = $this->createCustomer($this->org, 'Gros MAD');
        $euro = $this->createCustomer($this->org, 'Client EUR');
        $this->order($small, '100.0000', -5);
        $this->order($big, '5000.0000', -5);
        $this->order($euro, '9000.0000', -5, 'EUR');

        $work = $this->dashboard()['work'];

        $this->assertSame(['EUR', 'MAD'], array_keys($work['overdue_customers']));
        $this->assertSame(2, $work['overdue_customers']['MAD']['count']);
        $this->assertSame(['Gros MAD', 'Petit MAD'], array_column($work['overdue_customers']['MAD']['top'], 'customer'), 'MAD customers ranked by their own overdue');
        $this->assertSame(['Client EUR'], array_column($work['overdue_customers']['EUR']['top'], 'customer'), '9 000 EUR is not ranked above 5 000 MAD');
        $balances = $this->dashboard()['balances']['by_currency'];
        $this->assertSame('5100.0000', $balances['MAD']['total']);
        $this->assertSame('9000.0000', $balances['EUR']['total'], 'currencies are separate lines, never one total');
    }

    public function test_a_customer_holding_several_currencies_is_counted_in_each_currency_and_never_added_across_them(): void
    {
        $plain = $this->createCustomer($this->org, 'Client simple');
        $mixed = $this->createCustomer($this->org, 'Client multi-devises');
        $this->order($plain, '500.0000', -3);
        $this->order($mixed, '200.0000', -3);
        $this->order($mixed, '80.0000', -3, 'EUR');   // same customer, second currency

        $d = $this->dashboard();

        $this->assertSame(1, $d['balances']['multi_currency_customers'], 'the page can say that a customer appears in several currencies');
        $this->assertSame('700.0000', $d['balances']['by_currency']['MAD']['total'], 'the multi-currency customer is IN the MAD total (200), not dropped');
        $this->assertSame('80.0000', $d['balances']['by_currency']['EUR']['total'], 'and in the EUR total, separately: 80 EUR is never added to MAD');
        $this->assertEqualsCanonicalizing(['Client simple', 'Client multi-devises'], array_column($d['work']['overdue_customers']['MAD']['top'], 'customer'));
        $this->assertSame(['Client multi-devises'], array_column($d['work']['overdue_customers']['EUR']['top'], 'customer'));
    }

    public function test_accueil_clients_and_aging_agree_for_a_multi_currency_customer(): void
    {
        $mixed = $this->createCustomer($this->org, 'Client multi-devises');
        $this->order($mixed, '200.0000', -3);
        $this->order($mixed, '80.0000', 10, 'EUR');
        $aging = app(CustomerAgingReport::class)->build($this->org, null, Carbon::today());
        $position = app(CustomerFinancialPositionService::class)->forCustomers($this->org->fresh(), [$mixed->id], $this->owner)[$mixed->id];

        $this->assertNull($position['total_to_collect'], 'the scalar stays absent for a multi-currency customer: never summed, never zero');
        $this->assertSame('200.0000', $position['by_currency']['MAD']['total_to_collect']);
        $this->assertSame('80.0000', $position['by_currency']['EUR']['total_to_collect']);
        $this->assertSame('200.0000', $aging['totals']['MAD']['total']);
        $this->assertSame('80.0000', $aging['totals']['EUR']['total']);
        $this->assertSame('200.0000', $position['by_currency']['MAD']['overdue']);
        $this->assertSame('200.0000', $aging['totals']['MAD']['overdue']);
        $this->assertSame(['EUR', 'MAD'], collect($aging['rows'])->pluck('currency_code')->sort()->values()->all());
        $this->assertTrue(collect($aging['rows'])->every(fn ($r) => $r['multi_currency'] === true));
    }

    public function test_opening_balance_debt_is_shown_apart_and_reconciles_the_register_with_the_aging_report(): void
    {
        $customer = $this->createCustomer($this->org, 'Historique');
        $this->order($customer, '400.0000', -2);
        app(ManageCustomerOpeningBalanceAction::class)->record($this->owner, $customer, [
            'effective_date' => now()->subMonth()->toDateString(), 'amount' => '250.0000', 'currency_code' => 'MAD', 'reference' => 'OUV-1', 'reason' => 'Reprise',
        ]);
        $creditor = $this->createCustomer($this->org, 'Créditeur');
        app(ManageCustomerOpeningBalanceAction::class)->record($this->owner, $creditor, [
            'effective_date' => now()->subMonth()->toDateString(), 'amount' => '-90.0000', 'currency_code' => 'MAD', 'reference' => 'OUV-2', 'reason' => 'Reprise',
        ]);

        $balances = $this->dashboard()['balances'];
        $position = app(CustomerFinancialPositionService::class)->forCustomers($this->org->fresh(), [$customer->id], $this->owner)[$customer->id];

        $this->assertSame('400.0000', $balances['by_currency']['MAD']['total'], 'the aging buckets never contain opening balances');
        $this->assertSame(['MAD' => '250.0000'], $balances['opening_by_currency'], 'debt only: what the organization owes another customer is not netted');
        $this->assertSame('650.0000', $position['total_to_collect'], 'headline + opening = the register total');
    }

    public function test_the_accueil_drill_downs_open_the_dataset_behind_each_indicator(): void
    {
        $customer = $this->createCustomer($this->org, 'Atlas');
        $order = $this->order($customer, '800.0000', -2);
        DB::table('customer_payment_promises')->insert(['organization_id' => $this->org->id, 'customer_id' => $customer->id, 'sales_order_id' => $order->id, 'promised_date' => now()->toDateString(),
            'amount' => '100.0000', 'currency_code' => 'MAD', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        app(ManageCustomerInstrumentAction::class)->receive($this->owner, $customer, [
            'type' => 'cheque', 'instrument_number' => 'CHQ-1', 'issuing_bank' => 'BMCE', 'amount' => '450.0000', 'received_date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(), 'financial_account_id' => $this->account->id,
        ], (string) Str::uuid());
        $props = fn (string $url) => $this->get($url)->assertOk()->viewData('page')['props'];
        $d = $this->dashboard();

        // Promises → the reminders section, which lists the open promises.
        $this->assertCount($d['work']['promises']['open'], $props('/finance/clients/creances?section=reminders')['reminders']['promises']);
        // Pending instruments → the instrument register restricted to the same pending states.
        $instruments = $props('/finance/clients/instruments?section=dues');
        $this->assertSame($d['current_state']['pending_instruments']['MAD'], $instruments['totals'][0]['total']);
        // Overdue / upcoming / undated → the aging report, same total.
        $this->assertSame($d['balances']['by_currency']['MAD']['total'], $props('/finance/clients/creances?section=aging')['aging']['totals']['MAD']['total']);
        // Refunds owed and monthly sales destinations exist and answer for the same organization.
        $props('/finance/clients/encaissements?section=refunds&view=obligations');
        $props('/finance/ventes');
    }

    public function test_open_promises_are_counted_for_the_organization_only_and_due_ones_apart(): void
    {
        $customer = $this->createCustomer($this->org, 'Atlas');
        $order = $this->order($customer, '800.0000', -2);
        $stranger = User::factory()->create();
        $otherOrg = $this->createOrganization($stranger);
        $otherCustomer = $this->createCustomer($otherOrg, 'Intrus');
        $promise = fn (int $organization, int $cust, string $date, string $status = 'open') => DB::table('customer_payment_promises')->insert([
            'organization_id' => $organization, 'customer_id' => $cust, 'sales_order_id' => $organization === $this->org->id ? $order->id : null, 'promised_date' => $date,
            'amount' => '100.0000', 'currency_code' => 'MAD', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $promise($this->org->id, $customer->id, now()->subDay()->toDateString());      // due (past)
        $promise($this->org->id, $customer->id, now()->toDateString());                // due (today)
        $promise($this->org->id, $customer->id, now()->addDays(5)->toDateString());    // open, not due
        $promise($this->org->id, $customer->id, now()->subDays(3)->toDateString(), 'kept'); // not open
        $promise($otherOrg->id, $otherCustomer->id, now()->subDay()->toDateString());  // another organization

        $this->assertSame(['open' => 3, 'due' => 2, 'without_order' => 0], $this->dashboard()['work']['promises']);

        // A promise with no order has no store: under a store filter it is not attributed to the store, and is reported apart.
        DB::table('customer_payment_promises')->insert(['organization_id' => $this->org->id, 'customer_id' => $customer->id, 'sales_order_id' => null, 'promised_date' => now()->subDay()->toDateString(),
            'amount' => '50.0000', 'currency_code' => 'MAD', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['open' => 4, 'due' => 3, 'without_order' => 0], $this->dashboard()['work']['promises'], 'all stores: counted');
        $this->assertSame(['open' => 3, 'due' => 2, 'without_order' => 1], $this->dashboard($this->store)['work']['promises'], 'store filter: the order-less promise is declared, not lost');

        // The reminders list follows the same attribution and keeps the order-less promise visible.
        $listed = fn (int $storeId) => count($this->get('/finance/clients/creances?section=reminders&store_id='.$storeId)->assertOk()->viewData('page')['props']['reminders']['promises']);
        $this->assertSame(4, $listed($this->store->id));
        $this->assertSame(1, $listed($this->createStore($this->org, $this->owner)->id), 'only the order-less promise belongs to no store');
    }

    public function test_another_organizations_balances_never_reach_this_dashboard(): void
    {
        $customer = $this->createCustomer($this->org, 'Atlas');
        $this->order($customer, '250.0000', -1);
        $stranger = User::factory()->create();
        $otherOrg = $this->createOrganization($stranger);
        $otherStore = $this->createStore($otherOrg, $stranger);
        $this->activate($stranger, $otherOrg, $otherStore);
        $otherCustomer = $this->createCustomer($otherOrg, 'Intrus');
        $otherOrder = $this->createDraftOrder($stranger, $otherOrg, $otherStore, $otherCustomer, ['sale_date' => now()->subDays(30)->toDateString()]);
        $this->addCustomLine($stranger, $otherOrder, ['unit_price_excl_tax' => '9999.0000']);
        app(ConfirmSalesOrderAction::class)->execute($stranger, $otherOrder);
        $this->actingAs($this->owner);
        $this->activate($this->owner, $this->org, $this->store);

        $d = $this->dashboard();

        $this->assertSame('250.0000', $d['balances']['by_currency']['MAD']['total']);
        $this->assertSame(['Atlas'], array_column($d['work']['overdue_customers']['MAD']['top'], 'customer'));
    }

    public function test_the_page_defers_the_invoicing_block_and_exposes_the_permission_flags_it_needs(): void
    {
        $page = $this->get(route('finance.clients.overview'))->assertOk()->viewData('page');

        $this->assertContains('invoicing', collect($page['deferredProps'] ?? [])->flatten()->all());
        $this->assertArrayNotHasKey('invoicing', $page['props'], 'streamed after first paint, not computed in the first response');
        $this->assertTrue($page['props']['can']['receivables']);
        $this->assertArrayHasKey('advances', $page['props']['can']);
        $this->assertArrayHasKey('work', $page['props']['dashboard']);
    }

    public function test_orders_to_invoice_keep_invoiceable_value_and_unbilled_debt_apart_and_prepaid_orders_stay_listed(): void
    {
        $unpaid = $this->createCustomer($this->org, 'Impayé');
        $prepaid = $this->createCustomer($this->org, 'Payé d’avance');
        $this->order($unpaid, '1000.0000', 15);
        $paid = $this->order($prepaid, '600.0000');
        $this->pay($prepaid, $paid, '600.0000');

        $register = app(FinanceUnbilledOrderRegister::class)->register($this->org->fresh(), null);
        $totals = collect($register['indicators'])->firstWhere('currency_code', 'MAD');

        $this->assertSame(2, $register['counts']['all'], 'the fully paid, not yet invoiced order is still an invoicing task');
        $this->assertSame('1600.0000', $totals['net'], 'invoiceable value: both orders');
        $this->assertSame('1000.0000', $totals['outstanding'], 'unbilled DEBT: only the order nobody has paid for');
        $this->assertSame('600.0000', $totals['collected']);
    }
}
