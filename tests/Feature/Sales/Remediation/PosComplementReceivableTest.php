<?php

namespace Tests\Feature\Sales\Remediation;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderAddendum;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomerFinancialSummary;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\CustomerCreditGuard;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\FinanceReconciliationService;
use App\Support\Decimal;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

/** FC-03.3-R / FC033-D02: a POS complement added after the invoice stays visible, once, until it is paid. */
class PosComplementReceivableTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $main;

    private ProductVariant $extra;

    private ProductVariant $small;

    private Customer $customer;

    private SalesOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->org->settings = array_replace($this->org->settings ?? [], ['return_policy' => ['enabled' => true, 'window_value' => 30,
            'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true, 'allow_full' => true,
            'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock']]);
        $this->org->save();
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $this->activate($this->owner, $this->org, $this->store);
        $this->main = $this->product('Principal', 'R-MAIN', '5000.0000');
        $this->extra = $this->product('Complément', 'R-EXTRA', '1000.0000');
        $this->small = $this->product('Accessoire', 'R-SMALL', '500.0000');
        $this->customer = $this->createCustomer($this->org, 'Client QA', ['type' => 'company', 'company_name' => 'QA SARL']);
        $this->order = $this->counterSale($this->customer);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(string $name, string $sku, string $price, array $attributes = []): ProductVariant
    {
        $variant = $this->createProduct($this->org, $name, $sku, ['default_sale_price' => $price] + $attributes)->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, '20.0000');

        return $variant;
    }

    private function counterSale(Customer $customer): SalesOrder
    {
        $this->actingAs($this->owner)->post(route('pos.sales.store'), $this->posPayload($this->warehouse, [$this->posCatalogLine($this->main)], ['customer_id' => $customer->id]))
            ->assertSessionHasNoErrors();

        return SalesOrder::query()->where('customer_id', $customer->id)->latest('id')->firstOrFail();
    }

    private function invoice(?SalesOrder $order = null): Invoice
    {
        $order ??= $this->order;

        return app(IssueInvoiceAction::class)->execute($this->owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $order->fresh()));
    }

    private function complement(ProductVariant $variant, ?string $operation = null, ?SalesOrder $order = null): SalesOrderAddendum
    {
        return app(AddItemsToCompletedPosOrderAction::class)->execute($this->owner, ($order ?? $this->order)->fresh(), $operation ?? (string) Str::uuid(),
            [['product_variant_id' => $variant->id, 'quantity' => '1.0000']]);
    }

    private function pay(string $amount): Payment
    {
        $account = FinancialAccount::query()->where('organization_id', $this->org->id)->firstOrFail();
        $this->app['session']->flush();
        $this->actingAs($this->owner)->post(route('sales.orders.payments.store', $this->order), ['client_operation_id' => (string) Str::uuid(),
            'payments' => [['method' => 'cash', 'financial_account_id' => $account->id, 'amount' => $amount, 'payment_date' => '2026-11-30']]])
            ->assertSessionHasNoErrors();

        return Payment::query()->latest('id')->firstOrFail();
    }

    private function reverse(Payment $payment): void
    {
        $this->app['session']->flush();
        $this->actingAs($this->owner)->post(route('payments.reverse', $payment), ['reason' => 'QA'])->assertSessionHasNoErrors();
    }

    private function receiveReturn(ProductVariant $variant, string $quantity): void
    {
        $line = $this->order->lines()->where('product_variant_id', $variant->id)->firstOrFail();
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $this->order->fresh(),
            [['sales_order_line_id' => $line->id, 'quantity' => $quantity]], 'Retour QA', 'restock', (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);
    }

    /** @return array{string, string, string, string} receivable, unbilled, total to collect, refund owed */
    private function position(?Customer $customer = null): array
    {
        $customer ??= $this->customer;
        $position = app(CustomerFinancialPositionService::class)->forCustomers($this->org->fresh(), [$customer->id], $this->owner)[$customer->id];

        return [$position['receivable'], $position['unbilled'], $position['total_to_collect'], $position['refund_obligation']];
    }

    /** Every read model must state the same figures, once. */
    private function assertFigures(string $receivable, string $unbilled, string $refund = '0'): void
    {
        $money = fn (string $v) => Decimal::normalize($v);
        [$receivable, $unbilled, $refund] = [$money($receivable), $money($unbilled), $money($refund)];
        $total = Decimal::add($receivable, $unbilled);
        $this->assertSame([$receivable, $unbilled, $total, $refund], $this->position());

        $organization = $this->org->fresh();
        $summary = app(CustomerFinancialSummary::class)->forCustomer($this->customer->fresh(), $this->owner);
        $this->assertSame([$receivable, $unbilled, $refund], [$summary['outstanding'], $summary['unbilled_outstanding'], $summary['refund_obligation']]);
        $this->assertSame($total, app(CustomerCreditGuard::class)->exposureExcluding($organization, $this->customer->id));
        $this->assertSame($total, app(CustomerCreditGuard::class)->exposures($organization, [$this->customer->id])[$this->customer->id]['exposure']);
        $single = app(FinanceReceivablesService::class)->customerPositionAsOf($organization, $this->customer->id, [$this->store->id]);
        $this->assertSame([$receivable, $refund, $unbilled], [$single['receivable'], $single['overcollected'], $single['unbilled']]);
        $this->assertSame($total, app(FinanceReceivablesService::class)->orderExposureSummaryAsOf($organization, Carbon::today(), null)['total']);
        $this->assertSame($refund, app(FinanceReceivablesService::class)->refundObligationAsOf($organization, Carbon::today(), null));
        $aging = app(CustomerAgingReport::class)->build($organization, $this->store, Carbon::today());
        $this->assertSame($total, $aging['totals']['MAD']['total'] ?? '0.0000');
        $this->assertSame('pass', app(FinanceReconciliationService::class)->r1ReceivablesEqualExposure($organization)['status']);
    }

    public function test_no_complement_leaves_nothing_to_collect(): void
    {
        $this->invoice();

        $this->assertFigures('0', '0');
    }

    public function test_an_unpaid_complement_is_unbilled_exposure_and_the_invoice_stays_immutable(): void
    {
        $invoice = $this->invoice();
        $before = $invoice->fresh()->toArray();

        $this->complement($this->extra);

        $this->assertFigures('0', '1000');
        $this->assertSame($before, $invoice->fresh()->toArray());
        $this->assertSame(1, Invoice::query()->count(), 'no invoice is generated automatically');
    }

    public function test_a_partly_then_fully_paid_complement(): void
    {
        $this->invoice();
        $this->complement($this->extra);

        $this->pay('400.0000');
        $this->assertFigures('0', '600');

        $this->pay('600.0000');
        $this->assertFigures('0', '0');
    }

    public function test_two_unpaid_complements_add_up(): void
    {
        $this->invoice();
        $this->complement($this->extra);
        $this->complement($this->small);

        $this->assertFigures('0', '1500');
    }

    public function test_a_retried_complement_is_counted_once(): void
    {
        $this->invoice();
        $operation = (string) Str::uuid();
        $this->complement($this->extra, $operation);
        $this->complement($this->extra, $operation);

        $this->assertFigures('0', '1000');
    }

    public function test_a_return_on_the_complement_reduces_the_unbilled_amount(): void
    {
        $this->invoice();
        $this->complement($this->extra);

        $this->receiveReturn($this->extra, '0.4000');

        $this->assertFigures('0', '600');
        $this->assertSame(0, CreditNote::query()->count(), 'the complement is not invoiced: nothing to credit');
    }

    public function test_a_return_on_the_invoiced_line_is_credited_and_netted_inside_the_same_order(): void
    {
        $this->invoice();
        $this->complement($this->extra);

        $this->receiveReturn($this->main, '0.0800');

        $this->assertSame('400.0000', CreditNote::query()->where('status', 'issued')->sole()->total_incl_tax);
        $this->assertFigures('0', '600');
    }

    public function test_a_fully_returned_unpaid_complement_leaves_nothing(): void
    {
        $this->invoice();
        $this->complement($this->extra);

        $this->receiveReturn($this->extra, '1.0000');

        $this->assertFigures('0', '0');
    }

    public function test_reversing_the_complement_payment_brings_the_amount_back(): void
    {
        $this->invoice();
        $this->complement($this->extra);
        $payment = $this->pay('1000.0000');
        $this->assertFigures('0', '0');

        $this->reverse($payment);

        $this->assertFigures('0', '1000');
    }

    public function test_a_partly_unpaid_invoice_and_a_complement_are_two_distinct_buckets(): void
    {
        $this->invoice();
        $this->reverse(Payment::query()->latest('id')->firstOrFail());
        $this->pay('1000.0000');
        $this->pay('2000.0000');
        $this->complement($this->extra);

        $this->assertFigures('2000', '1000');
    }

    public function test_the_replacement_invoice_moves_the_amount_to_receivable_without_counting_it_twice(): void
    {
        $first = $this->invoice();
        $this->complement($this->extra);

        $second = $this->invoice();

        $this->assertSame([$first->invoice_number, 2, '6000.0000'], [$second->invoice_number, $second->version, $second->total_incl_tax]);
        $this->assertFigures('1000', '0');
    }

    public function test_a_credit_note_survives_the_replacement_invoice(): void
    {
        $this->invoice();
        $this->receiveReturn($this->main, '0.0800');
        $this->assertFigures('0', '0', '400');
        $this->complement($this->extra);
        $this->assertFigures('0', '600');

        $this->invoice();

        $this->assertFigures('600', '0');
    }

    public function test_tax_inclusive_complement_amounts_reconcile_to_the_cent(): void
    {
        $this->invoice();
        $tax = $this->createTaxRate($this->org, 'TVA 20', '20.0000');
        $taxed = $this->product('Taxé', 'R-TAX', '33.3333', ['tax_rate_id' => $tax->id]);
        $addendum = $this->complement($taxed);

        $this->assertFigures('0', $addendum->added_total);
    }

    public function test_other_customers_and_stores_are_not_affected(): void
    {
        $other = $this->createCustomer($this->org, 'Autre client', ['type' => 'company', 'company_name' => 'Autre SARL']);
        $this->invoice($this->counterSale($other));
        $this->invoice();
        $this->complement($this->extra);

        $this->assertSame(['0.0000', '0.0000', '0.0000', '0.0000'], $this->position($other));
        $secondStore = $this->createStore($this->org, $this->owner, 'Autre magasin');
        $scoped = app(FinanceReceivablesService::class)->customerPositionAsOf($this->org->fresh(), $this->customer->id, [$secondStore->id]);
        $this->assertSame('0.0000', $scoped['unbilled']);
        $stranger = $this->createOrganization(User::factory()->create(), 'Autre organisation');
        $this->assertSame('0.0000', app(FinanceReceivablesService::class)->refundObligationAsOf($stranger, Carbon::today(), null));
        $this->assertSame('0.0000', app(CustomerCreditGuard::class)->exposureExcluding($stranger, $this->customer->id));
    }

    public function test_the_invoice_page_never_shows_a_paid_complement_as_money_owed_back(): void
    {
        $invoice = $this->invoice();
        $this->complement($this->extra);
        $this->pay('400.0000');

        $this->actingAs($this->owner)->get(route('invoices.show', $invoice))->assertOk()
            ->assertInertia(fn ($page) => $page->where('creditSummary.refund_obligation', '0.0000')->where('creditSummary.receivable', '0.0000'));
    }

    public function test_the_credit_limit_counts_the_complement_once(): void
    {
        $this->invoice();
        $this->org->settings = array_replace($this->org->settings, ['customer_credit' => ['enforcement' => 'block']]);
        $this->org->save();
        $this->actingAs($this->owner)->post(route('finance.clients.accounts.terms', $this->customer), ['policy' => 'block', 'financial_status' => 'normal',
            'credit_enabled' => true, 'credit_limit' => '1500'])->assertSessionHasNoErrors();

        $this->complement($this->extra);
        $this->complement($this->small);
        $this->assertFigures('0', '1500');

        $this->expectException(ValidationException::class);
        $this->complement($this->small);
    }
}
