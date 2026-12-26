<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use Tests\Support\InventoryTestCase;

/** PUR-02 P-16: the legacy procurement endpoints and adjustment payload are gone. */
class LegacyEndpointsRemovedPur02Test extends InventoryTestCase
{
    public function test_legacy_procurement_endpoints_are_gone(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $this->activate($owner, $organization);

        foreach ([['post', 'order'], ['post', 'receive'], ['patch', 'availability']] as [$method, $action]) {
            $status = $this->actingAs($owner)->json($method, "/procurement/1/{$action}")->getStatusCode();
            $this->assertContains($status, [404, 405], "{$method} {$action}");
        }
    }

    public function test_legacy_type_adjustment_payload_is_refused(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization)->variants->first();
        $this->openStock($owner, $organization, $warehouse, $variant, '5.0000');
        $this->activate($owner, $organization);

        $this->actingAs($owner)->postJson(route('inventory.adjustments.store'), [
            'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
            'type' => 'adjustment_in', 'quantity' => '1.0000', 'reason' => 'Legacy payload',
        ])->assertUnprocessable()->assertJsonValidationErrors(['operation', 'expected_on_hand']);

        $this->assertSame('5.0000', $this->balance($organization, $warehouse, $variant)->on_hand);
    }
}
