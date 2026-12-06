<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Payments\ReversePaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/**
 * UX-20 — the « Règlements » tab is the authoritative customer movement register (search, advances, reversed payments),
 * with receipts, executed refunds and reversals kept apart. Clock: 2026-11-20.
 */
class UnifiedCollectionsTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private FinancialAccount $bank;

    private Customer $atlas;

    private Customer $bravo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00'));
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->bank = $this->createFinancialAccount($this->org, ['type' => 'bank', 'name' => 'Banque', 'code' => 'BNK', 'accepted_methods' => ['cash', 'bank_transfer', 'cheque']]);
        $this->atlas = $this->createCustomer($this->org, 'Atlas Distribution');
        $this->bravo = $this->createCustomer($this->org, 'Bravo Services');
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(Customer $customer, string $total): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    private function advance(Customer $customer, string $amount): Payment
    {
        return app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
            'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer', 'amount' => $amount, 'payment_date' => '2026-11-18', 'allocations' => [],
        ], (string) Str::uuid());
    }

    private function register(array $filters = []): array
    {
        $period = FinancePeriod::fromMonth('2026-11');
        $register = app(FinanceCustomerMovementRegister::class);
        $filters = $register->filters(['direction' => 'in'] + $filters);

        return ['rows' => $register->page($this->org, $period, null, $filters)->items(), 'totals' => $register->totals($this->org, $period, null, $filters)];
    }

    public function test_a_payment_is_found_from_its_reference_customer_or_order_number_and_never_from_another_tenant(): void
    {
        $orderA = $this->order($this->atlas, '1000.0000');
        $paymentA = $this->recordPayment($this->owner, $orderA, $this->bank, '400.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-10']);
        $this->recordPayment($this->owner, $this->order($this->bravo, '500.0000'), $this->bank, '500.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-11']);

        foreach ([$paymentA->payment_number, 'Atlas', $orderA->order_number] as $needle) {
            $found = $this->register(['search' => $needle])['rows'];
            $this->assertCount(1, $found, "search «{$needle}»");
            $this->assertSame($paymentA->payment_number, $found[0]['reference']);
            $this->assertSame($this->atlas->id, $found[0]['customer_id'], 'drill-down target is the customer account');
            $this->assertSame($orderA->id, $found[0]['orders'][0]['id']);
        }
        $this->assertCount(0, $this->register(['search' => 'inexistant-xyz'])['rows']);
        $this->assertCount(2, $this->register()['rows']);

        // Another organization's payment is never reachable, whatever the search.
        $otherOwner = User::factory()->create();
        $otherOrg = $this->createOrganization($otherOwner, 'Other');
        $this->assertCount(0, app(FinanceCustomerMovementRegister::class)->page($otherOrg, FinancePeriod::fromMonth('2026-11'), null, app(FinanceCustomerMovementRegister::class)->filters(['search' => 'Atlas']))->items());
    }

    public function test_unallocated_advances_are_distinguished_and_counted_apart_from_order_collections(): void
    {
        $this->recordPayment($this->owner, $this->order($this->atlas, '300.0000'), $this->bank, '300.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-05']);
        $advance = $this->advance($this->bravo, '200.0000');

        $all = $this->register();
        $this->assertSame('500.0000', $all['totals']['gross']);
        $this->assertSame(2, $all['totals']['in_count']);
        $advances = $this->register(['type' => 'advance']);
        $this->assertSame('200.0000', $advances['totals']['gross']);
        $this->assertSame($advance->payment_number, $advances['rows'][0]['reference']);
        $this->assertSame('200.0000', $advances['rows'][0]['unallocated'], 'received but not allocated to any order');
    }

    public function test_reversed_payments_are_listed_for_information_and_excluded_from_every_total(): void
    {
        $kept = $this->recordPayment($this->owner, $this->order($this->atlas, '300.0000'), $this->bank, '300.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-05']);
        $removed = $this->recordPayment($this->owner, $this->order($this->bravo, '120.0000'), $this->bank, '120.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-06']);
        app(ReversePaymentAction::class)->execute($this->owner, $removed, 'Saisie en double');

        $this->assertSame('300.0000', $this->register()['totals']['gross']);
        $this->assertSame([$kept->payment_number], array_column($this->register()['rows'], 'reference'));

        $reversed = app(FinanceCustomerMovementRegister::class)->reversedPage($this->org, FinancePeriod::fromMonth('2026-11'), null, ['search' => 'Bravo'])->items();
        $this->assertCount(1, $reversed);
        $this->assertSame($removed->payment_number, $reversed[0]['reference']);
        $this->assertStringContainsString('Saisie en double', (string) $reversed[0]['reason']);
    }

    public function test_the_page_serves_the_register_for_settlements_and_keeps_refunds_separate(): void
    {
        $this->recordPayment($this->owner, $this->order($this->atlas, '300.0000'), $this->bank, '300.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-05']);

        $settlements = $this->get('/finance/clients/encaissements?month=2026-11')->assertOk()->viewData('page')['props'];
        $this->assertSame('300.0000', $settlements['registerTotals']['gross']);
        $this->assertSame(1, $settlements['registerTotals']['count']);
        $this->assertCount(1, $settlements['register']['data']);

        $reversedView = $this->get('/finance/clients/encaissements?month=2026-11&status=reversed')->assertOk()->viewData('page')['props'];
        $this->assertSame('reversed', $reversedView['registerFilters']['status']);
        $this->assertCount(0, $reversedView['register']['data']);

        $refunds = $this->get('/finance/clients/encaissements?month=2026-11&section=refunds')->assertOk()->viewData('page')['props'];
        $this->assertNull($refunds['register'], 'refund tab does not load the receipts register');
        $this->assertNotNull($refunds['obligationsTotal'], 'outstanding obligations are reported apart from executed refunds');
        $this->assertSame('0.0000', $refunds['summary']['refunds']);
    }

    public function test_original_nature_is_kept_apart_from_the_current_allocation_state_without_changing_the_historical_type(): void
    {
        $orderA = $this->order($this->atlas, '600.0000');
        $orderB = $this->order($this->atlas, '900.0000');
        $settle = fn (string $amount, array $allocations) => app(RecordCustomerSettlementAction::class)->execute($this->owner, $this->atlas, [
            'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer', 'amount' => $amount, 'payment_date' => '2026-11-12', 'allocations' => $allocations,
        ], (string) Str::uuid());
        $full = $settle('600.0000', [['sales_order_id' => $orderA->id, 'amount' => '600.0000']]);
        $partial = $settle('500.0000', [['sales_order_id' => $orderB->id, 'amount' => '200.0000']]);
        $none = $settle('150.0000', []);
        $direct = $this->recordPayment($this->owner, $this->order($this->bravo, '300.0000'), $this->bank, '300.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-13']);

        $rows = collect($this->register()['rows'])->keyBy('reference');
        $this->assertSame(['customer_settlement', 'allocated', '0.0000'], [$rows[$full->payment_number]['nature'], $rows[$full->payment_number]['allocation_state'], $rows[$full->payment_number]['unallocated']]);
        $this->assertSame(['customer_settlement', 'partial', '300.0000'], [$rows[$partial->payment_number]['nature'], $rows[$partial->payment_number]['allocation_state'], $rows[$partial->payment_number]['unallocated']]);
        $this->assertSame(['customer_settlement', 'unallocated', '150.0000'], [$rows[$none->payment_number]['nature'], $rows[$none->payment_number]['allocation_state'], $rows[$none->payment_number]['unallocated']]);
        $this->assertSame(['order_payment', 'allocated', true, null], [$rows[$direct->payment_number]['nature'], $rows[$direct->payment_number]['allocation_state'], $rows[$direct->payment_number]['pre_invoice'], $rows[$direct->payment_number]['unallocated']], 'received before any invoice: still an order receipt');
        // Accounting-export semantics untouched: the historical type and label keep their meaning.
        $this->assertSame(['advance', 'Avance client'], [$rows[$full->payment_number]['type'], $rows[$full->payment_number]['type_label']]);
        $this->assertSame(['collection', 'Encaissement'], [$rows[$direct->payment_number]['type'], $rows[$direct->payment_number]['type_label']]);
    }

    public function test_reversed_view_applies_the_same_type_method_and_account_filters(): void
    {
        $direct = $this->recordPayment($this->owner, $this->order($this->atlas, '200.0000'), $this->bank, '200.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-05']);
        $settlement = $this->advance($this->bravo, '100.0000');
        $period = FinancePeriod::fromMonth('2026-11');
        app(ReversePaymentAction::class)->execute($this->owner, $direct, 'Erreur');
        app(ReversePaymentAction::class)->execute($this->owner, $settlement, 'Erreur');
        $register = app(FinanceCustomerMovementRegister::class);
        $refs = fn (array $f) => array_column($register->reversedPage($this->org, $period, null, $f)->items(), 'reference');

        $this->assertEqualsCanonicalizing([$direct->payment_number, $settlement->payment_number], $refs([]));
        $this->assertSame([$direct->payment_number], $refs(['type' => 'collection']));
        $this->assertSame([$settlement->payment_number], $refs(['type' => 'advance']));
        $this->assertSame([], $refs(['type' => 'refund']));
        $this->assertSame([], $refs(['method' => 'cash']));
        $this->assertCount(2, $refs(['method' => 'bank_transfer', 'financial_account_id' => $this->bank->id]));
    }

    public function test_register_totals_reconcile_with_the_monthly_report_when_a_refund_leaves_from_another_account(): void
    {
        $cash = $this->createFinancialAccount($this->org, ['type' => 'cash', 'name' => 'Caisse', 'code' => 'CSH', 'accepted_methods' => ['cash']]);
        $order = $this->order($this->atlas, '1000.0000');
        $payment = $this->recordPayment($this->owner, $order, $this->bank, '1000.0000', ['method' => 'bank_transfer', 'payment_date' => '2026-11-03']);
        $this->advance($this->bravo, '250.0000');
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'Africa/Casablanca'));
        $refund = app(RefundPaymentAction::class)->execute($this->owner, $payment, $order, 'Annulation client', $cash->id, 'cash');

        $period = FinancePeriod::fromMonth('2026-11');
        $totals = app(FinanceCustomerMovementRegister::class)->totals($this->org, $period, null);
        $report = app(FinanceMonthlyReportService::class);
        $this->assertSame($report->encaissementsTotal($this->org, $period, null), $totals['gross']);
        $this->assertSame($report->refundsTotal($this->org, $period, null), $totals['refunds']);
        $this->assertSame('1250.0000', $totals['gross']);
        $this->assertSame('1000.0000', $totals['refunds']);
        $this->assertSame('250.0000', $totals['net']);
        $this->assertSame($cash->id, (int) $refund->financial_account_id, 'the refund leaves from the cash account, not the account that received the money');
        $this->assertNotSame($this->bank->id, (int) $refund->financial_account_id);
    }
}
