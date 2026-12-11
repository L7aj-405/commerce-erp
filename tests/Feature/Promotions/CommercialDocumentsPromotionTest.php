<?php

namespace Tests\Feature\Promotions;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\CustomerReturn;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

/**
 * Promotions across the commercial documents of a completed sale: invoice, add-items, exchange and
 * return. New lines get the live campaigns; existing lines keep the snapshot they were sold under.
 */
class CommercialDocumentsPromotionTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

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
    }

    private function variant(string $stock = '50.0000'): ProductVariant
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), '20.0000');
        $product = $this->createProduct($this->org, 'Article '.$this->sequence, null, ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id]);
        $variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, $stock);

        return $variant;
    }

    private function campaign(PromotionType $type, array $attrs = []): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = $attrs['name'] ?? ($type === PromotionType::BuyXGetY ? '2+1' : 'Soldes');
        $promotion->type = $type;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = $type === PromotionType::BuyXGetY ? null : ($attrs['value'] ?? '10.0000');
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->ends_at = $attrs['ends_at'] ?? null;
        $promotion->conditions = $type === PromotionType::BuyXGetY ? ['buy_quantity' => 2, 'get_quantity' => 1, 'bonus_variant_id' => null, 'bonus_mode' => 'auto'] : null;
        $promotion->save();

        return $promotion;
    }

    /** A completed, fully paid POS sale of $quantity × $variant. */
    private function sell(ProductVariant $variant, string $quantity): SalesOrder
    {
        $before = SalesOrder::query()->where('organization_id', $this->org->getKey())->pluck('id')->all();
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse);
        $state = $this->actingAs($this->owner)->postJson("/pos/drafts/{$draft->id}/lines", $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => $quantity]))->assertOk();
        $total = (string) $state->json('active_sale.summary.total');
        $cash = $this->createPosAccount($this->org, 'cash', 'CASH'.(++$this->sequence));
        $this->actingAs($this->owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($cash, $total)], ['expected_total' => $total]))->assertRedirect();

        return SalesOrder::query()->whereKey($draft->id)->firstOrFail();
    }

    public function test_the_invoice_carries_the_promotion_trail_and_the_bonus_flag(): void
    {
        $this->campaign(PromotionType::BuyXGetY);
        $order = $this->sell($this->variant(), '4');
        $this->assertSame(2, $order->lines()->count());

        $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $order, ['invoice_date' => now()->toDateString()]);

        $this->assertSame(2, $invoice->lines->count());
        $bonus = $invoice->lines->firstWhere('is_bonus', true);
        $paid = $invoice->lines->firstWhere('is_bonus', false);
        $this->assertNotNull($bonus);
        $this->assertSame('0.0000', $bonus->total_incl_tax);
        $this->assertSame('200.0000', $bonus->promotion_discount_amount, 'the value given away is on the invoice line');
        $this->assertSame('bonus', $bonus->promotion_snapshot['kind']);
        $this->assertNull($paid->promotion_id);
        $this->assertSame($order->total_incl_tax, $invoice->total_incl_tax, 'the invoice totals the paid lines only');
    }

    public function test_a_promoted_line_keeps_its_campaign_on_the_invoice(): void
    {
        $promotion = $this->campaign(PromotionType::Percentage, ['value' => '10.0000']);
        $order = $this->sell($this->variant(), '2');

        $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $order, ['invoice_date' => now()->toDateString()]);

        $line = $invoice->lines->sole();
        $this->assertSame($promotion->getKey(), (int) $line->promotion_id);
        $this->assertSame('20.0000', $line->promotion_discount_amount);
        $this->assertSame('percentage', $line->promotion_snapshot['applied'][0]['type']);
        $this->assertFalse($line->is_bonus);
    }

    public function test_items_added_to_a_completed_sale_get_todays_campaign_and_old_lines_never_change(): void
    {
        $old = $this->variant();
        $order = $this->sell($old, '1');
        $original = $order->lines()->sole();
        $this->assertSame('120.0000', $original->total_incl_tax);

        $promotion = $this->campaign(PromotionType::Percentage, ['value' => '50.0000']);
        $extra = $this->variant();
        $addendum = app(AddItemsToCompletedPosOrderAction::class)->execute($this->owner, $order->fresh(), (string) Str::uuid(), [['product_variant_id' => $extra->getKey(), 'quantity' => '1']]);

        $added = SalesOrderLine::query()->where('sales_order_addendum_id', $addendum->getKey())->sole();
        $this->assertSame($promotion->getKey(), (int) $added->promotion_id);
        $this->assertSame('60.0000', $added->total_incl_tax, 'the new item is half price');
        $this->assertSame('60.0000', $addendum->added_total);

        // The campaign ends: neither the old line nor the added one is re-priced.
        $promotion->ends_at = CarbonImmutable::now()->subMinute();
        $promotion->save();
        $this->assertSame('120.0000', $original->fresh()->total_incl_tax);
        $this->assertSame('60.0000', $added->fresh()->total_incl_tax);
        $this->assertSame($promotion->getKey(), (int) $added->fresh()->promotion_id);
    }

    public function test_the_completed_lines_are_not_given_a_campaign_that_starts_afterwards(): void
    {
        $order = $this->sell($this->variant(), '2');
        $this->campaign(PromotionType::Percentage, ['value' => '50.0000']);

        $line = $order->lines()->sole()->fresh();
        $this->assertNull($line->promotion_id);
        $this->assertSame('240.0000', $line->total_incl_tax);
    }

    public function test_the_exchange_simulation_prices_the_replacement_with_the_live_campaign(): void
    {
        $sold = $this->variant();
        $order = $this->sell($sold, '1');
        $replacement = $this->variant();
        $payload = [
            'returned_items' => [['sales_order_line_id' => $order->lines()->sole()->id, 'quantity' => '1.0000']],
            'replacement_items' => [['product_variant_id' => $replacement->getKey(), 'quantity' => '1.0000']],
        ];

        $full = $this->actingAs($this->owner)->postJson(route('sales.orders.exchanges.simulate', $order), $payload)->assertOk()->json('data.replacement_total');
        $this->campaign(PromotionType::Percentage, ['value' => '50.0000']);
        $discounted = $this->actingAs($this->owner)->postJson(route('sales.orders.exchanges.simulate', $order), $payload)->assertOk()->json('data.replacement_total');

        $this->assertSame('120.0000', $full);
        $this->assertSame('60.0000', $discounted);
    }

    public function test_returning_a_promoted_line_refunds_what_was_paid_and_a_bonus_line_refunds_nothing(): void
    {
        $this->campaign(PromotionType::Percentage, ['value' => '10.0000']);
        $promotedOrder = $this->sell($this->variant(), '2'); // 2 × 120 - 10% = 216 paid
        $promotedLine = $promotedOrder->lines()->sole();
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $promotedOrder->fresh(), [['sales_order_line_id' => $promotedLine->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('108.0000', $return->total_incl_tax, 'half of what was actually paid, not the catalogue price');

        Promotion::query()->update(['status' => PromotionStatus::Archived->value]);
        $this->campaign(PromotionType::BuyXGetY);
        $bonusOrder = $this->sell($this->variant(), '2'); // 2 paid + 1 free
        $bonusLine = $bonusOrder->lines()->where('is_bonus', true)->sole();
        $bonusReturn = app(CreateCustomerReturnAction::class)->execute($this->owner, $bonusOrder->fresh(), [['sales_order_line_id' => $bonusLine->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('0.0000', $bonusReturn->total_incl_tax, 'a free item refunds nothing');
    }

    public function test_returning_the_paid_units_while_keeping_the_free_one_is_refused(): void
    {
        $this->campaign(PromotionType::BuyXGetY);
        $order = $this->sell($this->variant(), '2'); // 2 paid + 1 free
        $paid = $order->lines()->where('is_bonus', false)->sole();
        $bonus = $order->lines()->where('is_bonus', true)->sole();

        try {
            app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [['sales_order_line_id' => $paid->id, 'quantity' => '2.0000']], 'Retour', 'restock', (string) Str::uuid());
            $this->fail('the free unit must follow the paid ones');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }
        $this->assertSame(0, CustomerReturn::query()->count());

        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [
            ['sales_order_line_id' => $paid->id, 'quantity' => '2.0000'],
            ['sales_order_line_id' => $bonus->id, 'quantity' => '1.0000'],
        ], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('240.0000', $return->total_incl_tax, 'the two paid units are refunded, the free one adds nothing');
    }

    public function test_a_partial_paid_return_that_drops_below_the_threshold_must_take_the_bonus_back(): void
    {
        $this->campaign(PromotionType::BuyXGetY);
        $order = $this->sell($this->variant(), '4'); // 4 paid + 2 free
        $paid = $order->lines()->where('is_bonus', false)->sole();
        $bonus = $order->lines()->where('is_bonus', true)->sole();

        // Keeping 3 paid still earns 1 free: one free unit must go back with the paid unit.
        $this->assertThrows(fn () => app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [['sales_order_line_id' => $paid->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid()), ValidationException::class);

        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [
            ['sales_order_line_id' => $paid->id, 'quantity' => '1.0000'],
            ['sales_order_line_id' => $bonus->id, 'quantity' => '1.0000'],
        ], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('120.0000', $return->total_incl_tax);

        // Keeping 3 paid earns 1 free, which is the one left: returning one more paid unit (2 kept → still 1 free) is fine.
        $second = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [['sales_order_line_id' => $paid->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('120.0000', $second->total_incl_tax);
    }

    public function test_returning_only_the_free_unit_is_always_allowed(): void
    {
        $this->campaign(PromotionType::BuyXGetY);
        $order = $this->sell($this->variant(), '2');
        $bonus = $order->lines()->where('is_bonus', true)->sole();

        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [['sales_order_line_id' => $bonus->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('0.0000', $return->total_incl_tax);
    }
}
