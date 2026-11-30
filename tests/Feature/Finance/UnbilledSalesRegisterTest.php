<?php

namespace Tests\Feature\Finance;

use App\Actions\Documents\CancelInvoiceDraftAction;
use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Payments\ReversePaymentAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use App\Services\Fulfillment\FulfillmentEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UnbilledRegisterTestCase;

/** FC-03.2: the register of confirmed sales without an issued invoice, whatever their payment and delivery state. */
class UnbilledSalesRegisterTest extends UnbilledRegisterTestCase
{
    /** @return array<string, array{string, string, string, string}> payment, delivery, expected category, expected delivery status */
    public static function combinations(): array
    {
        $cases = [];
        foreach (['unpaid', 'partial', 'paid'] as $payment) {
            foreach (['none' => 'not_delivered', 'partial' => 'partial', 'full' => 'delivered'] as $delivery => $status) {
                $category = $payment !== 'paid' ? 'to_collect' : ($delivery === 'full' ? 'finalized' : 'to_finalize');
                $cases["{$payment} / {$delivery}"] = [$payment, $delivery, $category, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('combinations')]
    public function test_payment_and_delivery_are_independent_and_categories_exclusive(string $payment, string $delivery, string $category, string $status): void
    {
        $order = $this->sale('100.0000', quantity: '2.0000');
        if ($payment !== 'unpaid') {
            $this->payOrder($order, $payment === 'paid' ? '200.0000' : '50.0000');
        }
        if ($delivery !== 'none') {
            $this->deliver($this->ship($order, $delivery === 'full' ? '2.0000' : '1.0000'));
        }

        $row = $this->row($order);
        $this->assertSame($category, $row['category']);
        $this->assertSame($status, $row['delivery_status']);
        $this->assertSame($payment, $row['payment_status']);
        $this->assertSame('none', $row['invoice_status']);
        $this->assertSame($delivery === 'full' ? '2026-11-06' : null, $row['delivery_date']);
        $this->assertSame($payment === 'paid' ? '2026-11-20' : null, $row['settlement_date']);
        $this->assertSame($category === 'finalized' ? '2026-11-20' : null, $row['finalized_on']);
        foreach (['finalized', 'to_collect', 'to_finalize'] as $other) {
            $this->assertSame($other === $category, isset($this->rows(['u_category' => $other])[$order->order_number]), $other);
        }
    }

    public function test_default_page_lists_paid_and_delivered_sales_that_the_receivables_query_ignores(): void
    {
        $order = $this->sale('640.0000');
        $this->payOrder($order, '640.0000');
        $this->handOver($order);

        $this->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'month' => '2026-11']))->assertOk()->assertInertia(fn ($page) => $page
            ->where('unbilledFilters.category', 'finalized')->where('unbilledFilters.period', 'month')
            ->where('unbilled.orders.data.0.order_number', $order->order_number)
            ->where('unbilled.orders.data.0.delivery_status', 'direct')
            ->where('unbilled.orders.data.0.settlement_date', '2026-11-20')
            ->where('unbilled.orders.data.0.age_days', 10)
            ->where('unbilled.orders.data.0.actions.order', 'here')
            ->where('unbilled.counts', ['all' => 1, 'finalized' => 1, 'to_collect' => 0, 'to_finalize' => 0])
            ->where('unbilled.indicators.0.count', 1)->where('unbilled.indicators.0.net', '640.0000')
            ->where('unbilled.indicators.0.collected', '640.0000')->where('unbilled.indicators.0.outstanding', '0.0000')
            ->where('unbilled.asOf', '2026-11-30'));

        // The receivables rule itself is untouched: a settled order is no debt.
        $this->assertSame(0, app(FinanceReceivablesService::class)->orderExposureQuery($this->org, Carbon::parse('2026-11-30'), null)->get()->count());
        // Other tabs do not compute this register.
        $this->get(route('finance.clients.invoicing', ['month' => '2026-11']))->assertInertia(fn ($page) => $page->where('unbilled', null));
    }

    public function test_older_sales_stay_discoverable_through_all_periods(): void
    {
        $old = $this->sale('90.0000', ['sale_date' => '2026-03-15']);
        $this->at('2026-03-20 10:00:00', fn () => $this->payOrder($old, '90.0000', '2026-03-18'));
        $this->handOver($old, '2026-03-16 10:00:00');

        $this->assertNull($this->row($old, []));
        $row = $this->row($old, ['u_period' => 'all']);
        $this->assertSame('finalized', $row['category']);
        $this->assertSame('2026-03-18', $row['finalized_on']);
        $this->assertSame(257, $row['age_days']);
    }

    public function test_only_an_issued_invoice_removes_an_order(): void
    {
        $order = $this->sale();
        $this->payOrder($order, '100.0000');
        $this->handOver($order);

        $draft = $this->createInvoice($this->owner, $order->fresh());
        $this->assertSame('draft', $this->row($order)['invoice_status']);
        $this->assertSame($draft->id, $this->row($order)['draft_invoice_id']);
        app(CancelInvoiceDraftAction::class)->execute($this->owner, $draft, 'Erreur');
        $this->assertSame('none', $this->row($order)['invoice_status']);

        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order->fresh()));
        $this->assertNull($this->row($order));
        // A superseded version still means the order was invoiced (the existing exposure rule).
        $this->alter($invoice, ['status' => 'superseded']);
        $this->assertNull($this->row($order));
    }

    public function test_drafts_cancelled_test_mode_and_foreign_orders_are_excluded(): void
    {
        $kept = $this->sale();
        $draft = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-02']);
        $this->addCustomLine($this->owner, $draft);
        $cancelled = $this->sale();
        DB::table('sales_orders')->where('id', $cancelled->id)->update(['status' => 'cancelled']);
        $sandbox = $this->sale();
        $sandboxId = DB::table('sandboxes')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Essai', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_orders')->where('id', $sandbox->id)->update(['sandbox_id' => $sandboxId]);

        $this->assertSame([$kept->order_number], array_keys($this->rows(['u_period' => 'all'])));

        $mine = $this->org;
        [$other, $otherOrg] = [User::factory()->create(), null];
        $otherOrg = $this->createOrganization($other, 'Autre');
        $otherStore = $this->createStore($otherOrg, $other, 'Rabat');
        $foreign = $this->createDraftOrder($other, $otherOrg, $otherStore, null, ['sale_date' => '2026-11-02']);
        $this->addCustomLine($other, $foreign);
        app(ConfirmSalesOrderAction::class)->execute($other, $foreign);
        $this->activate($this->owner, $mine, $this->store);

        $this->assertSame(1, count($this->rows(['u_period' => 'all'])));
        $this->actingAs($this->owner)->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'store_id' => $otherStore->id]))->assertNotFound();
        $this->get(route('finance.invoices.unbilled.export.xlsx', ['store_id' => $otherStore->id]))->assertNotFound();
    }

    public function test_a_carrier_hand_over_and_transit_are_not_deliveries(): void
    {
        $order = $this->sale(quantity: '3.0000');
        $this->payOrder($order, '300.0000');
        $first = $this->ship($order, '1.0000', '2026-11-04 09:00:00');
        $this->assertSame('in_transit', $this->row($order)['delivery_status']);
        $second = $this->ship($order, '2.0000', '2026-11-07 09:00:00');
        $this->assertSame('fulfilled', $order->fresh()->fulfillment_status->value, 'the goods left');
        $this->assertSame('in_transit', $this->row($order)['delivery_status']);
        // The advanced-mode "in transit" tracking step is still not a delivery.
        DB::table('fulfillments')->where('id', $second->id)->update(['status' => 'in_transit']);
        $row = $this->row($order);
        $this->assertSame(['in_transit', 'to_finalize', null], [$row['delivery_status'], $row['category'], $row['delivery_date']]);

        $this->deliver($first, '2026-11-09 10:00:00');
        $this->assertSame('partial', $this->row($order)['delivery_status']);
        $this->deliver($second, '2026-11-25 10:00:00');
        $row = $this->row($order);
        $this->assertSame(['delivered', '2026-11-25', 'finalized', '2026-11-25', 5], [$row['delivery_status'], $row['delivery_date'], $row['category'], $row['finalized_on'], $row['age_days']]);

        // The batch rule and the fulfillment engine agree.
        foreach (app(FulfillmentEngine::class)->lineState($order->fresh()) as $line) {
            $this->assertSame($line['quantity'], $line['delivered']);
        }
    }

    public function test_the_delivery_day_is_the_organization_local_day(): void
    {
        $settings = $this->org->settings ?? [];
        $settings['timezone'] = 'Asia/Dubai';
        $this->org->forceFill(['settings' => $settings])->save();
        $order = $this->sale();
        $this->deliver($this->ship($order), '2026-11-06 22:30:00');

        $this->assertSame('2026-11-07', $this->row($order)['delivery_date']);
    }

    public function test_history_without_shipment_records_invents_no_delivery(): void
    {
        $order = $this->sale();
        $this->payOrder($order, '100.0000');
        $this->handOver($order);
        DB::table('fulfillment_items')->delete();
        DB::table('fulfillments')->delete();

        $row = $this->row($order);
        $this->assertSame(['unknown', null, 'to_finalize', null, null], [$row['delivery_status'], $row['delivery_date'], $row['category'], $row['finalized_on'], $row['age_days']]);
        $this->assertSame('2026-11-20', $row['settlement_date']);

        // Delivered shipment without a timestamp: the delivery is proven, its day is not.
        $dated = $this->sale();
        $this->payOrder($dated, '100.0000');
        $this->handOver($dated);
        DB::table('fulfillments')->where('sales_order_id', $dated->id)->update(['delivered_at' => null]);
        $row = $this->row($dated);
        $this->assertSame(['direct', null, 'finalized', null], [$row['delivery_status'], $row['delivery_date'], $row['category'], $row['age_days']]);
    }

    public function test_settlement_date_is_the_day_the_order_became_and_stayed_settled(): void
    {
        $order = $this->sale('300.0000');
        $this->payOrder($order, '100.0000', '2026-11-05');
        $this->assertNull($this->row($order)['settlement_date'], 'a last payment that settles nothing is not a settlement');
        $last = $this->payOrder($order, '200.0000', '2026-11-12');
        $this->assertSame('2026-11-12', $this->row($order)['settlement_date']);

        app(ReversePaymentAction::class)->execute($this->owner, $last, 'Chèque rejeté');
        $row = $this->row($order);
        $this->assertSame(['partial', '200.0000', '100.0000', null], [$row['payment_status'], $row['outstanding'], $row['collected'], $row['settlement_date']]);
        $this->payOrder($order, '200.0000', '2026-11-27');
        $this->assertSame('2026-11-27', $this->row($order)['settlement_date']);
    }

    public function test_a_posted_refund_is_shown_apart_from_collections(): void
    {
        $order = $this->sale('150.0000');
        $payment = $this->payOrder($order, '150.0000');
        app(RefundPaymentAction::class)->execute($this->owner, $payment, $order->fresh(), 'Annulation partielle');

        $row = $this->row($order);
        $this->assertSame(['150.0000', '150.0000', '0.0000', '150.0000', 'unpaid', 'to_collect', null],
            [$row['collections'], $row['refunds'], $row['collected'], $row['outstanding'], $row['payment_status'], $row['category'], $row['settlement_date']]);
    }

    public function test_returns_reduce_the_sale_and_an_excess_never_offsets_another_debt(): void
    {
        $partly = $this->returnableOrder();
        $this->payOrder($partly, '200.0000', '2026-11-30');
        $this->receiveReturn($partly, '1.0000');
        $fully = $this->returnableOrder();
        $this->payOrder($fully, '200.0000', '2026-11-30');
        $this->receiveReturn($fully, '2.0000');
        $settledByReturn = $this->returnableOrder();
        $this->payOrder($settledByReturn, '100.0000', '2026-11-30');
        $this->receiveReturn($settledByReturn, '1.0000');
        $debt = $this->sale('80.0000');

        $row = $this->row($partly);
        $this->assertSame(['200.0000', '100.0000', '100.0000', '200.0000', '0.0000', 'paid', 'finalized'],
            [$row['total_incl_tax'], $row['returned'], $row['net'], $row['collected'], $row['outstanding'], $row['payment_status'], $row['category']]);
        $row = $this->row($fully);
        $this->assertSame(['0.0000', '0.0000', 'fully_returned', 'exception', null], [$row['net'], $row['outstanding'], $row['payment_status'], $row['category'], $row['finalized_on']]);
        $this->assertSame('2026-11-30', $this->row($settledByReturn)['settlement_date']);

        $selection = app(FinanceUnbilledOrderRegister::class)->selection($this->org, $this->filters());
        $this->assertSame(['all' => 4, 'finalized' => 2, 'to_collect' => 1, 'to_finalize' => 0], $selection['counts']);
        $this->assertSame('80.0000', $selection['indicators'][0]['outstanding']);
        $this->assertSame('500.0000', $selection['indicators'][0]['collected']);
        $this->assertSame('280.0000', $selection['indicators'][0]['net']);
        $this->assertNotNull($this->row($debt));
    }

    public function test_zero_value_orders_are_listed_truthfully(): void
    {
        $waiting = $this->sale('0.0000');
        $delivered = $this->sale('0.0000');
        $this->handOver($delivered);

        $this->assertSame(['zero_value', 'to_finalize'], [$this->row($waiting)['payment_status'], $this->row($waiting)['category']]);
        $this->assertSame(['zero_value', 'exception', null], [$this->row($delivered)['payment_status'], $this->row($delivered)['category'], $this->row($delivered)['settlement_date']]);
    }

    public function test_search_filters_counts_and_currencies_describe_one_selection(): void
    {
        $atlas = $this->sale('100.0000');
        DB::table('sales_orders')->where('id', $atlas->id)->update(['customer_company' => 'Société Atlas 100%', 'currency_code' => 'EUR']);
        $paid = $this->sale('50.0000', ['sale_date' => '2026-11-18']);
        DB::table('sales_orders')->where('id', $paid->id)->update(['customer_name' => 'Karim Fictif']);
        $this->payOrder($paid, '50.0000');
        $this->handOver($paid, '2026-11-21 10:00:00');
        $second = $this->createStore($this->org, $this->owner, 'Rabat');
        $rabat = $this->sale('70.0000', ['sale_date' => '2026-11-25'], $second);
        $this->activate($this->owner, $this->org, $this->store);

        $numbers = fn (array $query, $store = null) => array_keys($this->rows($query, $store));
        $this->assertSame([$atlas->order_number, $paid->order_number, $rabat->order_number], $numbers([]), 'oldest sale first');
        $this->assertSame([$atlas->order_number], $numbers(['u_search' => 'atlas 100%']), 'case-insensitive company, literal %');
        $this->assertSame([], $numbers(['u_search' => '1_0']));
        $this->assertSame([$paid->order_number], $numbers(['u_search' => 'KARIM']));
        $this->assertSame([$rabat->order_number], $numbers(['u_search' => strtolower($rabat->order_number)]));
        $this->assertSame([$rabat->order_number], $numbers([], $second));
        $this->assertSame([$paid->order_number], $numbers(['u_payment' => 'paid']));
        $this->assertSame([$paid->order_number], $numbers(['u_delivery' => 'direct']));
        $this->assertSame([$paid->order_number, $rabat->order_number], $numbers(['u_date_from' => '2026-11-18']));
        $this->assertSame([$paid->order_number], $numbers(['u_date_type' => 'delivery', 'u_date_from' => '2026-11-21', 'u_date_to' => '2026-11-21']));
        $this->assertSame([], $numbers(['u_date_type' => 'delivery', 'u_date_to' => '2026-11-20']), 'a missing date satisfies no interval');
        $this->assertSame([$paid->order_number], $numbers(['u_date_type' => 'settlement', 'u_date_from' => '2026-11-20']));
        $this->assertSame([$paid->order_number], $numbers(['u_age' => '8_15']));
        $this->assertSame([], $numbers(['u_age' => '0_7']));

        $selection = app(FinanceUnbilledOrderRegister::class)->selection($this->org, $this->filters(['u_category' => 'to_collect']));
        $this->assertSame(['all' => 3, 'finalized' => 1, 'to_collect' => 2, 'to_finalize' => 0], $selection['counts']);
        $this->assertSame([['EUR', '100.0000'], ['MAD', '70.0000']], array_map(fn ($total) => [$total['currency_code'], $total['outstanding']], $selection['indicators']));
    }

    public function test_age_intervals_include_their_boundaries(): void
    {
        $ages = [0 => '0_7', 7 => '0_7', 8 => '8_15', 15 => '8_15', 16 => '16_30', 30 => '16_30', 31 => '31_plus'];
        $orders = [];
        foreach (array_keys($ages) as $days) {
            $day = Carbon::parse('2026-11-30')->subDays($days)->toDateString();
            $order = $this->sale('10.0000', ['sale_date' => $day]);
            $this->at($day.' 12:00:00', fn () => $this->payOrder($order, '10.0000', $day));
            $this->handOver($order, $day.' 12:00:00');
            $orders[$days] = $order->order_number;
        }

        foreach (array_unique($ages) as $bucket) {
            $expected = array_values(array_intersect_key($orders, array_filter($ages, fn (string $value) => $value === $bucket)));
            $actual = array_keys($this->rows(['u_period' => 'all', 'u_age' => $bucket]));
            sort($expected);
            sort($actual);
            $this->assertSame($expected, $actual, $bucket);
        }
    }

    public function test_invalid_filters_are_ignored_by_the_page(): void
    {
        [$filters, $errors] = UnbilledOrderFilters::fromInput(FinancePeriod::fromMonth('2026-11'), null, [
            'u_category' => 'x', 'u_period' => 'year', 'u_payment' => ['paid'], 'u_delivery' => 'lost', 'u_age' => '1', 'u_date_from' => '2026-10-01', 'u_search' => str_repeat('a', 101),
        ]);

        $this->assertSame(['u_period', 'u_category', 'u_search', 'u_payment', 'u_delivery', 'u_age', 'u_date_from'], array_keys($errors));
        $this->assertSame(['finalized', null, null, null, null], [$filters->category, $filters->payment, $filters->search, $filters->dateFrom, $filters->age]);
        $this->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'u_category' => 'x']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('unbilledFilters.category', 'finalized'));
    }

    public function test_pages_share_the_selection_and_indicators_cover_every_page(): void
    {
        foreach (range(1, 33) as $index) {
            $this->sale('10.0000');
        }
        $page = fn (int $number) => $this->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'month' => '2026-11', 'u_category' => 'to_collect', 'page' => $number]))
            ->assertOk()->viewData('page')['props']['unbilled'];
        [$first, $second] = [$page(1), $page(2)];

        $this->assertCount(30, $first['orders']['data']);
        $this->assertCount(3, $second['orders']['data']);
        $this->assertSame(33, $first['orders']['total']);
        $this->assertSame(['33', '330.0000'], [(string) $second['indicators'][0]['count'], $second['indicators'][0]['outstanding']]);
        $this->assertStringContainsString('u_category=to_collect', $first['orders']['next_page_url']);
    }

    public function test_query_count_does_not_grow_with_the_number_of_orders(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(FinanceUnbilledOrderRegister::class)->selection($this->org, $this->filters());
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $make = function (): void {
            $order = $this->sale();
            $this->payOrder($order, '100.0000');
            $this->handOver($order);
        };
        $make();
        $one = $count();
        foreach (range(1, 6) as $index) {
            $make();
        }

        $this->assertSame($one, $count());
    }

    public function test_actions_never_grant_sales_access(): void
    {
        $second = $this->createStore($this->org, $this->owner, 'Rabat');
        $here = $this->sale('10.0000');
        $there = $this->sale('10.0000', [], $second);
        $this->createInvoice($this->owner, $there->fresh());
        $this->activate($this->owner, $this->org, $this->store);
        $actions = function (User $user): array {
            return collect($this->actingAs($user)->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'month' => '2026-11', 'u_category' => 'all']))
                ->assertOk()->viewData('page')['props']['unbilled']['orders']['data'])->pluck('actions', 'order_number')->all();
        };

        $owner = $actions($this->owner);
        $this->assertSame(['order' => 'here', 'draft_invoice' => null, 'can_invoice' => true], $owner[$here->order_number]);
        $this->assertSame(['order' => 'switch', 'draft_invoice' => 'switch', 'can_invoice' => false], $owner[$there->order_number]);
        $this->assertSame($this->store->id, $this->owner->fresh()->active_store_id, 'reading the register switches nothing');

        // Finance reading only: cross-store figures, no transaction.
        $reader = $actions($this->member(['finance.view']));
        foreach ($reader as $row) {
            $this->assertSame(['order' => null, 'draft_invoice' => null, 'can_invoice' => false], $row);
        }
        // A salesperson of one store is offered nothing in the other.
        $seller = $actions($this->member(['finance.view', 'sales_orders.view']));
        $this->assertSame('here', $seller[$here->order_number]['order']);
        $this->assertNull($seller[$there->order_number]['order']);

        $this->actingAs($this->member(['sales_orders.view']))->get(route('finance.clients.invoicing', ['section' => 'unbilled']))->assertForbidden();
    }

    public function test_the_register_changes_no_financial_figure_and_invoicing_duplicates_nothing(): void
    {
        $open = $this->sale('300.0000');
        $this->payOrder($open, '100.0000');
        $figures = function (): array {
            $receivables = app(FinanceReceivablesService::class);
            $period = FinancePeriod::fromMonth('2026-11');
            $report = app(FinanceMonthlyReportService::class);
            $day = Carbon::parse('2026-11-30');

            return [
                'exposure' => $receivables->orderExposureSummaryAsOf($this->org, $day, null),
                'invoice_debt' => $receivables->totalAsOf($this->org, $day, null),
                'aging' => app(CustomerAgingReport::class)->build($this->org, null, $day)['totals'],
                'sales' => $report->ventesTotal($this->org, $period, null),
            ];
        };
        $before = $figures();

        $order = $this->returnableOrder();
        $this->payOrder($order, '200.0000', '2026-11-30');
        $this->assertSame('finalized', $this->row($order)['category']);
        $after = $figures();
        $this->assertSame($before['exposure'], $after['exposure'], 'a settled unbilled sale is no receivable');
        $this->assertSame($before['invoice_debt'], $after['invoice_debt']);
        $this->assertSame($before['aging'], $after['aging']);

        $ledger = fn () => [
            DB::table('payments')->count(), DB::table('payment_allocations')->sum('amount'), DB::table('inventory_movements')->count(),
            DB::table('sales_orders')->count(), DB::table('sales_order_lines')->get(['id', 'cost_total_snapshot', 'margin_amount_snapshot'])->toJson(),
        ];
        $books = $ledger();
        $this->issueInvoiceWithoutFixturePayment($order);
        $this->assertSame($books, $ledger());
        $invoiced = $figures();
        $this->assertSame($after['sales'], $invoiced['sales'], 'the sale is counted once');
        $this->assertSame($after['exposure'], $invoiced['exposure']);
        $this->assertNull($this->row($order));
    }

    private function issueInvoiceWithoutFixturePayment(SalesOrder $order): void
    {
        $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order->fresh()));
    }

    /** A delivered order of two stock units at 100.00, from which returns can be received. */
    private function returnableOrder(): SalesOrder
    {
        $settings = $this->org->fresh()->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080,
            'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->org->forceFill(['settings' => $settings])->save();
        $warehouse = $this->createWarehouse($this->org, 'Dépôt '.Str::random(5));
        $variant = $this->createProduct($this->org, 'Produit '.Str::random(4), 'UB-'.Str::random(6), ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($this->owner, $this->org, $warehouse, $variant, '10.0000');
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-30']);
        $this->addCatalogLine($this->owner, $order, $variant, $warehouse, ['quantity' => '2.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $order = app(FulfillSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->getKey())->update(['pos_warehouse_id' => $warehouse->getKey()]);

        return $order->fresh();
    }

    private function receiveReturn(SalesOrder $order, string $quantity): void
    {
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(),
            [['sales_order_line_id' => $order->lines()->first()->getKey(), 'quantity' => $quantity]], 'Retour client', 'restock', (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);
    }
}
