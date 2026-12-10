<?php

namespace Tests\Feature\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\AuditLog;
use App\Models\FinancialAccount;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Pos\PosDraftPriceRevalidator;
use App\Services\Promotions\PromotionBonusService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Tests\Support\PosTestCase;

/**
 * Buy X get Y: bonus lines are real catalogue lines, priced at zero, derived from the paid lines,
 * kept in step with them, and impossible to edit or duplicate by hand.
 */
class BuyXGetYBonusTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private SalesOrder $draft;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $this->activate($this->owner, $this->org, $this->store);
        $this->draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse);
    }

    private function variant(string $stock = '50.0000', array $attributes = []): ProductVariant
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), '20.0000');
        $product = $this->createProduct($this->org, 'Article '.$this->sequence, null, $attributes + ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id]);
        $variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, $stock);

        return $variant;
    }

    private function bonusCampaign(array $conditions = [], array $attrs = []): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = $attrs['name'] ?? '2 achetés, 1 offert';
        $promotion->type = PromotionType::BuyXGetY;
        $promotion->status = $attrs['status'] ?? PromotionStatus::Active;
        $promotion->value = null;
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = $attrs['conflict_mode'] ?? PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->ends_at = $attrs['ends_at'] ?? null;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->conditions = $conditions + ['buy_quantity' => 2, 'get_quantity' => 1, 'bonus_variant_id' => null, 'bonus_mode' => 'auto'];
        $promotion->save();

        return $promotion;
    }

    private function addLine(ProductVariant $variant, string $qty): SalesOrderLine
    {
        $this->actingAs($this->owner)->postJson(
            "/pos/drafts/{$this->draft->id}/lines",
            $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => $qty]),
        )->assertOk();

        return SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->where('product_variant_id', $variant->getKey())->where('is_bonus', false)->firstOrFail();
    }

    /** @return Collection<int, SalesOrderLine> */
    private function bonusLines()
    {
        return SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->where('is_bonus', true)->get();
    }

    public function test_buying_the_threshold_adds_a_free_line_of_the_same_article(): void
    {
        $promotion = $this->bonusCampaign();
        $paid = $this->addLine($this->variant(), '4');

        $bonus = $this->bonusLines();
        $this->assertCount(1, $bonus);
        $line = $bonus->first();
        $this->assertSame('2.0000', $line->quantity);
        $this->assertSame($paid->product_variant_id, $line->product_variant_id, 'the bonus is a real catalogue article');
        $this->assertSame($paid->getKey(), (int) $line->bonus_source_line_id);
        $this->assertSame($promotion->getKey(), (int) $line->bonus_promotion_id);
        $this->assertTrue($line->is_bonus);
        // Zero net: revenue and VAT are zero, the value given away is on the snapshot.
        $this->assertSame('100.0000', $line->unit_price_excl_tax);
        $this->assertSame('200.0000', $line->promotion_discount_amount);
        $this->assertSame('0.0000', $line->taxable_amount);
        $this->assertSame('0.0000', $line->tax_amount);
        $this->assertSame('0.0000', $line->total_incl_tax);
        $this->assertSame('bonus', $line->promotion_snapshot['kind']);
        $this->assertSame(2, $line->promotion_snapshot['bonus']['granted']);
        $this->assertSame('480.0000', $this->draft->fresh()->total_incl_tax, 'only the 4 paid units are charged');
        $this->assertSame(1, AuditLog::query()->where('event', 'sales_order.bonus_granted')->count());
    }

    public function test_below_the_threshold_there_is_no_bonus(): void
    {
        $this->bonusCampaign();
        $this->addLine($this->variant(), '1');

        $this->assertCount(0, $this->bonusLines());
    }

    public function test_the_bonus_follows_the_paid_quantity_and_disappears_when_it_no_longer_qualifies(): void
    {
        $this->bonusCampaign();
        $paid = $this->addLine($this->variant(), '4');
        $this->assertSame('2.0000', $this->bonusLines()->first()->quantity);

        $this->actingAs($this->owner)->patchJson("/pos/drafts/{$this->draft->id}/lines/{$paid->id}", $this->posCatalogLine($paid->productVariant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '6']))->assertOk();
        $this->assertSame('3.0000', $this->bonusLines()->first()->quantity);
        $this->assertCount(1, $this->bonusLines(), 'never a second bonus line for the same paid line and campaign');

        $this->actingAs($this->owner)->patchJson("/pos/drafts/{$this->draft->id}/lines/{$paid->id}", $this->posCatalogLine($paid->productVariant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '1']))->assertOk();
        $this->assertCount(0, $this->bonusLines());

        $this->actingAs($this->owner)->patchJson("/pos/drafts/{$this->draft->id}/lines/{$paid->id}", $this->posCatalogLine($paid->productVariant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '2']))->assertOk();
        $this->assertCount(1, $this->bonusLines());
        $this->actingAs($this->owner)->deleteJson("/pos/drafts/{$this->draft->id}/lines/{$paid->id}")->assertOk();
        $this->assertCount(0, $this->bonusLines(), 'removing the paid line removes the bonus');
    }

    public function test_a_different_catalogue_article_can_be_the_bonus(): void
    {
        $gift = $this->variant('10.0000');
        $this->bonusCampaign(['bonus_variant_id' => $gift->getKey()]);
        $paid = $this->addLine($this->variant(), '2');

        $bonus = $this->bonusLines();
        $this->assertCount(1, $bonus);
        $this->assertSame($gift->getKey(), (int) $bonus->first()->product_variant_id);
        $this->assertSame($paid->getKey(), (int) $bonus->first()->bonus_source_line_id);
        $this->assertSame('1.0000', $bonus->first()->quantity);
    }

    public function test_a_bonus_line_reserves_stock_in_the_warehouse_like_any_line(): void
    {
        $this->bonusCampaign();
        $this->addLine($this->variant(), '4');

        $line = $this->bonusLines()->first();
        $this->assertEqualsWithDelta(2.0, (float) $line->allocations()->sum('quantity'), 0.0001);
        $this->assertSame($this->warehouse->getKey(), (int) $line->allocations()->first()->warehouse_id);
    }

    public function test_insufficient_bonus_stock_caps_the_gift_and_never_goes_negative(): void
    {
        $this->bonusCampaign();
        // 5 in stock: 4 paid + at most 1 bonus although 2 are owed.
        $this->addLine($this->variant('5.0000'), '4');

        $bonus = $this->bonusLines()->first();
        $this->assertSame('1.0000', $bonus->quantity);
        $this->assertSame(2, $bonus->promotion_snapshot['bonus']['requested']);
        $this->assertSame(1, $bonus->promotion_snapshot['bonus']['granted']);
    }

    public function test_no_stock_left_for_the_bonus_means_no_bonus_line(): void
    {
        $this->bonusCampaign();
        $this->addLine($this->variant('4.0000'), '4');

        $this->assertCount(0, $this->bonusLines());
    }

    public function test_a_bonus_line_cannot_be_edited_repriced_or_deleted_by_hand(): void
    {
        $this->bonusCampaign();
        $this->addLine($this->variant(), '4');
        $bonus = $this->bonusLines()->first();

        $this->actingAs($this->owner)->patchJson("/pos/drafts/{$this->draft->id}/lines/{$bonus->id}", $this->posCatalogLine($bonus->productVariant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '9']))->assertStatus(422);
        $this->actingAs($this->owner)->deleteJson("/pos/drafts/{$this->draft->id}/lines/{$bonus->id}")->assertStatus(422);

        $fresh = $bonus->fresh();
        $this->assertSame('2.0000', $fresh->quantity);
        $this->assertSame('0.0000', $fresh->total_incl_tax);
    }

    public function test_a_client_cannot_inject_a_bonus_line_through_the_line_endpoint(): void
    {
        $variant = $this->variant();
        $this->actingAs($this->owner)->postJson(
            "/pos/drafts/{$this->draft->id}/lines",
            $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '1', 'is_bonus' => true, 'unit_price_excl_tax' => '0', 'promotion_discount_amount' => '100']),
        );

        $this->assertCount(0, $this->bonusLines());
        $line = SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->first();
        $this->assertFalse((bool) $line?->is_bonus);
    }

    public function test_an_expired_campaign_removes_its_bonus_at_checkout_and_the_seller_is_warned(): void
    {
        $promotion = $this->bonusCampaign();
        $this->addLine($this->variant(), '4');
        $this->assertCount(1, $this->bonusLines());

        $promotion->ends_at = CarbonImmutable::now()->subMinute();
        $promotion->save();

        $result = app(PosDraftPriceRevalidator::class)->revalidate($this->owner, $this->org, $this->store, $this->draft->id);

        $this->assertCount(0, $this->bonusLines());
        $this->assertTrue($result['changed']);
        $this->assertSame('removed', $result['changes'][0]['reason']);
    }

    public function test_exclude_existing_keeps_a_price_promoted_line_out_of_the_bonus(): void
    {
        $price = new Promotion;
        $price->organization_id = $this->org->getKey();
        $price->name = 'Prix';
        $price->type = PromotionType::Percentage;
        $price->status = PromotionStatus::Active;
        $price->value = '10.0000';
        $price->amount_basis = 'ttc';
        $price->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $price->applies_to_all = true;
        $price->activated_at = CarbonImmutable::now()->subDays(2);
        $price->save();
        $this->bonusCampaign();

        $this->addLine($this->variant(), '4');
        $this->assertCount(0, $this->bonusLines(), 'a line already discounted by a campaign does not also get a bonus');

        // Cumulative opts in.
        $this->draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse);
        Promotion::query()->where('type', PromotionType::BuyXGetY->value)->update(['conflict_mode' => PromotionConflictMode::Cumulative->value]);
        $this->addLine($this->variant(), '4');
        $this->assertCount(1, $this->bonusLines());
    }

    public function test_a_confirm_mode_campaign_offers_the_bonus_without_adding_it(): void
    {
        $promotion = $this->bonusCampaign(['bonus_mode' => 'confirm']);
        $paid = $this->addLine($this->variant(), '4');

        $this->assertCount(0, $this->bonusLines());
        $result = app(PromotionBonusService::class)->sync($this->owner, $this->draft);
        $this->assertCount(1, $result['offers']);
        $this->assertSame(2, $result['offers'][0]['quantity']);

        app(PromotionBonusService::class)->sync($this->owner, $this->draft, [['promotion_id' => $promotion->getKey(), 'source_line_id' => $paid->getKey()]]);
        $this->assertCount(1, $this->bonusLines());
        // Once accepted it is maintained like an automatic bonus.
        $this->actingAs($this->owner)->patchJson("/pos/drafts/{$this->draft->id}/lines/{$paid->id}", $this->posCatalogLine($paid->productVariant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '6']))->assertOk();
        $this->assertSame('3.0000', $this->bonusLines()->first()->quantity);
    }

    public function test_the_unique_key_forbids_a_duplicate_bonus_even_when_forced(): void
    {
        $this->bonusCampaign();
        $this->addLine($this->variant(), '4');
        $bonus = $this->bonusLines()->first();

        $this->expectException(QueryException::class);
        $copy = $bonus->replicate();
        $copy->forceFill($bonus->only(['organization_id', 'sales_order_id', 'bonus_promotion_id', 'bonus_source_line_id']));
        $copy->save();
    }

    private function pay(SalesOrder $draft, string $amount, array $overrides = [])
    {
        $cash = FinancialAccount::query()->where('organization_id', $this->org->getKey())->first()
            ?? $this->createPosAccount($this->org, 'cash', 'CASH');

        return $this->actingAs($this->owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($cash, $amount)], $overrides));
    }

    public function test_completing_a_sale_with_a_bonus_charges_only_the_paid_lines_and_moves_the_stock_of_both(): void
    {
        $this->bonusCampaign();
        $variant = $this->variant('10.0000');
        $this->addLine($variant, '4');
        $this->assertCount(1, $this->bonusLines());

        $this->pay($this->draft, '480.0000', ['expected_total' => '480.0000'])->assertRedirect();

        $order = $this->draft->fresh();
        $this->assertSame('480.0000', $order->total_incl_tax);
        $this->assertSame(2, $order->lines()->count(), 'the paid line and the bonus line are both on the sale');
        $bonus = $order->lines()->where('is_bonus', true)->firstOrFail();
        $this->assertSame('0.0000', $bonus->total_incl_tax);
        $this->assertSame('bonus', $bonus->promotion_snapshot['kind'], 'the snapshot survives completion');
        // 4 paid + 2 free left the warehouse.
        $balance = InventoryBalance::query()->where('product_variant_id', $variant->getKey())->where('warehouse_id', $this->warehouse->getKey())->firstOrFail();
        $this->assertEqualsWithDelta(4.0, (float) $balance->on_hand, 0.0001);
    }

    public function test_when_another_sale_takes_the_stock_the_bonus_is_cut_at_checkout_and_stock_stays_non_negative(): void
    {
        $this->bonusCampaign();
        $variant = $this->variant('5.0000');
        $this->addLine($variant, '2'); // 2 paid + 1 bonus
        $this->assertSame('1.0000', $this->bonusLines()->first()->quantity);

        // A second terminal sells 3 of the 5 units first (a plain article line, no campaign involved).
        Promotion::query()->update(['status' => PromotionStatus::Paused->value]);
        $other = $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse);
        $this->actingAs($this->owner)->postJson("/pos/drafts/{$other->id}/lines", $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '3']))->assertOk();
        $this->pay($other, '360.0000', ['expected_total' => '360.0000'])->assertRedirect();
        Promotion::query()->update(['status' => PromotionStatus::Active->value]);

        // 2 left on the shelf: the first draft keeps its 2 paid units, so no unit is left for the bonus.
        $response = $this->pay($this->draft, '240.0000', ['expected_total' => '240.0000'])->assertStatus(409);
        $this->assertCount(0, $this->bonusLines());
        $this->assertSame('removed', $response->json('price_change.changes.0.reason'));

        $balance = InventoryBalance::query()->where('product_variant_id', $variant->getKey())->firstOrFail();
        $this->assertGreaterThanOrEqual(0.0, (float) $balance->on_hand);
    }
}
