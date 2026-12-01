<?php

namespace Tests\Feature\Sales;

use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\CustomerStatementService;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\FinancialAccountBalanceService;
use App\Services\Sales\CustomerAssignmentEligibility;
use App\Services\SalesOrderPaymentCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\DocumentTestCase;

/**
 * Identification of a "Client comptoir" order that already carries a refund. A refund only exists on
 * a confirmed, undelivered order without an official invoice, so the order stays eligible: the
 * refund keeps its row and is attributed to the customer through the order, like the payment.
 */
class RefundedOrderCustomerAssignmentTest extends DocumentTestCase
{
    public function test_a_refunded_order_is_identified_without_changing_the_refund_money_or_stock(): void
    {
        [$owner, $organization, , $order, $payment] = $this->refundedOrder();
        $customer = $this->createCustomer($organization, 'Refunded buyer');
        $this->assertSame([], app(CustomerAssignmentEligibility::class)->blockers($order->fresh()));
        $before = $this->snapshot($organization, $order);
        $this->assertSame(['0.0000', '100.0000'], [$before['paid'], $before['remaining']]);
        $this->assertCount(1, $before['refunds']);
        $this->assertCount(1, $before['reservations']);

        $this->assign($owner, $order, $customer)->assertOk();

        $this->assertSame($customer->id, $order->fresh()->customer_id);
        $this->assertEquals($before, $this->snapshot($organization, $order));
        // The payment stays an order collection: no advance or customer-account record appears.
        $this->assertNull($payment->fresh()->customer_id);
        foreach (['customer_payment_installments', 'customer_payment_promises', 'customer_payment_instruments', 'customer_credit_exceptions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        // Statement and receivables agree: sale, collection and refund leave the order total due.
        $statement = app(CustomerStatementService::class)->build($organization, $customer, $owner, now()->subYear()->toDateString(), now()->toDateString());
        $this->assertSame('100.0000', $statement['closing']);
        $encoded = json_encode($statement);
        foreach ([$order->order_number, $payment->payment_number, DB::table('payment_refunds')->value('refund_number')] as $number) {
            $this->assertStringContainsString($number, $encoded);
        }
        // No invoice exists, so the amount due again after the refund is this customer's unbilled exposure.
        $position = app(FinanceReceivablesService::class)->customerPositionAsOf($organization, $customer->id, [$order->store_id]);
        $this->assertSame(['0.0000', '0.0000', '100.0000'], [$position['receivable'], $position['overcollected'], $position['unbilled']]);
    }

    public function test_the_refunded_balance_is_subject_to_the_credit_policy(): void
    {
        [$owner, $organization, , $order] = $this->refundedOrder();
        $organization->settings = array_replace($organization->settings ?? [], ['customer_credit' => ['enforcement' => 'block']]);
        $organization->save();
        $customer = $this->createCustomer($organization, 'Limited');
        DB::table('customer_financial_terms')->insert([
            'organization_id' => $organization->id, 'customer_id' => $customer->id, 'credit_enabled' => true, 'credit_limit' => '10.0000',
            'overdue_tolerance_days' => 0, 'policy' => 'block', 'financial_status' => 'normal', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = $this->snapshot($organization, $order);

        $this->assign($owner, $order, $customer)->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $this->assertNull($order->fresh()->customer_id);
        $this->assertEquals($before, $this->snapshot($organization, $order));
    }

    public function test_a_refund_in_a_closed_month_blocks_the_identification(): void
    {
        [$owner, $organization, , $order] = $this->refundedOrder();
        $earlier = now()->subMonthNoOverflow();
        DB::table('payment_refunds')->update(['refund_date' => $earlier->toDateString()]);
        DB::table('finance_month_reviews')->insert([
            'organization_id' => $organization->id, 'period' => $earlier->format('Y-m').'-01', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customer = $this->createCustomer($organization, 'Late');
        $before = $this->snapshot($organization, $order);

        $this->assertSame([CustomerAssignmentEligibility::CLOSED_PERIOD], array_keys(app(CustomerAssignmentEligibility::class)->blockers($order->fresh())));
        $this->assign($owner, $order, $customer)->assertUnprocessable()->assertJsonValidationErrors('order');

        $this->assertNull($order->fresh()->customer_id);
        $this->assertEquals($before, $this->snapshot($organization, $order));
    }

    public function test_an_official_invoice_issued_after_the_refund_blocks_and_stays_untouched(): void
    {
        [$owner, $organization, , $order] = $this->refundedOrder();
        $this->issueInvoice($owner, $this->createInvoice($owner, $order->fresh()));
        $customer = $this->createCustomer($organization, 'Too late');
        $before = $this->snapshot($organization, $order);

        $this->assign($owner, $order, $customer)->assertUnprocessable()->assertJsonValidationErrors('order');

        $this->assertNull($order->fresh()->customer_id);
        $this->assertEquals($before, $this->snapshot($organization, $order));
    }

    public function test_a_failure_while_synchronizing_a_refunded_order_rolls_everything_back(): void
    {
        [$owner, $organization, , $order] = $this->refundedOrder();
        $invoice = $this->createInvoice($owner, $order->fresh());
        $before = $this->snapshot($organization, $order);
        Invoice::saving(function (Invoice $saving) use ($invoice) {
            if ($saving->getKey() === $invoice->getKey() && $saving->customer_id !== null) {
                throw new RuntimeException('Injected invoice failure.');
            }
        });

        $this->actingAs($owner)->postJson(route('sales.orders.customer-assignment.store', $order->id), [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Identification', 'source' => 'sales_order',
            'customer' => ['type' => 'individual', 'display_name' => 'Never created'],
        ])->assertStatus(500);

        $this->assertSame(0, Customer::query()->count());
        $this->assertNull($order->fresh()->customer_id);
        $this->assertEquals($before, $this->snapshot($organization, $order));
    }

    /** A confirmed, undelivered counter sale with reserved stock, paid in cash and then refunded. @return array{User, Organization, Store, SalesOrder, Payment, FinancialAccount} */
    private function refundedOrder(): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $this->activate($owner, $organization, $store);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Reserved', 'RSV-1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($owner, $organization, $warehouse, $variant);
        $order = $this->createDraftOrder($owner, $organization, $store);
        $this->addCatalogLine($owner, $order, $variant, $warehouse, ['quantity' => '1.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();
        $cash = $this->createFinancialAccount($organization, ['code' => 'CASH', 'type' => 'cash']);
        $payment = $this->recordPayment($owner, $order, $cash, (string) $order->total_incl_tax);
        app(RefundPaymentAction::class)->execute($owner, $payment, $order->fresh(), 'Client remboursé');

        return [$owner, $organization, $store, $order->fresh(), $payment, $cash];
    }

    private function assign(User $actor, SalesOrder $order, Customer $customer): TestResponse
    {
        return $this->actingAs($actor)->postJson(route('sales.orders.customer-assignment.store', $order->id), [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Identification', 'source' => 'sales_order', 'customer_id' => $customer->id,
        ]);
    }

    /** Money, goods and documents that identification must leave exactly as they were. @return array<string, mixed> */
    private function snapshot(Organization $organization, SalesOrder $order): array
    {
        $order = $order->fresh();
        $calculator = app(SalesOrderPaymentCalculator::class);
        $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        return [
            'order' => array_intersect_key($order->getAttributes(), array_flip(['status', 'payment_status', 'fulfillment_status', 'total_incl_tax', 'sale_date'])),
            'paid' => $calculator->paidAmount($order),
            'remaining' => $calculator->remainingAmount($order),
            'payments' => $rows('payments'),
            'allocations' => $rows('payment_allocations'),
            'refunds' => $rows('payment_refunds'),
            'accounts' => app(FinancialAccountBalanceService::class)->organizationPosition($organization, CarbonImmutable::now()),
            'balances' => $rows('inventory_balances'),
            'movements' => $rows('inventory_movements'),
            'reservations' => $rows('inventory_reservations'),
            'fulfillments' => $rows('fulfillments'),
            'official_documents' => DB::table('invoices')->where('status', '!=', 'draft')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }
}
