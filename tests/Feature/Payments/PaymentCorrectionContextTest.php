<?php

namespace Tests\Feature\Payments;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Exchanges\CreateCustomerExchangeAction;
use App\Actions\Exchanges\FulfillCustomerExchangeReplacementAction;
use App\Actions\Exchanges\ReceiveCustomerExchangeReturnAction;
use App\Actions\Payments\CorrectPaymentAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\Customer;
use App\Models\CustomerExchange;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\CustomerStatementService;
use App\Services\Payments\PaymentCorrectionEligibility;
use App\Services\Sales\CustomerAssignmentEligibility;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\PosTestCase;

/** Corrections and identification around exchanges, returns, Test Mode and customer-account records. */
class PaymentCorrectionContextTest extends PosTestCase
{
    public function test_an_exchange_payment_needs_a_method_and_stays_counted_after_correction(): void
    {
        [$owner, $organization, , $warehouse, , $order, $cash] = $this->sale();
        $exchange = $this->exchange($owner, $organization, $warehouse, $order, '1300.0000');
        $bank = $this->createPosAccount($organization, 'bank', 'BANK', 'Bank');
        $pay = fn (array $entry) => $this->actingAs($owner)->post("/sales/exchanges/{$exchange->id}/payments", [
            'client_operation_id' => (string) Str::uuid(),
            'payments' => [array_replace(['financial_account_id' => $cash->id, 'amount' => '300', 'payment_date' => now()->toDateString()], $entry)],
        ]);

        foreach ([[], ['method' => ''], ['method' => 'bitcoin']] as $entry) {
            $pay($entry)->assertSessionHasErrors(['payments.0.method' => 'Veuillez sélectionner une modalité de paiement.']);
        }
        $pay(['method' => 'bank_transfer'])->assertSessionHasErrors('financial_account_id');
        $this->assertSame(1, Payment::query()->count());

        $pay(['method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame('completed', $exchange->fresh()->status);
        $payment = Payment::query()->latest('id')->firstOrFail();

        $this->actingAs($owner)->post(route('payments.correct', $payment), [
            'operation_id' => (string) Str::uuid(), 'method' => 'bank_transfer', 'financial_account_id' => $bank->id, 'reason' => 'Virement reçu',
        ])->assertSessionHasNoErrors();

        $replacement = Payment::query()->latest('id')->firstOrFail();
        $linked = $exchange->fresh()->payments()->where('payments.status', 'posted')->get();
        $this->assertSame([$replacement->id], $linked->modelKeys());
        $this->assertSame('300.0000', $linked->sole()->amount);
        $this->assertSame(2, $exchange->fresh()->payments()->count());
        $this->actingAs($owner)->get("/sales/exchanges/{$exchange->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('settlementSummary.remaining', '0.0000'));
    }

    public function test_an_exchange_without_a_difference_needs_no_payment(): void
    {
        [$owner, $organization, , $warehouse, , $order] = $this->sale();
        $exchange = $this->exchange($owner, $organization, $warehouse, $order, '1000.0000');

        $this->assertSame('completed', $exchange->fresh()->status);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_identifying_an_order_with_a_received_return_moves_its_history_to_the_customer_only(): void
    {
        [$owner, $organization, , , , $order] = $this->sale();
        $return = app(CreateCustomerReturnAction::class)->execute($owner, $order, [
            ['sales_order_line_id' => $order->lines()->sole()->id, 'quantity' => '1.0000'],
        ], 'Retour client', 'restock', (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($owner, $return);
        $before = [DB::table('customer_returns')->get()->toArray(), DB::table('payments')->get()->toArray(), DB::table('inventory_movements')->count()];
        $customer = $this->createCustomer($organization, 'Returner');

        $this->assign($owner, $order, $customer)->assertOk();

        $this->assertEquals($before, [DB::table('customer_returns')->get()->toArray(), DB::table('payments')->get()->toArray(), DB::table('inventory_movements')->count()]);
        $statement = json_encode(app(CustomerStatementService::class)->build($organization, $customer, $owner, now()->subYear()->toDateString(), now()->toDateString()));
        $this->assertStringContainsString('Retour client', $statement);
    }

    public function test_customer_account_records_still_block_identification(): void
    {
        [$owner, $organization, , , , $order] = $this->sale();
        $customer = $this->createCustomer($organization, 'Advance holder');
        DB::table('payments')->update(['customer_id' => $customer->id]);

        $this->assign($owner, $order, $customer)->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertNull($order->fresh()->customer_id);
    }

    public function test_a_financially_blocked_customer_cannot_receive_an_unpaid_order(): void
    {
        [$owner, $organization, , , , $order] = $this->sale(paid: false);
        $organization->settings = array_replace($organization->settings ?? [], ['customer_credit' => ['enforcement' => 'block']]);
        $organization->save();
        $customer = $this->createCustomer($organization, 'Blocked');
        DB::table('customer_financial_terms')->insert(['organization_id' => $organization->id, 'customer_id' => $customer->id, 'credit_enabled' => false,
            'overdue_tolerance_days' => 0, 'policy' => 'block', 'financial_status' => 'blocked', 'created_at' => now(), 'updated_at' => now()]);

        $this->assign($owner, $order, $customer)->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->assertNull($order->fresh()->customer_id);
    }

    public function test_a_closed_month_of_a_payment_blocks_identification(): void
    {
        [$owner, $organization, , , , $order] = $this->sale();
        $earlier = now()->subMonthNoOverflow();
        DB::table('payments')->update(['payment_date' => $earlier->toDateString()]);
        DB::table('finance_month_reviews')->insert(['organization_id' => $organization->id, 'period' => $earlier->format('Y-m').'-01', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now()]);

        $this->assign($owner, $order, $this->createCustomer($organization, 'Late'))->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertNull($order->fresh()->customer_id);
    }

    public function test_test_mode_refuses_both_corrections_through_http(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Test Item', 'T-1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '3.0000');
        $cash = $this->createPosAccount($organization, 'cash', 'CASH', 'Cash');
        $bank = $this->createPosAccount($organization, 'bank', 'BANK', 'Bank');
        $customer = $this->createCustomer($organization, 'Production customer');
        $this->actingAs($owner)->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $this->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant)], ['payments' => [$this->posPayment($cash, '100.0000')]]))
            ->assertSessionHasNoErrors();
        $order = SalesOrder::query()->sole();
        $payment = Payment::query()->sole();
        $this->assertSame('sandbox_payments', $payment->getTable());

        $this->post(route('payments.correct', $payment->id), ['operation_id' => (string) Str::uuid(), 'method' => 'bank_transfer', 'financial_account_id' => $bank->id, 'reason' => 'Test'])
            ->assertForbidden();
        $this->get(route('payments.show', $payment->id))->assertOk()->assertInertia(fn ($page) => $page->where('correction.permitted', false));
        $this->assign($owner, $order, $customer)->assertForbidden();

        // The domain layer refuses on its own, without the route or request guards in front of it.
        $this->get(route('payments.show', $payment->id))->assertOk();
        $this->assertTrue(app(SandboxContext::class)->isSandbox());
        $this->assertSame(['test_mode'], array_keys(app(PaymentCorrectionEligibility::class)->blockers($payment->fresh())));
        $this->assertSame([CustomerAssignmentEligibility::TEST_MODE], array_keys(app(CustomerAssignmentEligibility::class)->blockers($order->fresh())));
        try {
            app(CorrectPaymentAction::class)->execute($owner, $payment->fresh(), [
                'operation_id' => (string) Str::uuid(), 'method' => 'bank_transfer', 'financial_account_id' => $bank->id, 'reason' => 'Test',
            ]);
            $this->fail('A Test payment must not be correctable.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertNull($order->fresh()->customer_id);
        $this->assertSame(['posted', 'cash'], [$payment->fresh()->status->value, $payment->fresh()->method->value]);
        $this->assertSame(0, DB::table('payment_corrections')->count());
    }

    private function assign(User $actor, SalesOrder $order, Customer $customer)
    {
        return $this->actingAs($actor)->postJson(route('sales.orders.customer-assignment.store', $order->getKey()), [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Identification', 'source' => 'sales_order', 'customer_id' => $customer->id,
        ]);
    }

    /** A delivered anonymous POS sale of one 1000.00 article. @return array{User, Organization, Store, Warehouse, ProductVariant, SalesOrder, FinancialAccount} */
    private function sale(bool $paid = true): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $organization->settings = array_replace($organization->settings ?? [], ['return_policy' => ['enabled' => true, 'window_minutes' => 10080, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock']]);
        $organization->save();
        $variant = $this->createProduct($organization, 'Product A', 'CTX-A', ['default_sale_price' => '1000.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '3.0000');
        $cash = $this->createPosAccount($organization, 'cash', 'CASH', 'Cash');
        $payload = $this->posPayload($warehouse, [$this->posCatalogLine($variant)], $paid ? ['payments' => [$this->posPayment($cash, '1000.0000')]] : ['payments' => []]);
        $this->actingAs($owner)->post(route('pos.sales.store'), $payload)->assertSessionHasNoErrors();

        return [$owner, $organization, $store, $warehouse, $variant, SalesOrder::query()->where('organization_id', $organization->id)->sole()->fresh(['lines']), $cash];
    }

    private function exchange(User $owner, Organization $organization, Warehouse $warehouse, SalesOrder $order, string $newPrice): CustomerExchange
    {
        $replacement = $this->createProduct($organization, 'Product B', 'CTX-B', ['default_sale_price' => $newPrice])->variants->first();
        $this->openStock($owner, $organization, $warehouse, $replacement, '2.0000');
        // An exchange needs the original sale to be invoiced, so its return can produce a credit note.
        app(IssueInvoiceAction::class)->execute($owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh()));
        $exchange = app(CreateCustomerExchangeAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(), [
            ['sales_order_line_id' => $order->lines()->firstOrFail()->id, 'quantity' => '1.0000'],
        ], [['product_variant_id' => $replacement->id, 'quantity' => '1.0000']], 'Échange', 'restock', false, null);
        app(ReceiveCustomerExchangeReturnAction::class)->execute($owner, $exchange);

        return app(FulfillCustomerExchangeReplacementAction::class)->execute($owner, $exchange->fresh())->fresh();
    }
}
