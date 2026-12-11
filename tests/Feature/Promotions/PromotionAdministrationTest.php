<?php

namespace Tests\Feature\Promotions;

use App\Enums\PromotionStatus;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Tests\Support\PosTestCase;

class PromotionAdministrationTest extends PosTestCase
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

    private function product(string $name = 'Lampe', array $extra = []): Product
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), '20.0000');
        $product = $this->createProduct($this->org, $name.$this->sequence, null, $extra + ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id]);
        $this->openStock($this->owner, $this->org, $this->warehouse, $product->variants->first(), '10.0000');

        return $product;
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'Soldes',
            'type' => 'percentage',
            'value' => '10',
            'amount_basis' => 'ttc',
            'conflict_mode' => 'exclude_existing',
            'applies_to_all' => true,
            'appearance' => ['badge_text' => 'SOLDES', 'background_color' => '#7c3aed', 'show_filter' => true],
        ], $overrides);
    }

    private function create(array $overrides = []): Promotion
    {
        $this->actingAs($this->owner)->post('/promotions', $this->payload($overrides))->assertRedirect();

        return Promotion::query()->latest('id')->firstOrFail();
    }

    private function limitedUser(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions, roleName: 'Limited '.implode(',', $permissions));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->org, $this->store);

        return $user;
    }

    public function test_creating_a_campaign_stores_a_draft_never_synced_to_woocommerce_and_audits_it(): void
    {
        $promotion = $this->create();

        $this->assertSame(PromotionStatus::Draft, $promotion->status);
        $this->assertFalse($promotion->sync_to_woocommerce);
        $this->assertSame($this->org->getKey(), $promotion->organization_id);
        $this->assertSame('#7c3aed', $promotion->appearance['background_color']);
        $this->assertNotNull(AuditLog::query()->where('event', 'promotion.created')->first());
    }

    public function test_validation_rejects_bad_values_dates_and_colours(): void
    {
        $this->actingAs($this->owner);
        $this->post('/promotions', $this->payload(['value' => '150']))->assertSessionHasErrors('value');
        $this->post('/promotions', $this->payload(['value' => '-5']))->assertSessionHasErrors('value');
        $this->post('/promotions', $this->payload(['starts_at' => '2030-02-01', 'ends_at' => '2030-01-01']))->assertSessionHasErrors('ends_at');
        $this->post('/promotions', $this->payload(['appearance' => ['background_color' => 'red;x:url(1)']]))->assertSessionHasErrors('appearance.background_color');
        $this->post('/promotions', $this->payload(['type' => 'quantity_tier', 'value' => null]))->assertSessionHasErrors('tiers');
        $this->assertDatabaseCount('promotions', 0);
    }

    public function test_the_form_payload_with_an_empty_tier_list_is_accepted_for_non_tier_types(): void
    {
        $this->actingAs($this->owner)->post('/promotions', $this->payload(['tiers' => []]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull(Promotion::query()->latest('id')->firstOrFail()->conditions);
    }

    public function test_a_quantity_tier_campaign_stores_its_tiers(): void
    {
        $this->actingAs($this->owner)->post('/promotions', $this->payload([
            'type' => 'quantity_tier', 'value' => null,
            'tiers' => [['min_quantity' => 3, 'type' => 'percentage', 'value' => '5'], ['min_quantity' => 10, 'type' => 'percentage', 'value' => '12']],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertCount(2, Promotion::query()->latest('id')->firstOrFail()->conditions['tiers']);
    }

    public function test_every_action_is_forbidden_without_the_matching_permission(): void
    {
        $promotion = $this->create();
        $viewer = $this->limitedUser(['promotions.view']);
        $manager = $this->limitedUser(['promotions.view', 'promotions.manage']);

        $this->actingAs($viewer)->get('/promotions')->assertOk();
        $this->actingAs($viewer)->post('/promotions', $this->payload())->assertForbidden();
        $this->actingAs($viewer)->patch("/promotions/{$promotion->id}", $this->payload())->assertForbidden();
        $this->actingAs($viewer)->post("/promotions/{$promotion->id}/activate")->assertForbidden();
        $this->actingAs($manager)->post("/promotions/{$promotion->id}/activate")->assertForbidden();
        $this->actingAs($manager)->patch("/promotions/{$promotion->id}", $this->payload(['name' => 'Renommée']))->assertRedirect();

        $nobody = $this->limitedUser(['pos.access']);
        $this->actingAs($nobody)->get('/promotions')->assertForbidden();
        $this->assertSame('draft', $promotion->fresh()->status->value);
    }

    public function test_another_organisations_campaigns_are_invisible_and_untouchable(): void
    {
        $promotion = $this->create();
        $stranger = User::factory()->create();
        $otherOrg = $this->createOrganization($stranger);
        $otherStore = $this->createStore($otherOrg, $stranger);
        $this->activate($stranger, $otherOrg, $otherStore);

        $this->actingAs($stranger)->get('/promotions')->assertOk()->assertInertia(fn ($page) => $page->has('promotions', 0));
        foreach (['get' => ["/promotions/{$promotion->id}/edit", "/promotions/{$promotion->id}/preview"], 'post' => ["/promotions/{$promotion->id}/activate", "/promotions/{$promotion->id}/duplicate", "/promotions/{$promotion->id}/archive"]] as $verb => $urls) {
            foreach ($urls as $url) {
                $this->actingAs($stranger)->{$verb}($url)->assertNotFound();
            }
        }
        $this->actingAs($stranger)->patch("/promotions/{$promotion->id}", $this->payload())->assertNotFound();
    }

    public function test_targets_must_belong_to_the_organisation(): void
    {
        $foreign = User::factory()->create();
        $otherOrg = $this->createOrganization($foreign);
        $this->activate($foreign, $otherOrg, $this->createStore($otherOrg, $foreign));
        $foreignProduct = $this->createProduct($otherOrg, 'Autre', null, ['public_price_ttc' => '50.0000']);
        $this->activate($this->owner, $this->org, $this->store);

        $this->actingAs($this->owner)->post('/promotions', $this->payload(['applies_to_all' => false, 'include' => ['product' => [$foreignProduct->id]]]))
            ->assertSessionHasErrors('targets');
        $this->assertDatabaseCount('promotion_targets', 0);
    }

    public function test_activation_needs_a_subject_and_a_future_end_and_stamps_seniority(): void
    {
        $empty = $this->create(['applies_to_all' => false]);
        $this->actingAs($this->owner)->post("/promotions/{$empty->id}/activate")->assertSessionHasErrors('targets');

        $expired = $this->create(['ends_at' => CarbonImmutable::now()->subDay()->toDateTimeString(), 'starts_at' => CarbonImmutable::now()->subDays(3)->toDateTimeString()]);
        $this->actingAs($this->owner)->post("/promotions/{$expired->id}/activate")->assertSessionHasErrors('ends_at');

        $ok = $this->create();
        $this->actingAs($this->owner)->post("/promotions/{$ok->id}/activate")->assertRedirect();
        $ok->refresh();
        $this->assertSame(PromotionStatus::Active, $ok->status);
        $this->assertNotNull($ok->activated_at);
        $this->assertNotNull(AuditLog::query()->where('event', 'promotion.activated')->first());
    }

    public function test_lifecycle_pause_archive_duplicate(): void
    {
        $promotion = $this->create();
        $this->actingAs($this->owner)->post("/promotions/{$promotion->id}/activate");
        $this->actingAs($this->owner)->post("/promotions/{$promotion->id}/pause")->assertRedirect();
        $this->assertSame(PromotionStatus::Paused, $promotion->fresh()->status);

        $this->actingAs($this->owner)->post("/promotions/{$promotion->id}/duplicate")->assertRedirect();
        $copy = Promotion::query()->where('duplicated_from_id', $promotion->id)->firstOrFail();
        $this->assertSame(PromotionStatus::Draft, $copy->status);
        $this->assertNull($copy->activated_at);
        $this->assertStringEndsWith('(copie)', $copy->name);

        $this->actingAs($this->owner)->post("/promotions/{$promotion->id}/archive")->assertRedirect();
        $this->actingAs($this->owner)->patch("/promotions/{$promotion->id}", $this->payload())->assertSessionHasErrors('status');
        $this->actingAs($this->owner)->post("/promotions/{$promotion->id}/activate")->assertSessionHasErrors('status');
        $this->actingAs($this->owner)->post("/promotions/{$copy->id}/pause")->assertSessionHasErrors('status');
    }

    public function test_preview_reports_targeted_eligible_excluded_and_the_three_prices(): void
    {
        $plain = $this->product('Plain');
        $imported = $this->product('Importé', ['regular_sale_price' => '150.0000', 'promotional_sale_price' => '120.0000']);
        $this->product('Hors cible');
        $promotion = $this->create(['applies_to_all' => false, 'include' => ['product' => [$plain->id, $imported->id]]]);

        $summary = $this->actingAs($this->owner)->getJson("/promotions/{$promotion->id}/preview")->assertOk()->json('data');

        $this->assertSame(2, $summary['targeted']);
        $this->assertSame(1, $summary['eligible']);
        $this->assertSame(1, $summary['excluded']);
        $this->assertSame(1, $summary['imported_conflicts']);

        $rows = collect($this->actingAs($this->owner)->getJson("/promotions/{$promotion->id}/preview/rows")->assertOk()->json('data'))->keyBy('name');
        $eligible = $rows->first(fn ($r) => $r['status'] === 'eligible');
        $this->assertSame('120.0000', $eligible['original_price']);
        $this->assertSame('120.0000', $eligible['current_price']);
        $this->assertSame('108.0000', $eligible['resulting_price']);
        $this->assertSame('10.0000', $eligible['discount_percent']);
        $excluded = $rows->first(fn ($r) => $r['status'] === 'excluded');
        $this->assertSame('imported_promotion', $excluded['reason']);
        $this->assertSame('150.0000', $excluded['original_price']);
        $this->assertSame($excluded['current_price'], $excluded['resulting_price'], 'a protected product keeps its price');

        $only = $this->actingAs($this->owner)->getJson("/promotions/{$promotion->id}/preview/rows?scope=excluded")->json('data');
        $this->assertCount(1, $only);
        $this->assertCount(1, $this->actingAs($this->owner)->getJson("/promotions/{$promotion->id}/preview/rows?q=Plain")->json('data'));
    }

    public function test_preview_shows_overlap_with_a_live_campaign_and_protects_it(): void
    {
        $product = $this->product('Chaise');
        $live = $this->create(['name' => 'Déjà live', 'applies_to_all' => false, 'include' => ['product' => [$product->id]]]);
        $this->actingAs($this->owner)->post("/promotions/{$live->id}/activate");
        $second = $this->create(['name' => 'Seconde', 'value' => '20', 'applies_to_all' => false, 'include' => ['product' => [$product->id]]]);

        $summary = $this->actingAs($this->owner)->getJson("/promotions/{$second->id}/preview")->json('data');

        $this->assertSame(1, $summary['targeted']);
        $this->assertSame(0, $summary['eligible']);
        $this->assertSame('Déjà live', $summary['campaign_conflicts'][0]['name']);
        $row = $this->actingAs($this->owner)->getJson("/promotions/{$second->id}/preview/rows")->json('data.0');
        $this->assertSame('existing_campaign', $row['reason']);
        $this->assertSame('108.0000', $row['current_price']);
    }

    public function test_a_live_basket_campaign_does_not_exclude_products_from_a_price_campaign_preview(): void
    {
        $product = $this->product('Chaise');
        $basket = $this->create(['name' => 'Panier', 'type' => 'cart_percentage', 'applies_to_all' => true, 'conditions' => ['min_purchase' => '0']]);
        $this->actingAs($this->owner)->post("/promotions/{$basket->id}/activate")->assertRedirect();
        $price = $this->create(['name' => 'Prix', 'value' => '20', 'applies_to_all' => false, 'include' => ['product' => [$product->id]]]);

        $summary = $this->actingAs($this->owner)->getJson("/promotions/{$price->id}/preview")->json('data');
        $this->assertSame(1, $summary['eligible'], 'a basket discount leaves the line price alone');
        $this->assertSame(0, $summary['excluded']);
    }

    public function test_search_endpoint_is_tenant_scoped_and_permissioned(): void
    {
        $this->product('Cherchable');
        $other = User::factory()->create();
        $otherOrg = $this->createOrganization($other);
        $this->activate($other, $otherOrg, $this->createStore($otherOrg, $other));
        $this->createProduct($otherOrg, 'Cherchable étranger', null, ['public_price_ttc' => '10.0000']);

        $mine = $this->actingAs($other)->getJson('/promotions/search?type=product&q=Cherch')->json('data');
        $this->assertCount(1, $mine);
        $this->assertStringContainsString('étranger', $mine[0]['label']);

        $this->activate($this->owner, $this->org, $this->store);
        $this->assertCount(1, $this->actingAs($this->owner)->getJson('/promotions/search?type=product&q=Cherch')->json('data'));
        $this->actingAs($this->limitedUser(['promotions.view']))->getJson('/promotions/search?type=product&q=Cherch')->assertForbidden();
    }
}
