<?php

namespace Tests\Feature\Uat;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\Decimal;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-03 FIX-01 (staging Round 03, SO-000046): with a 30 % deposit policy, an order whose 30 % falls between two
 * cents was refused although the customer had paid exactly the deposit the refusal message displayed. The threshold was
 * compared at the internal 4-decimal scale (30 % of 1 234.57 = 370.3710) while the message showed 370.37.
 * The threshold is now rounded half-up once to the currency precision and compared at that precision.
 */
class Round03DepositThresholdTest extends CommercialFlowTestCase
{
    private Customer $individual;

    private ProductVariant $odd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->individual = $this->createCustomer($this->organization, 'Samira Alaoui', ['type' => 'individual', 'email' => 'samira@example.test',
            'phone' => '0661000000', 'billing_address' => '4 Rue Atlas, Rabat']);
        // A price whose 30 % is not a whole number of cents.
        $this->odd = $this->createProduct($this->organization, 'Lampe Ziz', 'ZIZ-01', ['default_sale_price' => '1234.5700'])->variants->first();
        $this->openStock($this->owner, $this->organization, $this->warehouse, $this->odd, '10.0000');
        $this->actingAs($this->owner);
        $this->put('/settings/commercial-policies/invoicing', ['individual' => 'after_deposit', 'deposit_percent' => '30', 'reason' => 'UAT-FIX-03 FIX-01'])
            ->assertSessionHasNoErrors();
    }

    private function oddOrder(): SalesOrder
    {
        $this->activate($this->owner, $this->organization, $this->store);
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store, $this->individual, ['sale_date' => '2026-10-29']);
        $this->addCatalogLine($this->owner, $order, $this->odd, $this->warehouse, ['quantity' => '1']);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh();
    }

    private function pay(SalesOrder $order, string $amount): void
    {
        $previous = $this->customer;
        $this->customer = $this->individual;
        $this->receipt($amount, [[$order, $amount]]);
        $this->customer = $previous;
        $this->actingAs($this->owner);
    }

    /** The raw 30 % of the order total (4-decimal scale) and the currency-precision threshold; asserts they differ. */
    private function thresholds(SalesOrder $order): array
    {
        $raw = Decimal::divide(Decimal::multiply((string) $order->total_incl_tax, '30.00'), '100');
        $required = CommercialPolicyResolver::depositThreshold((string) $order->total_incl_tax, '30.00', $order->currency_code);
        $this->assertNotSame(Decimal::normalize($raw), $required, 'fixture must produce a sub-cent 30 % (total '.$order->total_incl_tax.')');

        return [$raw, $required];
    }

    /** 370.3700 -> 370.37 (the refusal shows two decimals). */
    private static function twoDp(string $amount): string
    {
        $rounded = Decimal::round($amount, 2);

        return substr($rounded, 0, strpos($rounded, '.') + 3);
    }

    public function test_threshold_is_rounded_half_up_once_to_the_currency_precision(): void
    {
        $this->assertSame('370.3700', CommercialPolicyResolver::depositThreshold('1234.5700', '30.00', 'MAD'));
        $this->assertSame('370.3800', CommercialPolicyResolver::depositThreshold('1234.6000', '30.00', 'MAD'), '370.38 exactly');
        $this->assertSame('0.0100', CommercialPolicyResolver::depositThreshold('0.0500', '10.00', 'MAD'), '0.005 rounds half-up to 0.01');
        $this->assertSame('370.0000', CommercialPolicyResolver::depositThreshold('1234.5700', '30.00', 'JPY'), 'zero-decimal currency');
        $this->assertSame('370.3710', CommercialPolicyResolver::depositThreshold('1234.5700', '30.00', 'TND'), 'three-decimal currency');
    }

    public function test_paying_exactly_the_displayed_deposit_allows_issuing(): void
    {
        $order = $this->oddOrder();
        [, $required] = $this->thresholds($order);
        $displayed = Decimal::round($required, 2);
        $this->pay($order, $displayed);

        $this->assertNull(app(CommercialPolicyResolver::class)->invoiceRefusal($order->fresh(), issuing: true));
        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->where('status', 'draft')->sole();
        $this->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn ($page) => $page->where('issuePolicyBlock', null));
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame('issued', $invoice->fresh()->status->value);
    }

    public function test_one_cent_below_the_threshold_is_refused_with_consistent_amounts(): void
    {
        $order = $this->oddOrder();
        [, $required] = $this->thresholds($order);
        $this->pay($order, Decimal::subtract($required, '0.0100'));

        $detail = app(CommercialPolicyResolver::class)->invoiceRefusalDetail($order->fresh(), issuing: true);
        $this->assertNotNull($detail);
        $this->assertSame('after_deposit', $detail['code']);
        // The message shows the enforced threshold, never a rounded copy of a different internal value.
        $this->assertSame(self::twoDp($required), $detail['required']);
        $this->assertSame(self::twoDp(Decimal::subtract($required, '0.0100')), $detail['paid']);

        $this->post("/sales/orders/{$order->id}/invoices")->assertSessionHasNoErrors();
        $invoice = Invoice::query()->where('sales_order_id', $order->id)->sole();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasErrors('invoice');
        $this->assertSame('draft', $invoice->fresh()->status->value);
    }

    public function test_two_payments_reaching_the_threshold_together_allow_issuing(): void
    {
        // SO-000046 was paid by PAY-000033 + PAY-000034: the sum of posted allocations is what counts.
        $order = $this->oddOrder();
        [, $required] = $this->thresholds($order);
        $first = '200.0000';
        $this->pay($order, $first);
        $this->assertNotNull(app(CommercialPolicyResolver::class)->invoiceRefusal($order->fresh(), issuing: true));
        $this->pay($order, Decimal::subtract($required, $first));

        $this->assertNull(app(CommercialPolicyResolver::class)->invoiceRefusal($order->fresh(), issuing: true));
    }
}
