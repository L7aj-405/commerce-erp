<?php

namespace Tests\Feature\Finance;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\CustomerCollectionForecast;
use App\Services\Finance\CustomerReminderTemplates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/**
 * UX-22 — the receivables workspace: work queue (search / status / sort / customers view), forecast bucket drill-down that reconciles
 * with its bucket, localized reminders, credit-monitoring states. Business date (today): 2026-11-24.
 */
class ReceivablesWorkspaceTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private FinancialAccount $account;

    /** @var array<string, Customer> */
    private array $customers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-24 12:00:00');
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->account = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['cash', 'bank_transfer', 'card', 'cheque']]);
        foreach (['Atlas', 'Bravo', 'Cedre'] as $name) {
            $this->customers[$name] = $this->createCustomer($this->org, $name);
        }
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(string $customer, string $total, ?string $due, ?string $number = null): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->customers[$customer], ['sale_date' => '2026-11-01']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => $due] + ($number ? ['order_number' => $number] : []));

        return $order->fresh();
    }

    /** Atlas: overdue 20 d + 4000 paid of 10000; Bravo: due in 3 days; Cedre: undated. */
    private function scenario(): array
    {
        $a = $this->order('Atlas', '10000.0000', '2026-11-04', 'SO-A');
        $this->recordPayment($this->owner, $a, $this->account, '4000.0000', ['payment_date' => '2026-11-10']);
        $a2 = $this->order('Atlas', '500.0000', '2026-11-20', 'SO-A2');
        $b = $this->order('Bravo', '2000.0000', '2026-11-27', 'SO-B');
        $c = $this->order('Cedre', '1500.0000', null, 'SO-C');

        return compact('a', 'a2', 'b', 'c');
    }

    private function props(array $query = []): array
    {
        return $this->get(route('finance.clients.receivables', $query + ['section' => 'receivables']))->assertOk()->viewData('page')['props'];
    }

    public function test_queue_kpis_are_sums_of_dated_portions_and_equal_the_authoritative_total(): void
    {
        $this->scenario();
        $props = $this->props();
        $k = $props['queue']['kpis']['MAD'];

        $this->assertSame('10000.0000', $props['total'], '6000 + 500 + 2000 + 1500 is the register total');
        $this->assertSame($props['total'], $k['total']);
        $this->assertSame('6500.0000', $k['overdue']);
        $this->assertSame('2000.0000', $k['week']);
        $this->assertSame('1500.0000', $k['undated']);
        $this->assertSame($k['total'], bcadd(bcadd($k['overdue'], $k['week'], 4), bcadd($k['later'], $k['undated'], 4), 4), 'buckets add up to the total, nothing counted twice');
        $this->assertSame(2, $k['overdue_orders']);
        $this->assertFalse($props['queue']['truncated']);
    }

    public function test_customers_view_puts_the_customer_to_chase_first_and_aggregates_orders(): void
    {
        $this->scenario();
        $rows = $this->props()['queue']['customers']['data'];

        $this->assertSame(['Atlas', 'Bravo', 'Cedre'], array_column($rows, 'customer'), 'priority: oldest overdue first, then upcoming, then undated');
        $this->assertSame(['overdue', 'upcoming', 'undated'], array_column($rows, 'status'));
        $this->assertSame('6500.0000', $rows[0]['outstanding']);
        $this->assertSame(2, $rows[0]['orders']);
        $this->assertSame(20, $rows[0]['overdue_days']);
        $this->assertSame('0.0000', $rows[2]['amounts']['overdue'], 'an undated balance is never overdue');
    }

    public function test_search_status_sort_and_counts(): void
    {
        $this->scenario();

        $byOrder = $this->props(['view' => 'orders', 'search' => 'SO-B']);
        $this->assertSame(['SO-B'], array_column($byOrder['orders']['data'], 'order_number'));
        $this->assertSame(['Atlas'], array_column($this->props(['search' => 'atl'])['queue']['customers']['data'], 'customer'));

        $overdue = $this->props(['view' => 'orders', 'status' => 'overdue']);
        $this->assertEqualsCanonicalizing(['SO-A', 'SO-A2'], array_column($overdue['orders']['data'], 'order_number'));
        $this->assertSame(3, $overdue['queue']['counts']['customers']['all']);
        $this->assertSame(['all' => 4, 'overdue' => 2, 'upcoming' => 1, 'undated' => 1, 'promised' => 0], $overdue['queue']['counts']['orders']);

        $byAmount = $this->props(['view' => 'orders', 'sort' => 'outstanding', 'dir' => 'desc'])['orders']['data'];
        $this->assertSame(['SO-A', 'SO-B', 'SO-C', 'SO-A2'], array_column($byAmount, 'order_number'));
        $byDue = $this->props(['view' => 'orders', 'sort' => 'due'])['orders']['data'];
        $this->assertSame(['SO-A', 'SO-A2', 'SO-B', 'SO-C'], array_column($byDue, 'order_number'), 'earliest due first, undated last');
        $byAge = $this->props(['view' => 'orders', 'sort' => 'age'])['orders']['data'];
        $this->assertSame('SO-A', $byAge[0]['order_number']);
    }

    public function test_open_promises_and_followups_are_exposed_and_filterable(): void
    {
        $s = $this->scenario();
        DB::table('customer_payment_promises')->insert(['organization_id' => $this->org->id, 'customer_id' => $this->customers['Atlas']->id, 'sales_order_id' => $s['a']->id,
            'promised_date' => '2026-11-30', 'amount' => '1000.0000', 'currency_code' => 'MAD', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $rows = $this->props(['view' => 'orders', 'status' => 'promised'])['orders']['data'];
        $this->assertSame(['SO-A'], array_column($rows, 'order_number'));
        $this->assertSame('2026-11-30', $rows[0]['promise_date']);
        $this->assertSame(1, $this->props()['queue']['counts']['customers']['promised']);
    }

    public function test_the_queue_is_tenant_isolated_and_permissioned(): void
    {
        $this->scenario();
        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner, 'Autre société');
        $otherStore = $this->createStore($other, $otherOwner);
        $this->activate($otherOwner, $other, $otherStore);
        $this->actingAs($otherOwner);
        $props = $this->props();
        $this->assertSame('0.0000', $props['total']);
        $this->assertSame([], $props['queue']['customers']['data']);

        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->org, $viewer, ['sales_orders.view'], 'active', 'V1');
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->org, $this->store);
        $this->actingAs($viewer)->get(route('finance.clients.receivables'))->assertForbidden();
    }

    public function test_queue_query_count_does_not_grow_with_the_number_of_orders(): void
    {
        $this->order('Atlas', '100.0000', '2026-11-04');
        $this->props(['view' => 'orders']); // warm-up: first-request tenant/security lookups are cached afterwards
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->props(['view' => 'orders']);
        $small = count(DB::getQueryLog());
        foreach (range(1, 12) as $i) {
            $this->order(['Atlas', 'Bravo', 'Cedre'][$i % 3], '100.0000', $i % 2 ? '2026-11-04' : null);
        }
        DB::flushQueryLog();
        $this->props(['view' => 'orders']);
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($small, $large, 'batched: the query count does not depend on the number of orders');
    }

    public function test_forecast_bucket_details_reconcile_with_the_bucket_and_nothing_is_counted_twice(): void
    {
        $s = $this->scenario();
        // Bravo: a 2-installment schedule on SO-B (2000: 800 overdue-free later) ; Atlas SO-A2 has a promise instead of its due date.
        foreach ([[1, '2026-11-26', '800.0000'], [2, '2026-12-20', '1200.0000']] as [$seq, $date, $amount]) {
            DB::table('customer_payment_installments')->insert(['organization_id' => $this->org->id, 'customer_id' => $this->customers['Bravo']->id, 'sales_order_id' => $s['b']->id,
                'sequence' => $seq, 'due_date' => $date, 'amount' => $amount, 'currency_code' => 'MAD', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('customer_payment_promises')->insert(['organization_id' => $this->org->id, 'customer_id' => $this->customers['Atlas']->id, 'sales_order_id' => $s['a2']->id,
            'promised_date' => '2026-11-29', 'amount' => '300.0000', 'currency_code' => 'MAD', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        // A pending instrument for Cedre: information only, never added to a bucket.
        DB::table('customer_payment_instruments')->insert(['organization_id' => $this->org->id, 'store_id' => $this->store->id, 'customer_id' => $this->customers['Cedre']->id, 'financial_account_id' => $this->account->id,
            'type' => 'cheque', 'instrument_number' => 'CH-1', 'amount' => '1500.0000', 'currency_code' => 'MAD', 'received_date' => '2026-11-20', 'state' => 'received', 'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        $plan = app(CustomerCollectionForecast::class)->build($this->org, null, Carbon::parse('2026-11-24'), null, true);
        $buckets = $plan['by_currency']['MAD'];

        foreach (CustomerCollectionForecast::BUCKETS as $bucket) {
            $sum = collect($plan['details'])->where('bucket', $bucket)->reduce(fn ($c, $d) => bcadd($c, $d['amount'], 4), '0.0000');
            $this->assertSame($buckets[$bucket], $sum, "details of {$bucket} add up to the bucket");
        }
        $everything = collect($buckets)->reduce(fn ($c, $v) => bcadd($c, $v, 4), '0.0000');
        $this->assertSame('10000.0000', $everything, 'every open balance counted exactly once; the 1500 cheque is NOT added on top');
        $this->assertSame(['count' => 1, 'amount' => '1500.0000'], $plan['instrument_totals']['MAD']);

        // Page: only the requested bucket's rows are returned, with the same sums.
        $page = $this->get(route('finance.clients.receivables', ['section' => 'forecasts', 'bucket' => 'w1']))->assertOk()->viewData('page')['props']['forecast'];
        $this->assertSame('w1', $page['details']['bucket']);
        $this->assertSame($page['by_currency']['MAD']['w1'], $page['details']['sums']['MAD']);
        $this->assertContains('installment', array_column($page['details']['rows'], 'source'));
        $this->assertContains('promise', array_column($page['details']['rows'], 'source'));
        $this->assertSame([], $this->get(route('finance.clients.receivables', ['section' => 'forecasts']))->viewData('page')['props']['forecast']['details']['rows']);
    }

    public function test_reminder_messages_use_localized_money_and_dates_without_changing_the_data(): void
    {
        $this->order('Atlas', '4299.0000', '2026-11-04');
        $templates = app(CustomerReminderTemplates::class);

        $fr = $templates->render($this->org, 'overdue', 'fr', ['customer' => 'Atlas', 'organization' => 'Org', 'amount' => '4299.0000', 'currency' => 'MAD', 'due_date' => '2026-11-04', 'oldest_days' => 20]);
        $this->assertStringContainsString("4\u{00A0}299,00 DH", $fr);
        $this->assertStringContainsString('04/11/2026', $fr);
        $this->assertStringNotContainsString('4299.0000', $fr);
        $this->assertStringNotContainsString('MAD', $fr);
        $ar = $templates->render($this->org, 'overdue', 'ar', ['customer' => 'Atlas', 'organization' => 'Org', 'amount' => '4299.0000', 'currency' => 'MAD', 'due_date' => '2026-11-04', 'oldest_days' => 20]);
        $this->assertStringContainsString("4\u{00A0}299,00 DH", $ar);
        $this->assertSame('1,50 EUR', str_replace("\u{00A0}", ' ', CustomerReminderTemplates::formatAmount('1.5')).' EUR');

        $preview = $this->getJson(route('finance.clients.reminders.preview', ['customer_id' => $this->customers['Atlas']->id, 'template' => 'overdue', 'language' => 'fr']))->assertOk();
        $this->assertStringContainsString("4\u{00A0}299,00 DH", $preview->json('message'));
        $this->assertSame('4299.0000', $preview->json('amount'), 'the raw amount stays available to the page');
        $this->assertSame("4\u{00A0}299,00", $preview->json('amount_formatted'));
    }

    public function test_credit_monitoring_is_disabled_incomplete_or_enabled_and_never_looks_healthy_by_default(): void
    {
        $page = fn () => $this->get(route('finance.clients.credit'))->assertOk()->viewData('page')['props']['monitoring'];

        $this->assertSame(['state' => 'disabled', 'mode' => 'off', 'monitored' => 0, 'enabled_without_limit' => 0], $page());

        $this->org->settings = array_replace_recursive($this->org->settings ?? [], ['customer_credit' => ['enforcement' => 'warn']]);
        $this->org->save();
        $this->assertSame('incomplete', $page()['state'], 'enforcement on but nobody has a limit');

        DB::table('customer_financial_terms')->insert(['organization_id' => $this->org->id, 'customer_id' => $this->customers['Atlas']->id, 'credit_enabled' => true, 'credit_limit' => '5000.0000',
            'policy' => 'warn', 'financial_status' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
        $enabled = $page();
        $this->assertSame(['enabled', 'warn', 1], [$enabled['state'], $enabled['mode'], $enabled['monitored']]);
    }

    public function test_credit_exception_authorization_is_unchanged_whatever_the_page_shows(): void
    {
        // The page hides the grant form while enforcement is off, but the endpoint keeps its own permission check and audit.
        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->org, $viewer, ['finance.view'], 'active', 'V2');
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->org, $this->store);
        $this->actingAs($viewer)->post(route('finance.clients.credit.exception'), ['customer_id' => $this->customers['Atlas']->id, 'authorized_amount' => '100.0000', 'reason' => 'Test exception'])->assertForbidden();
        $this->assertSame(0, DB::table('customer_credit_exceptions')->count());
    }
}
