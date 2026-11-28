<?php

namespace Tests\Support;

use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryReservationManager;
use Illuminate\Support\Facades\DB;

abstract class InventoryIntegrityTestCase extends PosTestCase
{
    protected User $owner;

    protected Organization $org;

    protected Store $store;

    protected Warehouse $showroom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->showroom = $this->createWarehouse($this->org, 'Showroom');
        $this->activate($this->owner, $this->org, $this->store);
    }

    protected function stocked(string $sku, string $onHand, ?Warehouse $warehouse = null): ProductVariant
    {
        $variant = $this->createProduct($this->org, "Product {$sku}", $sku, ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($this->owner, $this->org, $warehouse ?? $this->showroom, $variant, $onHand);

        return $variant;
    }

    protected function hold(ProductVariant $variant, string $quantity = '1.0000', ?string $type = null, ?int $id = null): InventoryReservation
    {
        return app(InventoryReservationManager::class)->reserve($this->owner, $this->org, $this->showroom, $variant, $quantity, $type, $id);
    }

    /** What the 2026-10-22 data reset did: the reservation row disappears, `reserved` stays. */
    protected function strand(ProductVariant $variant, string $quantity = '1.0000'): int
    {
        $reservation = $this->hold($variant, $quantity);
        DB::table('inventory_reservations')->where('id', $reservation->id)->delete();

        return (int) $this->balance($this->org, $this->showroom, $variant)->id;
    }

    protected function assertStock(ProductVariant $variant, string $onHand, string $reserved, ?Warehouse $warehouse = null): void
    {
        $balance = $this->balance($this->org, $warehouse ?? $this->showroom, $variant);
        $this->assertSame([$onHand, $reserved], [$balance->on_hand, $balance->reserved]);
    }

    /** A member holding exactly these permissions, active in this organization. */
    protected function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions);
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->org, $this->store);

        return $user;
    }
}
