<?php

namespace Tests\Feature\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductPriceResolver;
use App\Services\Promotions\PosPromotionPresenter;
use App\Services\Promotions\PromotionPricingEngine;
use Carbon\CarbonImmutable;
use Tests\Support\PosTestCase;

/** /pos/promotions, the `promotion` catalogue filter and the per-product payload. */
class PosPromotionCatalogueTest extends PosTestCase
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
        $this->activate($this->owner, $this->org, $this->store);
    }

    private function variant(string $name = 'Article'): ProductVariant
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), '20.0000');
        $product = $this->createProduct($this->org, $name.' '.$this->sequence, null, ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id]);
        $variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, '10.0000');

        return $variant;
    }

    /** @param array<int, array{0: PromotionTargetType, 1: int}> $targets */
    private function promo(string $name, array $targets = [], array $attrs = [], ?Organization $org = null): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = ($org ?? $this->org)->getKey();
        $promotion->name = $name;
        $promotion->type = PromotionType::Percentage;
        $promotion->status = $attrs['status'] ?? PromotionStatus::Active;
        $promotion->value = '10.0000';
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = $attrs['conflict_mode'] ?? PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = $targets === [];
        $promotion->ends_at = $attrs['ends_at'] ?? null;
        $promotion->activated_at = $attrs['activated_at'] ?? CarbonImmutable::now()->subDay();
        $promotion->appearance = $attrs['appearance'] ?? null;
        $promotion->save();
        foreach ($targets as [$type, $id]) {
            $target = new PromotionTarget;
            $target->organization_id = $promotion->organization_id;
            $target->promotion_id = $promotion->getKey();
            $target->target_type = $type;
            $target->target_id = $id;
            $target->is_exclusion = false;
            $target->save();
        }

        return $promotion;
    }

    private function catalogue(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->getJson('/pos/products?'.http_build_query(['warehouse_id' => $this->warehouse->getKey()] + $query))
            ->assertOk()->json('data');
    }

    public function test_promotions_endpoint_lists_only_live_campaigns_of_the_active_organisation(): void
    {
        $this->variant();
        $live = $this->promo('Live', [], ['appearance' => ['badge_text' => 'SOLDES', 'background_color' => '#ff0000', 'show_filter' => true]]);
        $this->promo('Brouillon', [], ['status' => PromotionStatus::Draft]);
        $this->promo('Expirée', [], ['ends_at' => CarbonImmutable::now()->subHour()]);

        $other = User::factory()->create();
        $otherOrg = $this->createOrganization($other);
        $this->promo('Autre tenant', [], [], $otherOrg);

        $rows = $this->actingAs($this->owner)->getJson('/pos/promotions')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($live->getKey(), $rows[0]['id']);
        $this->assertSame('SOLDES', $rows[0]['badge_text']);
        $this->assertSame('#ff0000', $rows[0]['background_color']);
        $this->assertSame(1, $rows[0]['product_count']);
    }

    public function test_hostile_appearance_values_are_never_emitted(): void
    {
        $this->promo('X', [], ['appearance' => ['background_color' => 'red;background:url(//evil)', 'text_color' => '#12345', 'badge_text' => str_repeat('a', 80)]]);

        $row = $this->actingAs($this->owner)->getJson('/pos/promotions')->json('data.0');

        $this->assertNull($row['background_color']);
        $this->assertNull($row['text_color']);
        $this->assertSame(24, mb_strlen($row['badge_text']));
    }

    public function test_user_without_catalogue_permission_gets_403(): void
    {
        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->org, $viewer, ['pos.access', 'sales_orders.create'], roleName: 'POS Limited');
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->org, $this->store);
        $this->actingAs($viewer)->getJson('/pos/promotions')->assertForbidden();
    }

    public function test_promotion_filter_returns_only_that_campaigns_products_and_all_returns_the_union(): void
    {
        $a = $this->variant('Alpha');
        $b = $this->variant('Beta');
        $this->variant('Gamma');
        $one = $this->promo('Un', [[PromotionTargetType::Product, $a->product_id]]);
        $two = $this->promo('Deux', [[PromotionTargetType::Product, $b->product_id]]);

        $this->assertCount(3, $this->catalogue());
        $this->assertSame([$a->getKey()], array_column($this->catalogue(['promotion' => (string) $one->getKey()]), 'id'));
        $this->assertEqualsCanonicalizing([$a->getKey(), $b->getKey()], array_column($this->catalogue(['promotion' => 'all']), 'id'));
        $this->assertSame($two->getKey(), $this->catalogue(['promotion' => (string) $two->getKey()])[0]['promotion']['id']);
    }

    public function test_stale_foreign_or_ended_campaign_filter_selects_nothing(): void
    {
        $this->variant();
        $ended = $this->promo('Finie', [], ['ends_at' => CarbonImmutable::now()->subMinute()]);
        $otherOrg = $this->createOrganization(User::factory()->create());
        $foreign = $this->promo('Autre', [], [], $otherOrg);

        $this->assertSame([], $this->catalogue(['promotion' => (string) $ended->getKey()]));
        $this->assertSame([], $this->catalogue(['promotion' => (string) $foreign->getKey()]));
        $this->assertSame([], $this->catalogue(['promotion' => 'all']));
        $this->actingAs($this->owner)->getJson('/pos/products?warehouse_id='.$this->warehouse->getKey().'&promotion=1;drop')->assertStatus(422);
    }

    public function test_product_payload_carries_the_campaign_price_and_appearance(): void
    {
        $this->variant();
        $this->promo('Soldes', [], ['appearance' => ['badge_text' => '-10%', 'show_original_price' => false]]);

        $promotion = $this->catalogue()[0]['promotion'];

        $this->assertSame('108.0000', $promotion['price_incl_tax']);
        $this->assertSame('120.0000', $promotion['original_price_incl_tax']);
        $this->assertSame('10.0000', $promotion['discount_percent']);
        $this->assertFalse($promotion['show_original_price']);
        $this->assertSame('-10%', $promotion['badge_text']);
    }

    public function test_sql_filter_agrees_with_the_engine_for_every_variant(): void
    {
        $variants = [$this->variant('A'), $this->variant('B'), $this->variant('C')];
        $campaigns = [
            $this->promo('Produit A', [[PromotionTargetType::Product, $variants[0]->product_id]]),
            $this->promo('Variante B', [[PromotionTargetType::Variant, $variants[1]->getKey()]], ['conflict_mode' => PromotionConflictMode::Cumulative]),
            $this->promo('Autre boutique', [[PromotionTargetType::Store, $this->store->getKey() + 999]]),
            $this->promo('Tous', [], ['activated_at' => CarbonImmutable::now()->subHour()]),
        ];

        $engine = app(PromotionPricingEngine::class);
        $presenter = app(PosPromotionPresenter::class);
        $live = $presenter->liveFor($this->org->getKey(), $this->store->getKey(), 'pos');

        foreach ($campaigns as $campaign) {
            $sql = $presenter->eligibleVariants($this->org->getKey(), $campaign, $live, $this->store->getKey(), 'pos')
                ->pluck('product_variants.id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            $php = [];
            foreach ($variants as $variant) {
                $resolved = app(ProductPriceResolver::class)->resolve($variant->fresh(['taxRate', 'product']), $this->store);
                $applied = $engine->price($variant->fresh(['product']), $this->store->getKey(), 'pos', '1', (string) $resolved['unit_price_ht'], (string) $resolved['tax_rate_value'], $resolved, null, $live)->applied;
                if (in_array($campaign->getKey(), array_column($applied, 'promotion_id'), true)) {
                    $php[] = (int) $variant->getKey();
                }
            }
            sort($php);

            $this->assertSame($php, $sql, "SQL/engine disagreement for campaign '{$campaign->name}'");
        }
    }
}
