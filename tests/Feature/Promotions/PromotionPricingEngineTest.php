<?php

namespace Tests\Feature\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Enums\SalesOrderDiscountType;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Models\Store;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\ProductPriceResolver;
use App\Services\Promotions\PromotionOutcome;
use App\Services\Promotions\PromotionPricingEngine;
use App\Services\SalesLineCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

class PromotionPricingEngineTest extends PosTestCase
{
    private Organization $org;

    private Store $store;

    private TaxRate $tax;

    private int $sequence = 0;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $owner = User::factory()->create();
        $this->org = $this->createOrganization($owner);
        $this->store = $this->createStore($this->org, $owner);
        $this->tax = $this->createTaxRate($this->org, 'TVA 20', '20.0000');
    }

    /** A normal (non-promoted) variant: 120 TTC = 100 HT at 20%. */
    private function variant(array $attributes = [], ?Organization $org = null): ProductVariant
    {
        $org ??= $this->org;
        $tax = $org->is($this->org) ? $this->tax : $this->createTaxRate($org, 'TVA', '20.0000');
        $product = $this->createProduct($org, 'Article '.(++$this->sequence), null, $attributes + ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id]);

        return $product->variants->first()->setRelation('product', $product);
    }

    /** An imported-promo variant: regular 120 TTC, promo 96 TTC (80 HT). */
    private function importedPromoVariant(): ProductVariant
    {
        return $this->variant(['public_price_ttc' => '96.0000', 'regular_sale_price' => '120.0000', 'promotional_sale_price' => '96.0000']);
    }

    /** @param list<array{0: PromotionTargetType, 1: int, 2?: bool}> $targets */
    private function promo(array $attrs = [], array $targets = [], ?Organization $org = null): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = ($org ?? $this->org)->getKey();
        $promotion->name = $attrs['name'] ?? 'Campagne '.(++$this->sequence);
        $promotion->type = $attrs['type'] ?? PromotionType::Percentage;
        $promotion->status = $attrs['status'] ?? PromotionStatus::Active;
        $promotion->value = $attrs['value'] ?? '10.0000';
        $promotion->amount_basis = $attrs['amount_basis'] ?? 'ttc';
        $promotion->conditions = $attrs['conditions'] ?? null;
        $promotion->conflict_mode = $attrs['conflict_mode'] ?? PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = $attrs['applies_to_all'] ?? true;
        $promotion->channels = $attrs['channels'] ?? null;
        $promotion->starts_at = $attrs['starts_at'] ?? null;
        $promotion->ends_at = $attrs['ends_at'] ?? null;
        $promotion->activated_at = $attrs['activated_at'] ?? CarbonImmutable::now()->subDay();
        $promotion->appearance = $attrs['appearance'] ?? null;
        $promotion->save();
        foreach ($targets as $row) {
            $target = new PromotionTarget;
            $target->organization_id = $promotion->organization_id;
            $target->promotion_id = $promotion->getKey();
            $target->target_type = $row[0];
            $target->target_id = $row[1];
            $target->is_exclusion = $row[2] ?? false;
            $target->save();
        }

        return $promotion;
    }

    private function price(ProductVariant $variant, string $qty = '1', string $channel = 'pos', ?Store $store = null): PromotionOutcome
    {
        $store ??= $this->store;
        $resolved = app(ProductPriceResolver::class)->resolve($variant, $store);

        return app(PromotionPricingEngine::class)->price(
            $variant, $store->getKey(), $channel, $qty, (string) $resolved['unit_price_ht'], (string) $resolved['tax_rate_value'], $resolved,
        );
    }

    public function test_percentage_discount_applies_to_the_line_subtotal(): void
    {
        $this->promo(['value' => '10.0000']);

        $outcome = $this->price($this->variant(), '2');

        $this->assertSame('20.0000', $outcome->discountAmount);
        $this->assertSame('90.0000', $outcome->netUnitExclTax);
        $this->assertSame('100.0000', $outcome->baseUnitExclTax);
        $this->assertCount(1, $outcome->applied);
    }

    public function test_a_ttc_fixed_amount_is_converted_to_ht_with_the_line_tax_rate(): void
    {
        $this->promo(['type' => PromotionType::FixedAmount, 'value' => '12.0000']);

        $this->assertSame('30.0000', $this->price($this->variant(), '3')->discountAmount); // 12 TTC = 10 HT x 3
    }

    public function test_an_ht_fixed_amount_is_used_as_is(): void
    {
        $this->promo(['type' => PromotionType::FixedAmount, 'value' => '12.0000', 'amount_basis' => 'ht']);

        $this->assertSame('36.0000', $this->price($this->variant(), '3')->discountAmount);
    }

    public function test_a_fixed_promotional_price_discounts_down_to_that_price(): void
    {
        $this->promo(['type' => PromotionType::FixedPrice, 'value' => '96.0000']); // 96 TTC = 80 HT

        $outcome = $this->price($this->variant(), '2');

        $this->assertSame('40.0000', $outcome->discountAmount);
        $this->assertSame('80.0000', $outcome->netUnitExclTax);
    }

    public function test_a_fixed_price_that_is_not_below_the_current_price_is_not_a_promotion(): void
    {
        $this->promo(['type' => PromotionType::FixedPrice, 'value' => '150.0000']);

        $this->assertFalse($this->price($this->variant())->hasDiscount());
    }

    public function test_a_discount_can_never_exceed_the_subtotal_or_make_a_negative_price(): void
    {
        $this->promo(['type' => PromotionType::FixedAmount, 'value' => '500.0000']);

        $outcome = $this->price($this->variant(), '2');

        $this->assertSame('200.0000', $outcome->discountAmount);
        $this->assertSame('0.0000', $outcome->netUnitExclTax);
    }

    public function test_quantity_tiers_pick_the_highest_tier_reached(): void
    {
        $this->promo(['type' => PromotionType::QuantityTier, 'value' => null, 'conditions' => ['tiers' => [
            ['min_quantity' => 3, 'type' => 'percentage', 'value' => '5'],
            ['min_quantity' => 10, 'type' => 'percentage', 'value' => '15'],
        ]]]);
        $variant = $this->variant();

        $this->assertFalse($this->price($variant, '2')->hasDiscount());
        $this->assertSame('25.0000', $this->price($variant, '5')->discountAmount);   // 5% of 500
        $this->assertSame('180.0000', $this->price($variant, '12')->discountAmount); // 15% of 1200
        $this->assertSame(10, $this->price($variant, '12')->applied[0]['tier']['min_quantity']);
    }

    public function test_default_mode_excludes_a_product_already_on_an_imported_promotion(): void
    {
        $this->promo();

        $outcome = $this->price($this->importedPromoVariant());

        $this->assertFalse($outcome->hasDiscount());
        $this->assertSame('imported_promotion', $outcome->excluded[0]['reason']);
    }

    public function test_cumulative_mode_stacks_on_top_of_the_imported_promotion(): void
    {
        $this->promo(['conflict_mode' => PromotionConflictMode::Cumulative, 'value' => '10.0000']);

        $outcome = $this->price($this->importedPromoVariant()); // 80 HT after the Woo promo

        $this->assertSame('8.0000', $outcome->discountAmount);
        $this->assertSame('72.0000', $outcome->netUnitExclTax);
    }

    public function test_best_offer_replaces_the_imported_promotion_only_when_strictly_cheaper(): void
    {
        $this->promo(['conflict_mode' => PromotionConflictMode::BestOffer, 'value' => '30.0000']);
        $better = $this->price($this->importedPromoVariant()); // 30% off the 100 regular = 70 < 80

        $this->assertTrue($better->replacedImported);
        $this->assertSame('100.0000', $better->baseUnitExclTax);
        $this->assertSame('30.0000', $better->discountAmount);
        $this->assertSame('70.0000', $better->netUnitExclTax);

        Promotion::query()->delete();
        $this->promo(['conflict_mode' => PromotionConflictMode::BestOffer, 'value' => '10.0000']);
        $worse = $this->price($this->importedPromoVariant()); // 90 >= 80: the Woo promotion stays

        $this->assertFalse($worse->hasDiscount());
        $this->assertSame('better_offer_exists', $worse->excluded[0]['reason']);
    }

    public function test_of_two_exclusive_campaigns_the_one_live_first_is_protected(): void
    {
        $older = $this->promo(['name' => 'Ancienne', 'value' => '10.0000', 'activated_at' => CarbonImmutable::now()->subDays(5)]);
        $this->promo(['name' => 'Nouvelle', 'value' => '50.0000', 'activated_at' => CarbonImmutable::now()->subDay()]);

        $outcome = $this->price($this->variant());

        $this->assertSame($older->getKey(), $outcome->applied[0]['promotion_id']);
        $this->assertSame('existing_campaign', $outcome->excluded[0]['reason']);
        $this->assertSame('10.0000', $outcome->discountAmount);
    }

    public function test_cumulative_campaigns_stack_sequentially(): void
    {
        $this->promo(['value' => '10.0000', 'activated_at' => CarbonImmutable::now()->subDays(3)]);
        $this->promo(['value' => '10.0000', 'conflict_mode' => PromotionConflictMode::Cumulative]);

        $outcome = $this->price($this->variant());

        $this->assertSame('19.0000', $outcome->discountAmount); // 100 -> 90 -> 81
        $this->assertSame('81.0000', $outcome->netUnitExclTax);
    }

    public function test_scheduled_expired_paused_and_draft_campaigns_never_apply(): void
    {
        $variant = $this->variant();
        $now = CarbonImmutable::now();
        $this->promo(['starts_at' => $now->addDay()]);
        $this->promo(['ends_at' => $now->subMinute()]);
        $this->promo(['status' => PromotionStatus::Paused]);
        $this->promo(['status' => PromotionStatus::Draft]);
        $this->promo(['status' => PromotionStatus::Archived]);

        $this->assertFalse($this->price($variant)->hasDiscount());
    }

    public function test_a_campaign_stops_applying_the_moment_it_expires_without_any_scheduler(): void
    {
        $promotion = $this->promo(['ends_at' => CarbonImmutable::now()->addMinute()]);
        $variant = $this->variant();
        $this->assertTrue($this->price($variant)->hasDiscount());
        $this->assertSame('active', $promotion->fresh()->lifecycle(CarbonImmutable::now()));

        $this->travelTo(CarbonImmutable::now()->addMinutes(2));

        $this->assertFalse($this->price($variant)->hasDiscount());
        $this->assertSame('expired', $promotion->fresh()->lifecycle(CarbonImmutable::now()));
    }

    public function test_another_organizations_campaign_never_applies(): void
    {
        $other = $this->createOrganization(User::factory()->create(), 'Autre');
        $this->promo(['value' => '90.0000'], [], $other);

        $this->assertFalse($this->price($this->variant())->hasDiscount());

        // Even handed directly to the engine (a caller bug), the tenant guard holds.
        $foreign = $this->promo(['value' => '90.0000'], [], $other)->load('targets');
        $outcome = app(PromotionPricingEngine::class)->price(
            $variant = $this->variant(), $this->store->getKey(), 'pos', '1', '100.0000', '20.0000',
            app(ProductPriceResolver::class)->resolve($variant, $this->store), null, collect([$foreign]),
        );
        $this->assertFalse($outcome->hasDiscount());
    }

    public function test_targeting_by_product_variant_brand_and_category_hierarchy(): void
    {
        $brand = $this->createBrand($this->org, 'Marque');
        $parent = $this->createCategory($this->org, 'Parent');
        $child = $this->createCategory($this->org, 'Enfant', $parent);
        $inChild = $this->variant(['category_id' => $child->id]);
        $withBrand = $this->variant(['brand_id' => $brand->id]);
        $plain = $this->variant();

        $this->promo(['applies_to_all' => false, 'name' => 'Cat'], [[PromotionTargetType::Category, $parent->id]]);
        $this->assertTrue($this->price($inChild)->hasDiscount(), 'a parent category covers its sub-categories');
        $this->assertFalse($this->price($plain)->hasDiscount());
        $this->assertFalse($this->price($withBrand)->hasDiscount());

        Promotion::query()->delete();
        $this->promo(['applies_to_all' => false], [[PromotionTargetType::Brand, $brand->id]]);
        $this->assertTrue($this->price($withBrand)->hasDiscount());
        $this->assertFalse($this->price($plain)->hasDiscount());

        Promotion::query()->delete();
        $this->promo(['applies_to_all' => false], [[PromotionTargetType::Variant, $plain->getKey()]]);
        $this->assertTrue($this->price($plain)->hasDiscount());
        $this->assertFalse($this->price($withBrand)->hasDiscount());

        Promotion::query()->delete();
        $this->promo(['applies_to_all' => false], [[PromotionTargetType::Product, $plain->product_id]]);
        $this->assertTrue($this->price($plain)->hasDiscount());
    }

    public function test_exclusions_win_over_inclusions_and_over_all_products(): void
    {
        $excluded = $this->variant();
        $other = $this->variant();
        $this->promo(['applies_to_all' => true], [[PromotionTargetType::Variant, $excluded->getKey(), true]]);

        $this->assertFalse($this->price($excluded)->hasDiscount());
        $this->assertTrue($this->price($other)->hasDiscount());
    }

    public function test_store_and_channel_restrictions(): void
    {
        $otherStore = $this->createStore($this->org, $this->owner, 'Autre magasin');
        $variant = $this->variant();

        $this->promo(['channels' => ['pos']], [[PromotionTargetType::Store, $this->store->getKey()]]);

        $this->assertTrue($this->price($variant, '1', 'pos', $this->store)->hasDiscount());
        $this->assertFalse($this->price($variant, '1', 'manual', $this->store)->hasDiscount(), 'wrong channel');
        $this->assertFalse($this->price($variant, '1', 'pos', $otherStore)->hasDiscount(), 'wrong store');
    }

    public function test_an_unpriced_or_zero_price_line_is_left_alone(): void
    {
        $this->promo();
        $variant = $this->variant();
        $outcome = app(PromotionPricingEngine::class)->price($variant, $this->store->getKey(), 'pos', '1', '0.0000', '20.0000', app(ProductPriceResolver::class)->resolve($variant, $this->store));

        $this->assertFalse($outcome->hasDiscount());
    }

    public function test_the_calculator_composes_promotion_and_manual_discounts_without_changing_tax_rules(): void
    {
        $calc = app(SalesLineCalculator::class);

        // Backward compatible: no promotion argument behaves exactly as before.
        $plain = $calc->calculate('1', '100.0000', '20.0000', SalesOrderDiscountType::Fixed, '10.0000');
        $this->assertSame('10.0000', $plain['discount_amount']);
        $this->assertSame('108.0000', $plain['total_incl_tax']);

        // Promotion 20 + manual fixed 5: tax on the remaining 75.
        $both = $calc->calculate('1', '100.0000', '20.0000', SalesOrderDiscountType::Fixed, '5.0000', true, '20.0000');
        $this->assertSame('25.0000', $both['discount_amount']);
        $this->assertSame('75.0000', $both['taxable_amount']);
        $this->assertSame('15.0000', $both['tax_amount']);
        $this->assertSame('90.0000', $both['total_incl_tax']);

        // A manual percentage applies to what the promotion left: 10% of 80 = 8.
        $pct = $calc->calculate('1', '100.0000', '20.0000', SalesOrderDiscountType::Percentage, '10.0000', true, '20.0000');
        $this->assertSame('28.0000', $pct['discount_amount']);
    }

    public function test_the_calculator_rejects_a_combined_discount_above_the_subtotal(): void
    {
        $this->expectException(ValidationException::class);
        app(SalesLineCalculator::class)->calculate('1', '100.0000', '20.0000', SalesOrderDiscountType::Fixed, '90.0000', true, '20.0000');
    }
}
