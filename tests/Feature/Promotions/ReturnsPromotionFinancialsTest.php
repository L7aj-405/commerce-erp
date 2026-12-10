<?php

namespace Tests\Feature\Promotions;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\CreditNote;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

/**
 * Financial acceptance criterion: a return refunds what was PAID on the original sale, taken from the
 * historical line snapshot — never today's catalogue price, never an expired campaign.
 *
 * Reference scenario: a 1 000 DH article sold with a 5 % promotion is paid 950 DH. The promotion then
 * expires and the catalogue price moves; returning it refunds 950 DH.
 */
class ReturnsPromotionFinancialsTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $variant;

    private Promotion $promotion;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $settings = $this->org->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->org->settings = $settings;
        $this->org->save();
        $this->activate($this->owner, $this->org, $this->store);

        $tax = $this->createTaxRate($this->org, 'TVA', '20.0000');
        $product = $this->createProduct($this->org, 'Machine', 'MAC-1', ['public_price_ttc' => '1000.0000', 'tax_rate_id' => $tax->id]);
        $this->variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $this->variant, '50.0000');

        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = 'Soldes 5 %';
        $promotion->type = PromotionType::Percentage;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = '5.0000';
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->allows_manual_discount = true;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->save();
        $this->promotion = $promotion;
    }

    private function sell(string $quantity, array $extra = []): SalesOrder
    {
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse);
        $state = $this->actingAs($this->owner)->postJson("/pos/drafts/{$draft->id}/lines", $this->posCatalogLine($this->variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => $quantity] + $extra))->assertOk();
        $total = (string) $state->json('active_sale.summary.total');
        $cash = $this->createPosAccount($this->org, 'cash', 'CASH'.(++$this->sequence));
        $this->actingAs($this->owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($cash, $total)], ['expected_total' => $total]))->assertRedirect();

        return $draft->fresh();
    }

    private function expireAndRepriceCatalogue(): void
    {
        $this->promotion->ends_at = CarbonImmutable::now()->subMinute();
        $this->promotion->save();
        $this->variant->forceFill(['public_price_ttc' => '1100.0000'])->save();
    }

    private function giveBack(SalesOrder $order, string $quantity)
    {
        $line = $order->lines()->orderBy('id')->firstOrFail();

        return app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [['sales_order_line_id' => $line->id, 'quantity' => $quantity]], 'Retour', 'restock', (string) Str::uuid());
    }

    public function test_the_reference_scenario_a_full_return_refunds_950_not_1000(): void
    {
        $order = $this->sell('1');
        $this->assertSame('950.0000', $order->total_incl_tax);

        $this->expireAndRepriceCatalogue();
        $return = $this->giveBack($order, '1');

        $this->assertSame('950.0000', $return->total_incl_tax);
    }

    public function test_a_partial_return_after_expiry_refunds_the_paid_share(): void
    {
        $order = $this->sell('4'); // 3 800 paid
        $this->expireAndRepriceCatalogue();

        $first = $this->giveBack($order, '1');
        $second = $this->giveBack($order, '2');

        // 833.3333 HT x 4 carries the catalogue's own 4-decimal rounding: the paid share is exact to the cent.
        $this->assertEqualsWithDelta(950.0, (float) $first->total_incl_tax, 0.001);
        $this->assertEqualsWithDelta(1900.0, (float) $second->total_incl_tax, 0.001);
    }

    public function test_the_refund_comes_from_the_snapshot_so_a_deleted_campaign_changes_nothing(): void
    {
        $order = $this->sell('1');
        $this->promotion->forceFill(['status' => PromotionStatus::Archived->value])->save();
        PromotionTarget::query()->where('promotion_id', $this->promotion->getKey())->delete();
        $line = $order->lines()->sole();
        $this->assertSame('Soldes 5 %', $line->promotion_name);
        $this->assertSame('percentage', $line->promotion_snapshot['applied'][0]['type']);

        $this->assertSame('950.0000', $this->giveBack($order, '1')->total_incl_tax);
    }

    public function test_multiple_discounts_promotion_and_confirmed_manual_discount_are_both_refunded_net(): void
    {
        // 1 000 - 5 % = 950, then a confirmed 50 DH (HT) manual discount: 950 - 60 TTC = 890.
        $order = $this->sell('1', ['discount_type' => 'fixed', 'discount_value' => '50.0000', 'confirm_additional_discount' => true]);
        $this->assertSame('890.0000', $order->total_incl_tax);

        $this->expireAndRepriceCatalogue();

        $this->assertSame('890.0000', $this->giveBack($order, '1')->total_incl_tax);
    }

    public function test_the_credit_note_carries_the_paid_amount_and_the_invoice_is_untouched(): void
    {
        $order = $this->sell('1');
        // POS completion marks the unit delivered; the invoice and its credit note follow the paid amounts.
        $invoice = app(IssueInvoiceAction::class)->execute($this->owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $order, ['invoice_date' => now()->toDateString()]));
        $this->assertSame('950.0000', $invoice->total_incl_tax);
        $this->expireAndRepriceCatalogue();

        $return = $this->giveBack($order, '1');
        $note = CreditNote::query()->where('customer_return_id', $return->id)->sole();
        app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);

        $this->assertSame('950.0000', $note->fresh()->total_incl_tax);
        $this->assertSame('950.0000', $invoice->fresh()->total_incl_tax);
    }

    public function test_the_same_units_can_never_be_refunded_twice(): void
    {
        $order = $this->sell('2');
        $this->giveBack($order, '2');

        $this->expectException(ValidationException::class);
        $this->giveBack($order, '1');
    }

    public function test_an_exchange_values_the_returned_article_at_what_was_paid(): void
    {
        $order = $this->sell('1');
        $tax = $this->createTaxRate($this->org, 'TVA2', '20.0000');
        $other = $this->createProduct($this->org, 'Autre machine', 'MAC-2', ['public_price_ttc' => '1200.0000', 'tax_rate_id' => $tax->id])->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $other, '5.0000');
        $this->expireAndRepriceCatalogue();

        $simulation = $this->actingAs($this->owner)->postJson(route('sales.orders.exchanges.simulate', $order), [
            'returned_items' => [['sales_order_line_id' => $order->lines()->sole()->id, 'quantity' => '1.0000']],
            'replacement_items' => [['product_variant_id' => $other->id, 'quantity' => '1.0000']],
        ])->assertOk()->json('data');

        $this->assertSame('950.0000', $simulation['returned_total']);
        $this->assertSame('1200.0000', $simulation['replacement_total']);
        $this->assertSame('250.0000', $simulation['difference'], 'the customer pays the difference to what they really paid');
    }
}
