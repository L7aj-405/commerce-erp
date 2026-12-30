<?php

namespace Tests\Feature\Inventory;

use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Inventory\InventoryStockQuery;
use Inertia\Testing\AssertableInertia;
use Tests\Support\InventoryTestCase;

/** PUR-02 T10 (P-14 / P-32 / P-33): availability filters work on variant totals and the organization's threshold. */
class InventoryStockQueryTest extends InventoryTestCase
{
    private User $owner;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
    }

    public function test_rt18_availability_is_judged_on_the_variant_total_across_warehouses(): void
    {
        $first = $this->createWarehouse($this->organization, 'W1');
        $second = $this->createWarehouse($this->organization, 'W2');
        $inactive = $this->createWarehouse($this->organization, 'Closed');

        $split = $this->variantNamed('SPLIT');
        $this->openStock($this->owner, $this->organization, $first, $split, '10.0000');
        $this->openStock($this->owner, $this->organization, $second, $split, '1.0000');
        $this->balance($this->organization, $second, $split)->forceFill(['on_hand' => '0.0000'])->save();

        $this->variantNamed('NO-ROW');

        $closed = $this->variantNamed('CLOSED-ONLY');
        $this->openStock($this->owner, $this->organization, $inactive, $closed, '10.0000');
        $inactive->forceFill(['status' => 'inactive'])->save();

        $this->assertSame(['SPLIT'], $this->skus('in_stock'));
        $this->assertSame(['CLOSED-ONLY', 'NO-ROW'], $this->skus('out_of_stock'));
        $this->assertSame([], $this->skus('low_stock'));

        // Per (variant, warehouse) row once a warehouse is selected; variants without a row there stay unlisted.
        $this->assertSame(['SPLIT'], $this->skus('out_of_stock', $second->id));
        $this->assertSame([], $this->skus('in_stock', $second->id));
        $this->assertSame(['SPLIT'], $this->skus('in_stock', $first->id));
    }

    public function test_rt19_low_stock_uses_variant_totals_and_the_policy_threshold(): void
    {
        $first = $this->createWarehouse($this->organization, 'W1');
        $second = $this->createWarehouse($this->organization, 'W2');
        foreach (['NINE' => ['9.0000'], 'TWENTY' => ['18.0000', '2.0000'], 'SEVEN' => ['4.0000', '3.0000'], 'FIVE' => ['2.0000', '3.0000']] as $sku => $quantities) {
            $variant = $this->variantNamed($sku);
            foreach ($quantities as $index => $quantity) {
                $this->openStock($this->owner, $this->organization, [$first, $second][$index], $variant, $quantity);
            }
        }

        $this->assertSame(['FIVE'], $this->skus('low_stock'));

        $this->organization->forceFill(['inventory_low_stock_threshold' => '12.0000'])->save();

        $this->assertSame(['FIVE', 'NINE', 'SEVEN'], $this->skus('low_stock'));
    }

    public function test_rt20_stock_page_exposes_the_threshold(): void
    {
        $this->actingAs($this->owner)->get(route('inventory.stock.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Inventory/Stock/Index')->where('lowStockThreshold', '5.0000'));
    }

    public function test_threshold_can_be_changed_with_inventory_adjust_and_is_audited(): void
    {
        $adjuster = User::factory()->create();
        $this->addOrganizationMember($this->organization, $adjuster, ['inventory.view', 'inventory.adjust']);
        $this->activate($adjuster, $this->organization);

        $this->actingAs($adjuster)->post(route('inventory.stock.low-stock-threshold'), [
            'inventory_low_stock_threshold' => '12', 'reason' => 'Seasonal demand',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(0, bccomp((string) $this->organization->fresh()->inventory_low_stock_threshold, '12', 4));
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->organization->id, 'event' => 'organization.policy_changed']);
    }

    public function test_threshold_change_is_forbidden_without_inventory_adjust(): void
    {
        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->organization, $viewer, ['inventory.view']);
        $this->activate($viewer, $this->organization);

        $this->actingAs($viewer)->postJson(route('inventory.stock.low-stock-threshold'), [
            'inventory_low_stock_threshold' => '12', 'reason' => 'Seasonal demand',
        ])->assertForbidden();

        $this->assertNull($this->organization->fresh()->inventory_low_stock_threshold);
    }

    public function test_threshold_change_requires_a_reason(): void
    {
        $this->actingAs($this->owner)->postJson(route('inventory.stock.low-stock-threshold'), [
            'inventory_low_stock_threshold' => '12',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->assertNull($this->organization->fresh()->inventory_low_stock_threshold);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'organization.policy_changed']);
    }

    private function variantNamed(string $sku): ProductVariant
    {
        return $this->createProduct($this->organization, $sku, $sku)->variants->first();
    }

    /** @return list<string> */
    private function skus(string $availability, ?int $warehouseId = null): array
    {
        return app(InventoryStockQuery::class)
            ->variants($this->organization->fresh(), ['availability' => $availability, 'warehouse' => $warehouseId])
            ->orderBy('sku')->pluck('sku')->all();
    }
}
