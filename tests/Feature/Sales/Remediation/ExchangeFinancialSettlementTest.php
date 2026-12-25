<?php

namespace Tests\Feature\Sales\Remediation;

use App\Models\CustomerExchange;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Services\Returns\ExchangeSettlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReturnFlowTestCase;

/** FC-03.3-R2 / R03: an exchange settles the position of the whole order, never the bare price difference. */
class ExchangeFinancialSettlementTest extends ReturnFlowTestCase
{
    private ProductVariant $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unit = $this->createProduct($this->org, 'Article 1000', 'QA-EXC', ['default_sale_price' => '1000.0000'])->variants->first();
        $this->activate($this->owner, $this->org, $this->store);
        $this->openStock($this->owner, $this->org, $this->warehouse, $this->unit, '40.0000');
    }

    /** A POS counter sale of 10 000 MAD, invoiced, with only `$paid` still collected. */
    private function invoicedSale(string $paid): SalesOrder
    {
        $this->web()->actingAs($this->owner)->post(route('pos.sales.store'), ['client_operation_id' => (string) Str::uuid(), 'warehouse_id' => $this->warehouse->id,
            'customer_id' => $this->company->id,
            'lines' => [['line_type' => 'catalog', 'product_variant_id' => $this->unit->id, 'quantity' => '10', 'discount_type' => 'none', 'discount_value' => '0']],
            'payments' => [['method' => 'cash', 'financial_account_id' => $this->cash->id, 'amount' => '10000', 'cash_received' => '10000', 'reference' => null]],
        ])->assertSessionHasNoErrors();
        $order = SalesOrder::query()->where('customer_id', $this->company->id)->latest('id')->firstOrFail();
        $this->issue($this->draft($order));
        if ($paid !== '10000') {
            $this->web()->post(route('payments.reverse', Payment::query()->latest('id')->firstOrFail()), ['reason' => 'QA'])->assertSessionHasNoErrors();
            if ($paid !== '0') {
                $this->pay($order->fresh(), $paid);
            }
        }

        return $order->fresh();
    }

    private function exchange(SalesOrder $order, string $returned, string $replacement): CustomerExchange
    {
        $this->web()->actingAs($this->owner)->post(route('sales.orders.exchanges.store', $order), ['client_operation_id' => (string) Str::uuid(), 'reason' => 'Échange QA',
            'disposition' => 'restock', 'returned_items' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $returned]],
            'replacement_items' => $this->replacement($this->unit, $replacement)])->assertSessionHasNoErrors();
        $exchange = CustomerExchange::query()->latest('id')->firstOrFail();
        $this->web()->post(route('sales.exchanges.receive', $exchange))->assertSessionHasNoErrors();
        $this->web()->post(route('sales.exchanges.fulfill', $exchange))->assertSessionHasNoErrors();

        return $exchange->fresh();
    }

    /**
     * Sale 10 000. paid, returned units, replacement units -> direction, required amount, balance due, owed back.
     *
     * @return array<string, array<int, string>>
     */
    public static function matrix(): array
    {
        return [
            'mission example: 6000 paid, all returned, 8000 replacement' => ['6000', '10', '8', 'none', '0', '2000', '0'],
            'cheaper, unpaid' => ['0', '4', '2', 'none', '0', '8000', '0'],
            'cheaper, partly paid, still owing' => ['6000', '4', '2', 'none', '0', '2000', '0'],
            'cheaper, partly paid, partly refundable' => ['9000', '4', '2', 'refund', '1000', '0', '1000'],
            'cheaper, fully paid' => ['10000', '4', '2', 'refund', '2000', '0', '2000'],
            'equal, unpaid' => ['0', '4', '4', 'none', '0', '10000', '0'],
            'equal, partly paid' => ['6000', '4', '4', 'none', '0', '4000', '0'],
            'equal, fully paid' => ['10000', '4', '4', 'none', '0', '0', '0'],
            'dearer, unpaid' => ['0', '2', '5', 'payment', '3000', '13000', '0'],
            'dearer, partly paid' => ['6000', '2', '5', 'payment', '3000', '7000', '0'],
            'dearer, fully paid' => ['10000', '2', '5', 'payment', '3000', '3000', '0'],
        ];
    }

    #[DataProvider('matrix')]
    public function test_settlement_matrix(string $paid, string $returned, string $replacement, string $direction, string $amount, string $due, string $owed): void
    {
        $order = $this->invoicedSale($paid);
        $refunds = DB::table('payment_refunds')->count();

        $exchange = $this->exchange($order, $returned, $replacement);

        $money = fn (string $value) => bcadd($value, '0', 4);
        $requirement = app(ExchangeSettlement::class)->requirement($exchange);
        // The complete named contract (UAT-FIX-03 added rounding_difference): whole-unit amounts never leave a sub-minor-unit residue.
        $this->assertSame([
            'direction' => $direction, 'amount' => $money($amount), 'balance_due' => $money($due), 'owed_back' => $money($owed),
            'rounding_difference' => '0.0000',
        ], $requirement);
        $this->assertSame($direction === 'none' ? 'completed' : 'awaiting_settlement', $exchange->status);
        $this->assertSame($refunds, DB::table('payment_refunds')->count(), 'never refunded automatically');
        $snapshot = $this->snapshot($order);
        $this->assertSame([$money($due), $money($owed)], [$snapshot['to_collect'], $snapshot['refund_due']]);
    }

    public function test_a_refund_is_bounded_by_what_is_owed_then_completes(): void
    {
        $exchange = $this->exchange($this->invoicedSale('9000'), '4', '2');
        $payment = Payment::query()->where('status', 'posted')->sole();
        $post = fn (string $route, $target, string $amount) => $this->web()->actingAs($this->owner)->post(route($route, $target),
            ['payment_id' => $payment->id, 'amount' => $amount, 'reason' => 'QA', 'client_operation_id' => (string) Str::uuid()]);

        $post('sales.exchanges.refunds.store', $exchange, '1000.01')->assertSessionHasErrors('amount');
        $post('sales.returns.refunds.store', $exchange->customerReturn, '2000')->assertSessionHasErrors('amount');
        $post('sales.exchanges.refunds.store', $exchange, '1000')->assertSessionHasNoErrors();

        $this->assertSame('completed', $exchange->fresh()->status);
        $post('sales.exchanges.refunds.store', $exchange, '0.01')->assertSessionHasErrors();
        $this->assertSame(1, DB::table('payment_refunds')->count());
    }

    public function test_a_payment_collects_only_the_difference_and_leaves_the_earlier_debt_visible(): void
    {
        $order = $this->invoicedSale('6000');
        $exchange = $this->exchange($order, '2', '5');
        $pay = fn (string $amount) => $this->web()->actingAs($this->owner)->post(route('sales.exchanges.payments.store', $exchange), [
            'client_operation_id' => (string) Str::uuid(), 'payments' => [['method' => 'cash', 'financial_account_id' => $this->cash->id,
                'amount' => $amount, 'payment_date' => '2026-11-30']]]);

        $pay('3000.01')->assertSessionHasErrors('payments');
        $pay('3000')->assertSessionHasNoErrors();

        $this->assertSame('completed', $exchange->fresh()->status);
        $this->assertSame('4000.0000', $this->snapshot($order)['to_collect']);
    }

    public function test_an_exchange_settled_outside_it_can_be_closed_without_moving_money(): void
    {
        $order = $this->invoicedSale('10000');
        $exchange = $this->exchange($order, '2', '5');
        $this->web()->actingAs($this->owner)->post(route('sales.exchanges.close', $exchange))->assertSessionHasErrors('exchange');
        $this->pay($order->fresh(), '3000');
        $payments = Payment::query()->count();

        $this->web()->actingAs($this->owner)->post(route('sales.exchanges.close', $exchange))->assertSessionHasNoErrors();

        $this->assertSame(['completed', $payments], [$exchange->fresh()->status, Payment::query()->count()]);
    }

    public function test_another_order_of_the_customer_is_never_offset(): void
    {
        $other = $this->deliveredOrder();
        $before = $other->fresh()->payment_status;
        $this->exchange($this->invoicedSale('10000'), '4', '2');

        $this->assertSame($before, $other->fresh()->payment_status);
        $snapshot = $this->snapshot($other);
        $this->assertSame(['12000.0000', '2000.0000'], [$snapshot['to_collect'], $snapshot['refund_due']]);
    }
}
