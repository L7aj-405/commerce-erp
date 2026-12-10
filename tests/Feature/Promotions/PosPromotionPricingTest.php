<?php

namespace Tests\Feature\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosDraftCheckoutCalculator;
use Carbon\CarbonImmutable;
use Tests\Support\PosTestCase;

/**
 * The engine wired into the real POS draft endpoints: the promotion is applied server-side,
 * snapshotted on the line, composed with the existing totals, and re-evaluated on draft edits.
 */
class PosPromotionPricingTest extends PosTestCase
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

    private function variant(array $attributes = []): ProductVariant
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), '20.0000');
        $product = $this->createProduct($this->org, 'Article '.$this->sequence, null, $attributes + ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id]);
        $variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, '50.0000');

        return $variant;
    }

    private function promo(array $attrs = []): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = $attrs['name'] ?? 'Soldes';
        $promotion->type = $attrs['type'] ?? PromotionType::Percentage;
        $promotion->status = $attrs['status'] ?? PromotionStatus::Active;
        $promotion->value = $attrs['value'] ?? '10.0000';
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = $attrs['conflict_mode'] ?? PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->ends_at = $attrs['ends_at'] ?? null;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->save();

        return $promotion;
    }

    private function addLine(ProductVariant $variant, string $qty = '2', array $extra = []): SalesOrderLine
    {
        $this->actingAs($this->owner)->postJson(
            "/pos/drafts/{$this->draft->id}/lines",
            $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => $qty] + $extra),
        )->assertOk();

        return SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->where('product_variant_id', $variant->getKey())->firstOrFail();
    }

    public function test_a_pos_line_gets_the_promotion_and_an_immutable_snapshot(): void
    {
        $promotion = $this->promo(['value' => '10.0000']);

        $line = $this->addLine($this->variant(), '2');

        $this->assertSame('100.0000', $line->unit_price_excl_tax, 'the original catalogue price stays on the line');
        $this->assertSame('20.0000', $line->discount_amount);
        $this->assertSame('20.0000', $line->promotion_discount_amount);
        $this->assertSame('180.0000', $line->taxable_amount);
        $this->assertSame('36.0000', $line->tax_amount);
        $this->assertSame('216.0000', $line->total_incl_tax);
        $this->assertSame($promotion->getKey(), $line->promotion_id);
        $this->assertSame('Soldes', $line->promotion_name);
        $this->assertSame('percentage', $line->promotion_snapshot['applied'][0]['type']);
        $this->assertSame('10.0000', $line->promotion_snapshot['applied'][0]['value']);
        $this->assertSame('none', $line->discount_type->value, 'the manual discount stays separate');

        $audit = AuditLog::query()->where('event', 'sales_order.promotion_applied')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->org->getKey(), $audit->organization_id);
    }

    public function test_a_product_without_any_campaign_is_priced_exactly_as_before(): void
    {
        $line = $this->addLine($this->variant(), '2');

        $this->assertSame('0.0000', $line->discount_amount);
        $this->assertSame('0.0000', $line->promotion_discount_amount);
        $this->assertNull($line->promotion_id);
        $this->assertNull($line->promotion_snapshot);
        $this->assertSame('240.0000', $line->total_incl_tax);
    }

    public function test_a_manual_discount_stacks_on_top_of_the_promotion_and_stays_separate(): void
    {
        $this->promo(['value' => '20.0000']); // 200 -> 40 off
        $variant = $this->variant();
        // A manual discount on an article that already has a promotion is an explicit, confirmed extra.
        $this->actingAs($this->owner)->postJson("/pos/drafts/{$this->draft->id}/lines", $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '2', 'discount_type' => 'fixed', 'discount_value' => '10.0000']))
            ->assertStatus(409)->assertJsonPath('code', 'additional_discount_confirmation_required');
        $line = $this->addLine($variant, '2', ['discount_type' => 'fixed', 'discount_value' => '10.0000', 'confirm_additional_discount' => true]);

        $this->assertSame('50.0000', $line->discount_amount);
        $this->assertSame('40.0000', $line->promotion_discount_amount);
        $this->assertSame('10.0000', $line->discount_value, 'the manual part');
        $this->assertSame('150.0000', $line->taxable_amount);
        $this->assertSame('180.0000', $line->total_incl_tax);
    }

    public function test_the_pos_total_keeps_the_promotion_and_adds_the_global_discount_on_top(): void
    {
        $this->promo(['value' => '10.0000']);
        $this->addLine($this->variant(), '2'); // 200 HT - 20 promo = 180 HT -> 216 TTC

        $breakdown = app(PosDraftCheckoutCalculator::class)->breakdown($this->draft->fresh());
        $this->assertSame('180.0000', $breakdown['net_excl_tax'], 'without a global discount the promotion must survive the POS recompute');
        $this->assertSame('216.0000', $breakdown['total_incl_tax']);

        $this->draft->forceFill(['pos_global_discount_type' => 'fixed', 'pos_global_discount_value' => '30.0000'])->save();
        $withGlobal = app(PosDraftCheckoutCalculator::class)->breakdown($this->draft->fresh());
        $this->assertSame('150.0000', $withGlobal['net_excl_tax'], '180 after promo - 30 global');
        $this->assertSame('180.0000', $withGlobal['total_incl_tax']);
    }

    public function test_an_expired_campaign_is_dropped_when_the_draft_line_is_edited(): void
    {
        $this->promo(['value' => '10.0000', 'ends_at' => CarbonImmutable::now()->addMinutes(5)]);
        $variant = $this->variant();
        $line = $this->addLine($variant, '2');
        $this->assertSame('20.0000', $line->promotion_discount_amount);

        $this->travelTo(CarbonImmutable::now()->addMinutes(10));
        $this->actingAs($this->owner)->patchJson(
            "/pos/drafts/{$this->draft->id}/lines/{$line->id}",
            $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '3']),
        )->assertOk();

        $line->refresh();
        $this->assertSame('0.0000', $line->promotion_discount_amount);
        $this->assertNull($line->promotion_snapshot);
        $this->assertSame('360.0000', $line->total_incl_tax);
    }

    public function test_the_catalogue_price_is_never_written_by_a_promotion(): void
    {
        $this->promo(['value' => '50.0000']);
        $variant = $this->variant();

        $this->addLine($variant, '1');

        $fresh = $variant->fresh();
        $this->assertSame('120.0000', (string) $fresh->public_price_ttc);
        $this->assertNull($fresh->promotional_sale_price);
    }

    public function test_a_default_campaign_leaves_an_imported_promotion_untouched_end_to_end(): void
    {
        $this->promo(['value' => '50.0000']);
        $variant = $this->variant(['public_price_ttc' => '96.0000', 'regular_sale_price' => '120.0000', 'promotional_sale_price' => '96.0000']);

        $line = $this->addLine($variant, '1');

        $this->assertSame('80.0000', $line->unit_price_excl_tax);
        $this->assertSame('0.0000', $line->promotion_discount_amount);
        $this->assertSame('96.0000', $line->total_incl_tax);
    }

    public function test_another_organizations_campaign_never_reaches_this_pos(): void
    {
        $other = $this->createOrganization(User::factory()->create(), 'Autre');
        $foreign = new Promotion;
        $foreign->organization_id = $other->getKey();
        $foreign->name = 'Étrangère';
        $foreign->type = PromotionType::Percentage;
        $foreign->status = PromotionStatus::Active;
        $foreign->value = '90.0000';
        $foreign->amount_basis = 'ttc';
        $foreign->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $foreign->applies_to_all = true;
        $foreign->activated_at = CarbonImmutable::now()->subDay();
        $foreign->save();

        $line = $this->addLine($this->variant(), '1');

        $this->assertSame('0.0000', $line->promotion_discount_amount);
        $this->assertSame('120.0000', $line->total_incl_tax);
    }
}
