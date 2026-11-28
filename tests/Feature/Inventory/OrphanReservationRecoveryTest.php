<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ReleaseOrphanReservationAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\InventoryReservationStatus;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryReservationManager;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\PosTestCase;

class OrphanReservationRecoveryTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $showroom;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->showroom = $this->createWarehouse($this->org, 'Showroom');
        $this->variant = $this->createProduct($this->org, 'USB Microphone', 'AG-TEST', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($this->owner, $this->org, $this->store);
        $this->openStock($this->owner, $this->org, $this->showroom, $this->variant, '1.0000');
    }

    private function hold(?string $type = null, ?int $id = null): InventoryReservation
    {
        return app(InventoryReservationManager::class)->reserve($this->owner, $this->org, $this->showroom, $this->variant, '1.0000', $type, $id);
    }

    private function release(InventoryReservation $reservation, string $reason = 'Counted 1 unit, owner deleted'): InventoryReservation
    {
        return app(ReleaseOrphanReservationAction::class)->execute($this->owner, $this->org, $reservation, $reason);
    }

    private function assertStock(string $onHand, string $reserved): void
    {
        $balance = $this->balance($this->org, $this->showroom, $this->variant);
        $this->assertSame([$onHand, $reserved], [$balance->on_hand, $balance->reserved]);
    }

    private function assertRefused(InventoryReservation $reservation, string $because): void
    {
        $before = [$this->balance($this->org, $this->showroom, $this->variant)->reserved, $reservation->fresh()->status];
        try {
            $this->release($reservation);
            $this->fail('Must be refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($because, collect($exception->errors())->flatten()->implode(' '));
        }
        $this->assertSame($before, [$this->balance($this->org, $this->showroom, $this->variant)->reserved, $reservation->fresh()->status]);
    }

    public function test_orphans_of_a_missing_requirement_or_allocation_free_the_stock_and_keep_history(): void
    {
        foreach ([SalesOrderProcurement::class, SalesOrderInventoryAllocation::class] as $type) {
            $orphan = $this->hold($type, 999999);
            $this->assertStock('1.0000', '1.0000');

            $this->release($orphan);

            $this->assertStock('1.0000', '0.0000');
            $this->assertSame(InventoryReservationStatus::Released, $orphan->fresh()->status);
            $this->assertSame('1.0000', $orphan->fresh()->quantity);
            $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.reservation.orphan_released', 'auditable_id' => $orphan->id]);
        }
        $this->assertDatabaseMissing('inventory_movements', ['movement_type' => 'reservation_consumed']);
    }

    public function test_a_second_release_is_refused(): void
    {
        $orphan = $this->hold(SalesOrderProcurement::class, 999999);
        $this->release($orphan);

        $this->assertRefused($orphan, 'not active');
        $this->assertStock('1.0000', '0.0000');
    }

    public function test_a_reservation_owned_by_a_confirmed_order_is_refused(): void
    {
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->showroom);
        $this->addCatalogLine($this->owner, $draft, $this->variant, $this->showroom, ['quantity' => '1.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh());

        $this->assertRefused(InventoryReservation::query()->sole(), 'allocation is linked');
    }

    public function test_a_manual_hold_is_refused(): void
    {
        $this->assertRefused($this->hold(), 'manual hold');
    }

    public function test_a_blank_reason_and_another_organization_are_refused(): void
    {
        $orphan = $this->hold(SalesOrderProcurement::class, 999999);
        try {
            $this->release($orphan, '  ');
            $this->fail('A reason is required.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        $outsider = User::factory()->create();
        $this->createOrganization($outsider);
        try {
            app(ReleaseOrphanReservationAction::class)->execute($outsider, $this->org, $orphan, 'x');
            $this->fail('Tenant isolation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertStock('1.0000', '1.0000');
    }

    public function test_command_previews_by_default_and_applies_only_on_request(): void
    {
        $orphan = $this->hold(SalesOrderProcurement::class, 999999);
        $arguments = ['reservation' => $orphan->id, '--organization' => $this->org->id, '--actor' => $this->owner->email];

        $this->artisan('inventory:release-orphan-reservation', $arguments)->expectsOutputToContain('PREVIEW')->assertSuccessful();
        $this->assertStock('1.0000', '1.0000');

        $this->artisan('inventory:release-orphan-reservation', [...$arguments, '--apply' => true])->assertFailed();
        $this->assertStock('1.0000', '1.0000');

        $this->artisan('inventory:release-orphan-reservation', [...$arguments, '--apply' => true, '--reason' => 'Count #1'])
            ->expectsOutputToContain('APPLIED')->assertSuccessful();
        $this->assertStock('1.0000', '0.0000');
    }
}
