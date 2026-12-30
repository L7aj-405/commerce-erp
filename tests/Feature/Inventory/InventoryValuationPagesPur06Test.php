<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryOpeningValuation;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\QuotationTestCase;

/** PUR-06 T06/T07: valuation pages, permissions and the opening-valuation HTTP routes. */
class InventoryValuationPagesPur06Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $cable;

    private ProductVariant $stand;

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->stand = $this->createProduct($this->organization, 'Pied de micro', 'PDM-01')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
    }

    public function test_every_page_needs_both_valuation_view_and_cost_view(): void
    {
        $valuation = $this->draft($this->unvaluedStock($this->cable, '3'), '10');
        $routes = [
            route('inventory.valuation.index'), route('inventory.valuation.unvalued'), route('inventory.valuation.entries'),
            route('inventory.valuation.openings.index'), route('inventory.valuation.openings.show', $valuation),
        ];

        foreach ([['inventory.valuation.view'], ['product_cost.view']] as $permissions) {
            $user = $this->member($permissions);
            foreach ($routes as $url) {
                $this->actingAs($user)->get($url)->assertForbidden();
            }
        }
        $reader = $this->member(['inventory.valuation.view', 'product_cost.view']);
        foreach ($routes as $url) {
            $this->actingAs($reader)->get($url)->assertOk();
        }
        $this->actingAs($reader)->get(route('inventory.valuation.openings.create'))->assertForbidden();
    }

    public function test_pages_do_not_exist_in_test_mode(): void
    {
        $this->actingAs($this->owner);
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();

        foreach (['index', 'unvalued', 'entries', 'openings.index', 'openings.create'] as $name) {
            $this->get(route('inventory.valuation.'.$name))->assertRedirect('/test-mode');
        }
    }

    public function test_the_totals_exclude_unvalued_quantities(): void
    {
        $this->unvaluedStock($this->cable, '10');
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->stand, '5', 'Ouverture', null, '20');

        $this->actingAs($this->owner)->get(route('inventory.valuation.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Inventory/Valuation/Index', false)
                ->where('totals.value', '100.0000')
                ->where('totals.valued_quantity', '5.0000')
                ->where('totals.unvalued_quantity', '10.0000')
                ->where('totals.unvalued_articles', 1)
                ->where('totals.articles', 2)
                ->has('rows.data', 2)
                ->where('rows.data.0.value', '0.0000')
                ->where('rows.data.0.average_cost', null));

        $this->actingAs($this->owner)->get(route('inventory.valuation.unvalued'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 1)
                ->where('rows.data.0.sku', 'CAB-HP')
                ->where('rows.data.0.unvalued_quantity', '10.0000')
                ->where('rows.data.0.unvalued_reason', 'legacy'));
    }

    public function test_the_as_of_date_filters_the_ledger(): void
    {
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->stand, '5', 'Ouverture', null, '20');
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        app(AdjustInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->stand, InventoryMovementType::AdjustmentIn, '5', 'Comptage');

        $this->actingAs($this->owner)->get(route('inventory.valuation.index', ['as_of' => '2026-12-22']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('totals.value', '100.0000')->where('totals.valued_quantity', '5.0000'));
        $this->actingAs($this->owner)->get(route('inventory.valuation.index'))
            ->assertInertia(fn (Assert $page) => $page->where('totals.value', '200.0000'));
        $this->actingAs($this->owner)->get(route('inventory.valuation.index', ['as_of' => '2026-12-31']))->assertSessionHasErrors('as_of');
    }

    public function test_an_opening_is_stored_approved_by_another_user_and_reversed(): void
    {
        $this->unvaluedStock($this->cable, '10');
        $this->actingAs($this->owner)->get(route('inventory.valuation.openings.create', ['variants' => [$this->cable->id]]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Inventory/Valuation/Openings/Form', false)
                ->has('lines', 1)->where('lines.0.unvalued_quantity', '10.0000'));

        $valuation = $this->draft($this->cable, '80');
        $this->assertSame('draft', $valuation->status->value);

        $this->decide($this->owner, 'approve', $valuation)->assertSessionHasErrors('valuation');
        $this->decide($this->member(['inventory.valuation.view', 'product_cost.view']), 'approve', $valuation)->assertForbidden();
        $approver = $this->member(['inventory.valuation.view', 'inventory.valuation.approve', 'product_cost.view']);
        $this->decide($approver, 'approve', $valuation)->assertSessionHasNoErrors();
        $this->assertSame('approved', $valuation->fresh()->status->value);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'inventory_cost.opening_approved')->count());

        $this->decide($this->owner, 'reverse', $valuation, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->decide($this->owner, 'reverse', $valuation, ['reason' => 'Coût erroné'])->assertSessionHasNoErrors();
        $this->assertSame('reversed', $valuation->fresh()->status->value);
    }

    public function test_a_draft_can_be_cancelled_and_then_no_longer_approved(): void
    {
        $valuation = $this->draft($this->unvaluedStock($this->cable, '2'), '5');

        $this->decide($this->owner, 'cancel', $valuation)->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $valuation->fresh()->status->value);

        $approver = $this->member(['inventory.valuation.view', 'inventory.valuation.approve', 'product_cost.view']);
        $this->decide($approver, 'approve', $valuation)->assertSessionHasErrors('valuation');
        $this->assertDatabaseMissing('inventory_valuation_entries', ['entry_type' => 'opening_declaration']);
    }

    public function test_an_opening_of_another_organization_is_invisible(): void
    {
        $valuation = $this->draft($this->unvaluedStock($this->cable, '2'), '5');
        $stranger = User::factory()->create();
        $other = $this->createOrganization($stranger, 'Autre');
        $this->activate($stranger, $other, $this->createStore($other, $stranger));

        $this->actingAs($stranger)->get(route('inventory.valuation.openings.show', $valuation->id))->assertNotFound();
        $this->decide($stranger, 'approve', $valuation)->assertNotFound();
    }

    /** Opening stock without a cost: unvalued. */
    private function unvaluedStock(ProductVariant $variant, string $quantity): ProductVariant
    {
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->warehouse, $variant, $quantity, 'Ouverture');

        return $variant;
    }

    private function draft(ProductVariant $variant, string $unitCost): InventoryOpeningValuation
    {
        $quantity = (string) DB::table('inventory_balances')->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id)->value('on_hand');
        $this->flushSession();
        $this->actingAs($this->owner)->post(route('inventory.valuation.openings.store'), [
            'cut_off_date' => '2026-12-19', 'reason' => 'Inventaire physique',
            'lines' => [['product_variant_id' => $variant->id, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return InventoryOpeningValuation::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
    }

    /** @param array<string, string> $data */
    private function decide(User $actor, string $decision, InventoryOpeningValuation $valuation, array $data = []): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($actor)->post(route('inventory.valuation.openings.'.$decision, $valuation->id), $data);
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Rôle '.Str::random(6));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }
}
