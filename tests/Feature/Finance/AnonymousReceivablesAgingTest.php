<?php

namespace Tests\Feature\Finance;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Exports\Reports\ReceivablesAgingReport;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\CustomerFinanceDashboard;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceReceivablesService;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\DocumentTestCase;

/** UAT-FIX-03 / FIX-03: debt of orders without a customer is stated apart in the aged balance, never lost or double counted. */
class AnonymousReceivablesAgingTest extends DocumentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private FinancialAccount $account;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30 12:00:00'));
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->account = $this->createFinancialAccount($this->org);
        $this->customer = $this->createCustomer($this->org, 'Atlas');
        $this->actingAs($this->owner);
    }

    private function sale(string $total, ?Customer $customer = null, ?int $dueInDays = null, ?Store $store = null): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $store ?? $this->store, $customer);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => $dueInDays === null ? null : now()->addDays($dueInDays)->toDateString()]);

        return $order->fresh();
    }

    /** @return array<string, mixed> */
    private function aging(?Store $store = null): array
    {
        return app(CustomerAgingReport::class)->build($this->org->fresh(), $store, Carbon::today());
    }

    private function exposureTotal(?Store $store = null): string
    {
        return app(FinanceReceivablesService::class)->orderExposureSummaryAsOf($this->org, Carbon::today(), $store)['total'];
    }

    public function test_anonymous_debt_is_stated_apart_and_the_grand_total_reconciles_with_order_exposure(): void
    {
        $this->sale('3000.0000', $this->customer);
        $this->sale('2000.0000');

        $report = $this->aging();

        $this->assertSame('3000.0000', $report['totals']['MAD']['total']);
        $this->assertSame('2000.0000', $report['anonymous_totals']['MAD']['total']);
        $this->assertSame('5000.0000', $report['grand_totals']['MAD']['total']);
        $this->assertSame($this->exposureTotal(), $report['grand_totals']['MAD']['total']);
        $this->assertCount(1, $report['anonymous']);
        $this->assertNull($report['anonymous'][0]['customer_id']);
        $this->assertTrue($report['anonymous'][0]['anonymous']);
        $this->assertSame('Commandes sans client', $report['anonymous'][0]['customer']);
    }

    public function test_customer_rows_and_totals_never_include_the_anonymous_amount(): void
    {
        $this->sale('3000.0000', $this->customer);
        $before = $this->aging();
        $this->sale('2000.0000');
        $after = $this->aging();

        $this->assertSame($before['rows'], $after['rows']);
        $this->assertSame($before['totals'], $after['totals']);
        $this->assertSame(1, $after['total_rows']);
        $this->assertSame([], $before['anonymous']);
        $this->assertSame($before['totals'], $before['grand_totals']);
    }

    public function test_anonymous_partial_and_full_payments(): void
    {
        $partial = $this->sale('2000.0000');
        $paid = $this->sale('700.0000');
        $this->recordPayment($this->owner, $partial, $this->account, '500.0000');
        $this->recordPayment($this->owner, $paid, $this->account, '700.0000');

        $report = $this->aging();

        $this->assertCount(1, $report['anonymous']);
        $this->assertSame('1500.0000', $report['anonymous_totals']['MAD']['total']);
        $this->assertSame('1500.0000', $report['grand_totals']['MAD']['total']);
        $this->assertSame($this->exposureTotal(), $report['grand_totals']['MAD']['total']);
    }

    public function test_a_fully_paid_anonymous_order_produces_no_line(): void
    {
        $order = $this->sale('700.0000');
        $this->recordPayment($this->owner, $order, $this->account, '700.0000');

        $report = $this->aging();

        $this->assertSame([], $report['anonymous']);
        $this->assertSame([], $report['anonymous_totals']);
        $this->assertSame([], $report['grand_totals']);
    }

    public function test_anonymous_debt_lands_in_the_overdue_and_undated_bands(): void
    {
        $this->sale('100.0000', null, -45);
        $this->sale('60.0000');
        $this->sale('40.0000', null, 10);

        $totals = $this->aging()['anonymous_totals']['MAD'];

        $this->assertSame('100.0000', $totals['31_60']);
        $this->assertSame('100.0000', $totals['overdue']);
        $this->assertSame('60.0000', $totals['undated']);
        $this->assertSame('40.0000', $totals['not_due']);
        $this->assertSame('200.0000', $totals['total']);
    }

    public function test_an_invoiced_anonymous_order_is_counted_once_as_an_invoice_receivable(): void
    {
        $order = $this->sale('800.0000');
        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order));
        $this->assertNull($invoice->customer_id);

        $report = $this->aging();

        $this->assertSame([], $report['rows']);
        $this->assertSame('800.0000', $report['anonymous_totals']['MAD']['receivable']);
        $this->assertSame('0.0000', $report['anonymous_totals']['MAD']['unbilled']);
        $this->assertSame('800.0000', $report['grand_totals']['MAD']['total']);
    }

    public function test_another_organization_and_another_store_are_not_counted(): void
    {
        $second = $this->createStore($this->org, $this->owner, 'Second');
        $this->sale('100.0000');
        $this->sale('250.0000', null, null, $second);
        $this->activate($this->owner, $this->org, $this->store);

        $otherOwner = User::factory()->create();
        $otherOrg = $this->createOrganization($otherOwner, 'Other');
        $otherStore = $this->createStore($otherOrg, $otherOwner);
        $foreign = $this->createDraftOrder($otherOwner, $otherOrg, $otherStore);
        $this->addCustomLine($otherOwner, $foreign, ['unit_price_excl_tax' => '9999.0000']);
        app(ConfirmSalesOrderAction::class)->execute($otherOwner, $foreign);
        $this->actingAs($this->owner);

        $this->assertSame('350.0000', $this->aging()['grand_totals']['MAD']['total']);
        $this->assertSame('100.0000', $this->aging($this->store)['anonymous_totals']['MAD']['total']);
        $this->assertSame('250.0000', $this->aging($second)['anonymous_totals']['MAD']['total']);
    }

    public function test_test_mode_anonymous_orders_are_excluded(): void
    {
        $this->sale('100.0000');
        $sandboxOrder = $this->sale('500.0000');
        $sandboxId = DB::table('sandboxes')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Essai', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_orders')->where('id', $sandboxOrder->id)->update(['sandbox_id' => $sandboxId]);

        $this->assertSame('100.0000', $this->aging()['anonymous_totals']['MAD']['total']);
    }

    public function test_dashboard_headline_is_the_grand_total_with_its_split_and_the_work_list_stays_customer_only(): void
    {
        $this->sale('3000.0000', $this->customer, -5);
        $this->sale('2000.0000', null, -5);

        $dashboard = app(CustomerFinanceDashboard::class)->build($this->org->fresh(), FinancePeriod::current($this->org), null);
        $balances = $dashboard['balances']['by_currency']['MAD'];

        $this->assertSame('5000.0000', $balances['total']);
        $this->assertSame($this->aging()['grand_totals']['MAD']['total'], $balances['total']);
        $this->assertSame('3000.0000', $balances['customer_total']);
        $this->assertSame('2000.0000', $balances['anonymous_total']);
        $this->assertSame($balances['total'], Decimal::add($balances['customer_total'], $balances['anonymous_total']));
        $this->assertSame($balances['total'], Decimal::add(Decimal::add($balances['overdue'], $balances['upcoming']), $balances['undated']));
        $this->assertSame('3000.0000', $balances['customer_overdue']);
        $this->assertSame(1, $dashboard['work']['overdue_customers']['MAD']['count']);
        $this->assertSame(['Atlas'], array_column($dashboard['work']['overdue_customers']['MAD']['top'], 'customer'));
    }

    public function test_aging_exports_contain_the_anonymous_line_and_grand_totals(): void
    {
        $this->sale('3000.0000', $this->customer);
        $this->sale('2000.0000');

        $csv = $this->get(route('finance.clients.aging.export', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Atlas', $csv);
        $this->assertStringContainsString('Commandes sans client', $csv);

        $dataset = app(ReceivablesAgingReport::class)->dataset($this->owner, $this->org->fresh(), [], 100);
        $this->assertSame(['Atlas', 'Commandes sans client'], array_column(array_column($dataset->records, 'cells'), 'customer'));
        $this->assertSame('5000.0000', $dataset->totals['MAD']['total']);
    }
}
