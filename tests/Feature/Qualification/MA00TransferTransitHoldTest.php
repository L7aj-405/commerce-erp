<?php

namespace Tests\Feature\Qualification;

use App\Actions\Inventory\ManualStockAdjustmentAction;
use App\Actions\Inventory\PlanShowroomReplenishmentAction;
use App\Actions\Inventory\PrepareTransferRequestAction;
use App\Actions\Inventory\ReceiveTransferRequestAction;
use App\Actions\Inventory\ShipTransferRequestAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\TransferRequestStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\TransferRequest;
use App\Models\User;
use App\Models\WarehouseReplenishmentSetting;
use App\Services\Inventory\TransferTransitHold;
use App\Services\ShowroomReplenishmentPlanner;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

/** MA-00B probes: shipped transfer stock must not be sold twice at the source before reception. */
class MA00TransferTransitHoldTest extends PosTestCase
{
    public function test_shipped_replenishment_units_cannot_be_sold_at_the_source(): void
    {
        $owner = User::factory()->create();
        $org = $this->createOrganization($owner);
        $store = $this->createStore($org, $owner);
        $showroom = $this->createWarehouse($org, 'Showroom');
        $depot = $this->createWarehouse($org, 'Dépôt');
        $variant = $this->createProduct($org, 'Article', 'ART1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $org, $store);
        $this->openStock($owner, $org, $depot, $variant, '2.0000');

        $setting = new WarehouseReplenishmentSetting;
        $setting->organization_id = $org->id;
        $setting->warehouse_id = $showroom->id;
        $setting->auto_replenish = true;
        $setting->default_minimum_quantity = '2.0000';
        $setting->save();

        $ids = app(PlanShowroomReplenishmentAction::class)->execute($owner, $org, $showroom);
        $request = TransferRequest::query()->whereKey($ids[0])->firstOrFail();
        app(PrepareTransferRequestAction::class)->execute($owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($owner, $request->fresh());

        // The two units left the depot on a truck. Selling them from the depot must be refused.
        $draft = $this->createPosDraft($owner, $org, $store, $depot);
        $this->addCatalogLine($owner, $draft, $variant, $depot, ['quantity' => '2.0000']);
        $sold = true;
        try {
            app(ConfirmSalesOrderAction::class)->execute($owner, $draft->fresh());
        } catch (ValidationException) {
            $sold = false;
        }

        // Either the sale is refused, or the reception still succeeds: never both a sale AND a stuck truck.
        $received = true;
        try {
            app(ReceiveTransferRequestAction::class)->execute($owner, $request->fresh());
        } catch (ValidationException) {
            $received = false;
        }
        $this->assertFalse($sold, 'Shipped units were sold at the source.');
        $this->assertTrue($received, 'The reception of the shipped units failed.');
        $this->assertSame(TransferRequestStatus::Received, $request->fresh()->status);
        $balances = InventoryBalance::query()->where('product_variant_id', $variant->id)->get()->keyBy('warehouse_id');
        $this->assertSame('0.0000', $balances[$depot->id]->on_hand);
        $this->assertSame('0.0000', $balances[$depot->id]->reserved);
        $this->assertSame('2.0000', $balances[$showroom->id]->on_hand);
        $this->assertSame(0, InventoryReservation::query()->where('reference_type', TransferRequest::class)->where('status', 'active')->count());
    }

    public function test_shipped_units_cannot_be_written_off_at_the_source(): void
    {
        $owner = User::factory()->create();
        $org = $this->createOrganization($owner);
        $store = $this->createStore($org, $owner);
        $showroom = $this->createWarehouse($org, 'Showroom');
        $depot = $this->createWarehouse($org, 'Dépôt');
        $variant = $this->createProduct($org, 'Article', 'ART1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $org, $store);
        $this->openStock($owner, $org, $depot, $variant, '2.0000');

        $setting = new WarehouseReplenishmentSetting;
        $setting->organization_id = $org->id;
        $setting->warehouse_id = $showroom->id;
        $setting->auto_replenish = true;
        $setting->default_minimum_quantity = '2.0000';
        $setting->save();
        $ids = app(PlanShowroomReplenishmentAction::class)->execute($owner, $org, $showroom);
        $request = TransferRequest::query()->whereKey($ids[0])->firstOrFail();
        app(PrepareTransferRequestAction::class)->execute($owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($owner, $request->fresh());

        $adjusted = true;
        try {
            app(ManualStockAdjustmentAction::class)->execute($owner, $org, $depot, $variant, ManualStockAdjustmentAction::DECREASE, '2.0000', 'damaged', null, '2.0000');
        } catch (\Throwable $e) {
            $adjusted = false;
        }
        $received = true;
        try {
            app(ReceiveTransferRequestAction::class)->execute($owner, $request->fresh());
        } catch (ValidationException) {
            $received = false;
        }
        $this->assertFalse($adjusted, 'Shipped units were written off at the source.');
        $this->assertTrue($received);
    }

    public function test_a_held_shipment_is_not_counted_twice_by_the_planner(): void
    {
        $owner = User::factory()->create();
        $org = $this->createOrganization($owner);
        $store = $this->createStore($org, $owner);
        $showroom = $this->createWarehouse($org, 'Showroom');
        $depot = $this->createWarehouse($org, 'Dépôt');
        $variant = $this->createProduct($org, 'Article', 'ART1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $org, $store);
        $this->openStock($owner, $org, $depot, $variant, '5.0000');

        $setting = new WarehouseReplenishmentSetting;
        $setting->organization_id = $org->id;
        $setting->warehouse_id = $showroom->id;
        $setting->auto_replenish = true;
        $setting->default_minimum_quantity = '2.0000';
        $setting->save();
        $ids = app(PlanShowroomReplenishmentAction::class)->execute($owner, $org, $showroom);
        $request = TransferRequest::query()->whereKey($ids[0])->firstOrFail();
        $planner = app(ShowroomReplenishmentPlanner::class);
        $this->assertSame('3.0000', $planner->transferableAt($org->id, $depot->id, $variant->id));

        app(PrepareTransferRequestAction::class)->execute($owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($owner, $request->fresh());

        // 5 on hand, 2 held for the truck: 3 remain, exactly as before shipping (not 1).
        $this->assertSame('2.0000', InventoryBalance::query()->where('warehouse_id', $depot->id)->where('product_variant_id', $variant->id)->value('reserved'));
        $this->assertSame('3.0000', $planner->transferableAt($org->id, $depot->id, $variant->id));
    }

    /** CP-07: the predeployment report finds a legacy shipped transfer (no hold) and changes nothing. */
    public function test_transit_hold_report_lists_legacy_shipments_without_modifying_anything(): void
    {
        $owner = User::factory()->create();
        $org = $this->createOrganization($owner);
        $store = $this->createStore($org, $owner);
        $showroom = $this->createWarehouse($org, 'Showroom');
        $depot = $this->createWarehouse($org, 'Dépôt');
        $variant = $this->createProduct($org, 'Article', 'ART3', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $org, $store);
        $this->openStock($owner, $org, $depot, $variant, '2.0000');
        $setting = new WarehouseReplenishmentSetting;
        $setting->organization_id = $org->id;
        $setting->warehouse_id = $showroom->id;
        $setting->auto_replenish = true;
        $setting->default_minimum_quantity = '2.0000';
        $setting->save();
        $request = TransferRequest::query()->whereKey(app(PlanShowroomReplenishmentAction::class)->execute($owner, $org, $showroom)[0])->firstOrFail();
        app(PrepareTransferRequestAction::class)->execute($owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($owner, $request->fresh());

        $this->artisan('inventory:transit-hold-report')->expectsOutputToContain('Rien à traiter')->assertSuccessful();

        // Simulate a shipment made before MA-00: no transit hold at the source.
        app(TransferTransitHold::class)->release($owner, $request->fresh());
        $before = [InventoryReservation::query()->count(), InventoryBalance::query()->get(['on_hand', 'reserved'])->toArray(), $request->fresh()->status];

        $this->artisan('inventory:transit-hold-report', ['--organization' => $org->id])
            ->expectsOutputToContain('1 ligne(s) de transfert expédiées sans réservation de transit')->assertSuccessful();
        $this->assertSame($before, [InventoryReservation::query()->count(), InventoryBalance::query()->get(['on_hand', 'reserved'])->toArray(), $request->fresh()->status], 'read-only');
    }
}
