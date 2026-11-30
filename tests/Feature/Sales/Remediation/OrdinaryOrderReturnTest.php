<?php

namespace Tests\Feature\Sales\Remediation;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\InventoryMovementType;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\InventoryMovement;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-R / FC033-D03: ordinary (non-POS) sales orders can be returned, to an authorized warehouse, exactly once. */
class OrdinaryOrderReturnTest extends SalesLifecycleUatTestCase
{
    /** @param list<array{0: int, 1: string, 2?: int}> $lines [line id, quantity, warehouse id] */
    private function returnHttp(SalesOrder $order, array $lines, ?string $operation = null): TestResponse
    {
        return $this->web()->post(route('sales.orders.returns.store', $order), ['client_operation_id' => $operation ?? (string) Str::uuid(),
            'reason' => 'Retour QA', 'disposition' => 'restock', 'lines' => array_map(fn (array $line) => ['sales_order_line_id' => $line[0],
                'quantity' => $line[1]] + (isset($line[2]) ? ['warehouse_id' => $line[2]] : []), $lines)]);
    }

    private function createReturn(SalesOrder $order, array $lines): CustomerReturn
    {
        $this->returnHttp($order, $lines)->assertSessionHasNoErrors()->assertRedirect();

        return CustomerReturn::query()->latest('id')->firstOrFail();
    }

    private function receive(CustomerReturn $return): CustomerReturn
    {
        $this->web()->post(route('sales.returns.receive', $return))->assertSessionHasNoErrors()->assertRedirect();

        return $return->fresh(['lines']);
    }

    private function onHand(?Warehouse $warehouse = null): string
    {
        return $this->money($this->balance($this->org, $warehouse ?? $this->warehouse, $this->variant)->on_hand);
    }

    private function returnMovements(): int
    {
        return InventoryMovement::query()->where('movement_type', InventoryMovementType::CustomerReturn->value)->count();
    }

    private function delivered(): SalesOrder
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->fulfillAll($order);

        return $order->fresh();
    }

    private function assertReturnRefused(SalesOrder $order, array $lines, string $key = 'lines'): void
    {
        $writes = $this->writeFootprint();
        $this->returnHttp($order, $lines)->assertSessionHasErrors($key);
        $this->assertSame($writes, $this->writeFootprint());
        $this->assertSame(0, CustomerReturn::query()->where('sales_order_id', $order->id)->count());
    }

    public function test_a_single_warehouse_order_is_returned_to_its_origin_without_any_choice(): void
    {
        $order = $this->delivered();
        $line = $order->lines()->first()->id;

        $return = $this->createReturn($order, [[$line, '4']]);

        $this->assertSame($this->warehouse->id, (int) $return->warehouse_id);
        $this->assertSame(['5.0000', 0], [$this->onHand(), $this->returnMovements()], 'a draft moves no stock');
        $this->receive($return);
        $this->web()->post(route('sales.returns.receive', $return));
        $this->assertSame(['9.0000', 1], [$this->onHand(), $this->returnMovements()]);
        $this->assertSame('7200.0000', $this->snapshot($order)['net_sales']);
    }

    public function test_the_create_page_lists_delivered_returnable_and_destinations(): void
    {
        $order = $this->delivered();

        $this->web()->get(route('sales.orders.returns.create', $order))->assertOk()->assertInertia(fn ($page) => $page
            ->where('lines.0.delivered', '10.0000')->where('lines.0.returnable', '10.0000')
            ->where('lines.0.default_warehouse_id', $this->warehouse->id)->where('lines.0.requires_destination', false)
            ->has('warehouses'));
    }

    public function test_quantity_bounds_and_a_second_full_claim_are_refused(): void
    {
        $order = $this->delivered();
        $line = $order->lines()->first()->id;
        $this->assertReturnRefused($order, [[$line, '10.0001']]);

        $this->receive($this->createReturn($order, [[$line, '6']]));
        $this->returnHttp($order, [[$line, '4.0001']])->assertSessionHasErrors('lines');
        $this->receive($this->createReturn($order, [[$line, '4']]));
        $this->returnHttp($order, [[$line, '1']])->assertSessionHasErrors('lines');

        $this->assertSame(['15.0000', 2], [$this->onHand(), $this->returnMovements()]);
    }

    public function test_only_delivered_quantities_of_a_partly_delivered_order_are_returnable(): void
    {
        $order = $this->sale($this->individual);
        $line = $order->lines()->first()->id;
        $this->assertReturnRefused($order, [[$line, '1']], 'order');

        $this->deliverUnits($order, 4);
        $this->assertReturnRefused($order, [[$line, '4.0001']]);
        $this->receive($this->createReturn($order, [[$line, '3']]));

        $this->assertSame('14.0000', $this->onHand());
        $this->assertSame('partially_fulfilled', $order->fresh()->fulfillment_status->value);
    }

    public function test_goods_only_handed_to_a_carrier_are_not_returnable_yet(): void
    {
        $order = $this->sale($this->individual);
        $this->ship($order, '4');

        $this->assertReturnRefused($order, [[$order->lines()->first()->id, '1']], 'order');
    }

    public function test_lines_delivered_from_two_warehouses_each_return_to_their_origin(): void
    {
        $this->openStock($this->owner, $this->org, $this->secondWarehouse, $this->variant, '5.0000');
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->individual, ['sale_date' => '2026-11-30']);
        $first = $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => '3']);
        $second = $this->addCatalogLine($this->owner, $order, $this->variant, $this->secondWarehouse, ['quantity' => '2']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $this->fulfillAll($order);

        $return = $this->createReturn($order, [[$first->id, '1'], [$second->id, '2']]);

        $this->assertNull($return->warehouse_id, 'two destinations: none is arbitrarily promoted to the header');
        $this->receive($return);
        $this->assertSame(['13.0000', '5.0000'], [$this->onHand(), $this->onHand($this->secondWarehouse)]);
    }

    /** One line sourced 6 + 4 from two warehouses. */
    private function splitSourcedOrder(): SalesOrder
    {
        $this->openStock($this->owner, $this->org, $this->secondWarehouse, $this->variant, '5.0000');
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->individual, ['sale_date' => '2026-11-30']);
        $line = $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => '10']);
        $allocation = (array) DB::table('sales_order_inventory_allocations')->where('sales_order_line_id', $line->id)->first();
        DB::table('sales_order_inventory_allocations')->where('id', $allocation['id'])->update(['quantity' => '6']);
        unset($allocation['id']);
        DB::table('sales_order_inventory_allocations')->insert(array_replace($allocation, ['warehouse_id' => $this->secondWarehouse->id, 'quantity' => '4']));
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $this->fulfillAll($order);

        return $order->fresh();
    }

    public function test_a_line_delivered_from_several_warehouses_requires_an_explicit_destination(): void
    {
        $order = $this->splitSourcedOrder();
        $line = $order->lines()->first()->id;
        $this->web()->get(route('sales.orders.returns.create', $order))
            ->assertInertia(fn ($page) => $page->where('lines.0.requires_destination', true)->where('lines.0.default_warehouse_id', null));
        $this->assertReturnRefused($order, [[$line, '2']]);

        $this->receive($this->createReturn($order, [[$line, '2', $this->secondWarehouse->id]]));

        $this->assertSame(['9.0000', '3.0000'], [$this->onHand(), $this->onHand($this->secondWarehouse)]);
    }

    public function test_unauthorized_destinations_are_refused(): void
    {
        $order = $this->delivered();
        $line = $order->lines()->first()->id;
        $otherStore = $this->createWarehouse($this->org, 'Dépôt magasin B');
        $otherStore->forceFill(['store_id' => $this->secondStore->id])->save();
        $stranger = $this->createOrganization(User::factory()->create(), 'Autre organisation');
        $foreign = $this->createWarehouse($stranger, 'Dépôt étranger');
        $inactive = $this->createWarehouse($this->org, 'Dépôt fermé');
        $inactive->forceFill(['status' => 'inactive'])->save();
        $this->activate($this->owner, $this->org, $this->store);

        foreach ([$otherStore->id, $foreign->id, $inactive->id, 999999] as $warehouse) {
            $this->assertReturnRefused($order, [[$line, '1', $warehouse]]);
        }
        $this->createReturn($order, [[$line, '1', $this->secondWarehouse->id]]);
    }

    public function test_an_inactive_origin_is_never_restocked_silently(): void
    {
        $order = $this->delivered();
        $line = $order->lines()->first()->id;
        $return = $this->createReturn($order, [[$line, '1']]);
        $this->warehouse->forceFill(['status' => 'inactive'])->save();
        $writes = $this->writeFootprint();

        $this->web()->post(route('sales.returns.receive', $return))->assertSessionHasErrors('return');
        $this->assertSame($writes, $this->writeFootprint());
        $this->assertSame('draft', $return->fresh()->status);
        $this->returnHttp($order, [[$line, '1']])->assertSessionHasErrors('lines');
    }

    public function test_a_non_stock_item_is_returned_and_credited_without_any_inventory_movement(): void
    {
        $order = $this->serviceSale($this->company);
        $this->fulfillAll($order);
        $this->issue($this->draft($order));
        $movements = InventoryMovement::query()->count();

        $return = $this->receive($this->createReturn($order->fresh(), [[$order->lines()->first()->id, '1']]));

        $this->assertSame([null, null], [$return->warehouse_id, $return->lines->first()->warehouse_id]);
        $this->assertSame($movements, InventoryMovement::query()->count());
        $this->assertSame('1200.0000', CreditNote::query()->where('status', 'issued')->sole()->total_incl_tax);
        $this->web()->get(route('sales.returns.show', $return))->assertOk();
    }

    public function test_an_invoiced_unpaid_ordinary_order_return_reduces_the_receivable(): void
    {
        $order = $this->sale($this->company);
        $this->fulfillAll($order);
        $this->issue($this->draft($order));

        $this->receive($this->createReturn($order->fresh(), [[$order->lines()->first()->id, '10']]));

        $snapshot = $this->snapshot($order);
        $this->assertSame(['0.0000', '0.0000', '0.0000'], [$snapshot['net_invoiced'], $snapshot['receivable'], $snapshot['to_collect']]);
        $this->assertSame('15.0000', $this->onHand());
    }

    public function test_return_permissions_are_enforced(): void
    {
        $order = $this->delivered();
        $viewer = $this->member(['sales_orders.view', 'sales_returns.view']);

        $this->actingAs($viewer)->post(route('sales.orders.returns.store', $order), ['client_operation_id' => (string) Str::uuid(), 'reason' => 'QA',
            'disposition' => 'restock', 'lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '1']]])->assertForbidden();
        $this->assertSame(0, CustomerReturn::query()->count());
    }
}
