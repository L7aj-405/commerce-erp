<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Actions\Sales\CancelSalesOrderAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\FulfillmentStatus;
use App\Enums\InventoryReservationStatus;
use App\Models\Fulfillment;
use App\Models\InventoryReservation;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\Warehouse;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\Inventory\Integrity\CommitmentCoverage;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\InventoryIntegrityTestCase;

/** A reconciliation must never free stock while an order for the product is not fully covered. */
class ReconciliationCommitmentGateTest extends InventoryIntegrityTestCase
{
    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->variant = $this->stocked('GATE', '10.0000');
    }

    private function order(string $quantity = '2.0000', ?Warehouse $warehouse = null): SalesOrder
    {
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $warehouse ?? $this->showroom);
        $this->addCatalogLine($this->owner, $draft, $this->variant, $warehouse ?? $this->showroom, ['quantity' => $quantity]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh())->fresh();
    }

    private function shortfalls(): array
    {
        return app(CommitmentCoverage::class)->shortfalls($this->org->id)->map(fn (array $row) => [$row['order_number'], $row['quantity']])->all();
    }

    private function apply(int $balanceId): ?array
    {
        return app(ReconcileReservedBalanceAction::class)->execute($this->owner, $this->org, $balanceId, 'Counted');
    }

    private function assertBlockedBy(SalesOrder $order, int $balanceId, string $short): void
    {
        $this->assertSame([[$order->order_number, $short]], $this->shortfalls());
        $before = DB::table('inventory_balances')->where('id', $balanceId)->value('reserved');
        try {
            $this->apply($balanceId);
            $this->fail('Must be refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($order->order_number, collect($exception->errors())->flatten()->implode(' '));
        }
        $this->assertEquals($before, DB::table('inventory_balances')->where('id', $balanceId)->value('reserved'));
        $this->assertContains('open_order_missing_hold', app(InventoryIntegrityScanner::class)->scan($this->org->id)->pluck('type')->all());
    }

    public function test_covered_orders_do_not_block(): void
    {
        $this->order();
        $balanceId = $this->strand($this->variant);

        $this->assertSame([], $this->shortfalls());
        $this->assertSame('2.0000', $this->apply($balanceId)['after']);
    }

    public function test_a_confirmed_order_without_any_allocation_blocks(): void
    {
        $order = $this->order();
        $reservationId = (int) InventoryReservation::query()->value('id');
        DB::table('sales_order_inventory_allocations')->delete();
        DB::table('inventory_reservations')->where('id', $reservationId)->delete();

        $this->assertBlockedBy($order, (int) $this->balance($this->org, $this->showroom, $this->variant)->id, '2.0000');
        $this->assertNull(app(CommitmentCoverage::class)->shortfalls($this->org->id)->first()['warehouse_id']);
        // A shortfall of unknown warehouse stays visible under a warehouse filter.
        $this->assertContains('open_order_missing_hold', app(InventoryIntegrityScanner::class)->scan($this->org->id, $this->showroom->id)->pluck('type')->all());
    }

    public function test_an_under_covered_line_blocks(): void
    {
        $order = $this->order();
        DB::table('inventory_reservations')->update(['quantity' => '1.0000']);
        DB::table('inventory_balances')->update(['reserved' => '2.0000']);

        $this->assertBlockedBy($order, (int) $this->balance($this->org, $this->showroom, $this->variant)->id, '1.0000');
    }

    public function test_a_missing_hold_in_another_warehouse_blocks_too(): void
    {
        $depot = $this->createWarehouse($this->org, 'Depot');
        $this->openStock($this->owner, $this->org, $depot, $this->variant, '2.0000');
        $draft = $this->createDraftOrder($this->owner, $this->org, $this->store);
        $this->addCatalogLine($this->owner, $draft, $this->variant, $depot, ['quantity' => '1.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh())->fresh();
        InventoryReservation::query()->get()->each(function (InventoryReservation $reservation) {
            $reservation->status = InventoryReservationStatus::Released;
            $reservation->save();
        });
        $balanceId = $this->strand($this->variant);

        $this->assertBlockedBy($order, $balanceId, '1.0000');
    }

    public function test_a_partially_shipped_order_with_its_remainder_held_does_not_block(): void
    {
        $order = $this->order('3.0000');
        $this->ship($order, '1.0000');
        $balanceId = $this->strand($this->variant);

        $this->assertSame('partially_fulfilled', $order->fresh()->fulfillment_status->value);
        $this->assertSame([], $this->shortfalls());
        $this->assertSame('2.0000', $this->apply($balanceId)['after']);
    }

    public function test_a_partially_shipped_order_that_lost_the_remaining_hold_blocks(): void
    {
        $order = $this->order('3.0000');
        $this->ship($order, '1.0000');
        $allocation = SalesOrderInventoryAllocation::query()->sole();
        $allocation->inventoryReservation->status = InventoryReservationStatus::Released;
        $allocation->inventoryReservation->save();

        $this->assertBlockedBy($order, (int) $this->balance($this->org, $this->showroom, $this->variant)->id, '2.0000');
    }

    public function test_fulfilled_and_cancelled_orders_do_not_block(): void
    {
        $this->ship($this->order('1.0000'), '1.0000');
        $cancelled = $this->order('1.0000');
        app(CancelSalesOrderAction::class)->execute($this->owner, $cancelled, 'Test');
        $balanceId = $this->strand($this->variant);

        $this->assertSame([], $this->shortfalls());
        $this->assertSame('0.0000', $this->apply($balanceId)['after']);
    }

    private function ship(SalesOrder $order, string $quantity): void
    {
        $engine = app(FulfillmentEngine::class);
        $lineId = (int) $order->lines()->value('id');
        $fulfillment = $engine->create($this->owner, $order->fresh(), [$lineId => $quantity], FulfillmentStatus::Delivered, Fulfillment::CHANNEL_DIRECT);
        $engine->consumeStock($this->owner, $order->fresh(), $fulfillment);
        $engine->syncOrder($this->owner, $order->fresh());
    }
}
