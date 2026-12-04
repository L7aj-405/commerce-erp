<?php

namespace Tests\Feature\Exchanges;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Exchanges\CreateCustomerExchangeAction;
use App\Actions\Exchanges\FulfillCustomerExchangeReplacementAction;
use App\Actions\Exchanges\ReceiveCustomerExchangeReturnAction;
use App\Enums\InvoiceStatus;
use App\Models\CreditNote;
use App\Models\CustomerExchange;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\PaymentRefund;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Returns\ExchangeSettlement;
use App\Services\SalesOrderPaymentCalculator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PosTestCase;

/**
 * An exchange is supported before invoicing, with a draft invoice and after issuance. A 1000 MAD POS sale is exchanged
 * for a cheaper (700), equal (1000) or dearer (1500) article; the paid amount varies per scenario.
 */
class ExchangeInvoiceLifecycleTest extends PosTestCase
{
    public function test_exchange_before_invoicing_needs_no_invoice_creates_no_credit_note_and_nets_the_next_invoice(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000');
        $this->assertSame(0, Invoice::query()->count());
        $exchange = $this->exchange($owner, $order, $warehouse, '700.0000');

        $this->receiveAndFulfill($owner, $exchange);
        $this->assertSame(0, CreditNote::query()->count(), 'No credit note against a nonexistent invoice.');
        $this->assertSame('not_required', $exchange->customerReturn->fresh()->financial_status);

        // First invoice: the returned article is excluded, the delivered replacement is included.
        $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh());
        $this->assertSame('700.0000', (string) $invoice->total_incl_tax);
        $this->assertSame(1, $invoice->lines()->count());
        $this->assertSame('1.0000', (string) $invoice->lines()->sole()->quantity);
        // Cheaper replacement on a fully paid order: 300 is owed back, nothing is refunded automatically.
        $this->assertSame(['direction' => 'refund', 'amount' => '300.0000'], $this->requirement($exchange));
        $this->assertSame(0, PaymentRefund::query()->count());
    }

    public function test_exchange_with_an_existing_draft_invalidates_it_and_blocks_stale_issuance_then_rebuilds_the_draft(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000', '400.0000');
        $stale = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh());
        $this->assertSame(InvoiceStatus::Draft, $stale->status);

        $exchange = $this->exchange($owner, $order, $warehouse, '1500.0000');
        $this->assertSame(InvoiceStatus::Cancelled, $stale->fresh()->status, 'The obsolete draft is cancelled, not deleted.');
        $this->assertNotNull($stale->fresh()->cancellation_reason);
        try {
            app(IssueInvoiceAction::class)->execute($owner, $stale->fresh());
            $this->fail('A stale draft must never be issued.');
        } catch (ValidationException) {
        }
        // While the exchange is open no new draft can be made either.
        try {
            app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh());
            $this->fail('No invoice while the exchange is in progress.');
        } catch (ValidationException) {
        }

        $this->receiveAndFulfill($owner, $exchange);
        $rebuilt = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh());
        $this->assertSame('1500.0000', (string) $rebuilt->total_incl_tax);
        $this->assertSame(0, CreditNote::query()->count());
        // Partially paid: 400 paid, the 500 difference is to collect, nothing is owed back.
        $this->assertSame(['direction' => 'payment', 'amount' => '500.0000'], $this->requirement($exchange));
        $this->assertSame('0.0000', app(SalesOrderPaymentCalculator::class)->owedBackAmount($order->fresh()));
        // Three distinct figures: exchange price difference 500, exchange settlement still to collect 500, and the whole
        // customer balance 1100 (1500 commercial - 400 paid). The exchange awaits settlement yet an invoice exists.
        $this->assertSame('awaiting_settlement', $exchange->fresh()->status);
        $this->assertSame('500.0000', (string) $exchange->fresh()->difference_amount);
        $this->assertSame('1100.0000', app(ExchangeSettlement::class)->requirement($exchange->fresh())['balance_due']);
        $this->assertSame('400.0000', app(SalesOrderPaymentCalculator::class)->summary($order->fresh())['paid']);
        $this->assertSame(0, PaymentRefund::query()->count());
    }

    public function test_exchange_after_issuance_keeps_the_original_invoice_and_issues_exactly_one_credit_note(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000');
        $invoice = app(IssueInvoiceAction::class)->execute($owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh()));
        $totalBefore = (string) $invoice->total_incl_tax;
        $exchange = $this->exchange($owner, $order, $warehouse, '1000.0000');
        $this->receiveAndFulfill($owner, $exchange);

        $this->assertSame(InvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame($totalBefore, (string) $invoice->fresh()->total_incl_tax, 'Issued snapshot untouched.');
        $this->assertSame(1, CreditNote::query()->where('status', 'issued')->count());
        $this->assertSame('completed', $exchange->fresh()->status);
        $this->assertSame(0, PaymentRefund::query()->count());
    }

    public function test_receiving_and_fulfilling_twice_never_duplicates_stock_or_documents(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000');
        $exchange = $this->exchange($owner, $order, $warehouse, '1000.0000');
        $this->receiveAndFulfill($owner, $exchange);
        $movements = InventoryMovement::query()->count();
        foreach ([ReceiveCustomerExchangeReturnAction::class, FulfillCustomerExchangeReplacementAction::class] as $action) {
            try {
                app($action)->execute($owner, $exchange->fresh());
            } catch (ValidationException) {
            }
        }
        $this->assertSame($movements, InventoryMovement::query()->count());
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'customer_return')->count());
        $this->assertSame(0, CreditNote::query()->count());
    }

    public function test_barely_paid_sale_with_a_dearer_replacement_owes_no_refund(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000', '100.0000');
        $exchange = $this->exchange($owner, $order, $warehouse, '1500.0000');
        $this->receiveAndFulfill($owner, $exchange);

        // 100 paid against a new commercial total of 1500: 500 more is expected, 1400 remains due, nothing is owed back.
        $this->assertSame(['direction' => 'payment', 'amount' => '500.0000'], $this->requirement($exchange));
        $this->assertSame('1400.0000', app(ExchangeSettlement::class)->requirement($exchange->fresh())['balance_due']);
        $this->assertSame('0.0000', app(ExchangeSettlement::class)->requirement($exchange->fresh())['owed_back']);
    }

    public function test_order_detail_shows_exchange_before_invoicing_with_linked_operation_and_origin(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000', '400.0000');
        $this->actingAs($owner)->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.createExchange', true)->where('exchangeBlockedReason', null));

        $exchange = $this->exchange($owner, $order, $warehouse, '1500.0000');
        $this->receiveAndFulfill($owner, $exchange);
        $returnLineId = $order->lines()->whereNull('sales_order_addendum_id')->firstOrFail()->id;
        $replacementLineId = $order->lines()->whereNotNull('sales_order_addendum_id')->firstOrFail()->id;

        $this->actingAs($owner)->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$returnLineId.origin", 'original')
            ->where("lineReturns.$returnLineId.status", 'full')
            ->where("lineReturns.$replacementLineId.origin", 'exchange_replacement')
            ->where("lineReturns.$replacementLineId.origin_exchange", $exchange->exchange_number)
            ->where("exchangeDetails.{$exchange->id}.return_received", true)
            ->where("exchangeDetails.{$exchange->id}.replacement_delivered", true)
            ->where("exchangeDetails.{$exchange->id}.settlement.direction", 'payment')
            ->where("exchangeDetails.{$exchange->id}.settlement.amount", '500.0000')
            ->has("exchangeDetails.{$exchange->id}.replacement_items", 1)
            // Exchange totals are not double counted: the order total is the original plus the replacement only.
            ->where('order.total_incl_tax', '2500.0000')
            ->where('financialRecap.returns', '1000.0000')
            ->where('financialRecap.net_commercial', '1500.0000'));
    }

    public function test_blocked_exchange_explains_why_instead_of_silently_hiding_the_action(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000');
        $this->exchange($owner, $order, $warehouse, '700.0000'); // claims the only unit

        $this->actingAs($owner)->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.createExchange', false)
            ->where('exchangeBlockedReason', __('returns.nothing_returnable_for_exchange')));
    }

    public function test_exchange_money_details_and_settlement_are_hidden_without_payment_and_exchange_view_permissions(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000', '400.0000');
        $exchange = $this->receiveAndFulfill($owner, $this->exchange($owner, $order, $warehouse, '1500.0000'));
        $viewer = User::factory()->create();
        $this->addOrganizationMember($order->organization, $viewer, ['sales_orders.view']);
        $this->addStoreMember($order->store, $viewer);
        $this->activate($viewer, $order->organization, $order->store);

        $this->actingAs($viewer)->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('financialRecap', null)
            ->where("exchangeDetails.{$exchange->id}.return_id", null)
            ->missing("exchangeDetails.{$exchange->id}.settlement")
            ->missing("exchangeDetails.{$exchange->id}.payments")
            ->missing("exchangeDetails.{$exchange->id}.credit_notes"));
    }

    public function test_exchange_creation_keeps_its_structural_restrictions(): void
    {
        [$owner, $order, $warehouse] = $this->sale('1000.0000');
        $replacement = $this->createProduct($order->organization, 'LC-NOSTOCK', 'LC-NOSTOCK', ['default_sale_price' => '700.0000'])->variants->first();
        try {
            $this->createExchange($owner, $order, $replacement->id);
            $this->fail('Insufficient replacement stock must still refuse the exchange.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('customer_exchanges', 0);
            $this->assertDatabaseCount('customer_returns', 0);
        }
    }

    /** @return array{direction: string, amount: string} */
    private function requirement(CustomerExchange $exchange): array
    {
        $row = app(ExchangeSettlement::class)->requirement($exchange->fresh());

        return ['direction' => $row['direction'], 'amount' => $row['amount']];
    }

    private function exchange(User $owner, SalesOrder $order, $warehouse, string $replacementPrice): CustomerExchange
    {
        return $this->createExchange($owner, $order, $this->variant($owner, $warehouse, 'LC-'.Str::random(6), $replacementPrice, '2.0000')->id);
    }

    private function createExchange(User $owner, SalesOrder $order, int $replacementVariantId): CustomerExchange
    {
        return app(CreateCustomerExchangeAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(), [
            ['sales_order_line_id' => $order->lines()->whereNull('sales_order_addendum_id')->firstOrFail()->id, 'quantity' => '1.0000'],
        ], [['product_variant_id' => $replacementVariantId, 'quantity' => '1.0000']], 'Échange client', 'restock');
    }

    private function receiveAndFulfill(User $owner, CustomerExchange $exchange): CustomerExchange
    {
        app(ReceiveCustomerExchangeReturnAction::class)->execute($owner, $exchange);

        return app(FulfillCustomerExchangeReplacementAction::class)->execute($owner, $exchange->fresh())->fresh();
    }

    private function variant(User $owner, $warehouse, string $sku, string $price, string $stock)
    {
        $organization = $warehouse->organization;
        $variant = $this->createProduct($organization, $sku, $sku, ['default_sale_price' => $price])->variants->first();
        $this->openStock($owner, $organization, $warehouse, $variant, $stock);

        return $variant;
    }

    /** @return array{User,SalesOrder,Warehouse} a delivered POS sale of one article, paid in full or in part */
    private function sale(string $price, ?string $paid = null): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $settings = $organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_minutes' => 10080, 'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $organization->settings = $settings;
        $organization->save();
        $variant = $this->createProduct($organization, 'Product A', 'LC-A', ['default_sale_price' => $price])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '2.0000');
        $payload = $this->posPayload($warehouse, [$this->posCatalogLine($variant)]);
        if ($paid !== null) {
            $payload['payments'][0]['amount'] = $paid;
            $payload['payments'][0]['cash_received'] = $paid;
        }
        $this->actingAs($owner)->post(route('pos.sales.store'), $payload)->assertRedirect();

        return [$owner, SalesOrder::query()->where('organization_id', $organization->id)->sole()->fresh(['lines']), $warehouse];
    }
}
