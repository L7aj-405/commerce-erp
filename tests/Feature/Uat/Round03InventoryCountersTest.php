<?php

namespace Tests\Feature\Uat;

use App\Actions\Fulfillment\CancelFulfillmentAction;
use App\Actions\Fulfillment\HandFulfillmentToCarrierAction;
use App\Actions\Fulfillment\StartFulfillmentPreparationAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\InventoryReservation;
use App\Models\SalesOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\InventoryReservationManager;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-03 FIX-04 / FIX-05: coverage, delivery and allocation counters of one order state agree on every surface (the
 * fulfillment engine, the procurement planner and the order page props).
 *
 * Fixture (CommercialFlowTestCase): one warehouse with 30 units opened, 10 units per order.
 */
class Round03InventoryCountersTest extends CommercialFlowTestCase
{
    public function test_a_partial_delivery_keeps_allocation_and_delivery_counters_in_agreement(): void
    {
        $order = $this->order('10');
        $this->ship($order, '4');

        $this->assertCounters($order, shipped: '4.0000', delivered: '4.0000', reserved: '6.0000');
    }

    public function test_multiple_deliveries_up_to_the_full_quantity_show_nothing_remaining_nor_short(): void
    {
        $order = $this->order('10');
        $this->ship($order, '4');
        $this->ship($order, '3');
        $this->assertCounters($order, shipped: '7.0000', delivered: '7.0000', reserved: '3.0000');

        $this->ship($order, '3');
        $this->assertCounters($order, shipped: '10.0000', delivered: '10.0000', reserved: '0.0000');
    }

    public function test_a_carrier_hand_over_is_shipped_but_not_delivered(): void
    {
        $order = $this->order('10');
        app(HandFulfillmentToCarrierAction::class)->execute($this->owner, $order->fresh(), [
            'carrier_contact_id' => $this->carrier->id, 'handed_at' => '2026-10-29 09:00:00', 'items' => [$order->lines()->first()->id => '4'],
        ]);

        $this->assertCounters($order, shipped: '4.0000', delivered: '0.0000', reserved: '6.0000');
    }

    public function test_cancelling_a_prepared_shipment_releases_its_claim_and_nothing_else(): void
    {
        $this->organization->forceFill(['settings' => [...(array) $this->organization->settings, 'fulfillment_mode' => 'advanced']])->save();
        $order = $this->order('10');
        $line = $order->lines()->first();
        $prepared = app(StartFulfillmentPreparationAction::class)->execute($this->owner, $order->fresh(), [$line->id => '4']);
        $state = app(FulfillmentEngine::class)->lineState($order->fresh())[$line->id];
        $this->assertSame('4.0000', $state['claimed_unshipped']);
        $this->assertSame('10.0000', $state['reserved']);

        app(CancelFulfillmentAction::class)->execute($this->owner, $order->fresh(), $prepared);

        $state = app(FulfillmentEngine::class)->lineState($order->fresh())[$line->id];
        $this->assertSame('0.0000', $state['planned']);
        $this->assertSame('0.0000', $state['claimed_unshipped']);
        $this->assertCounters($order, shipped: '0.0000', delivered: '0.0000', reserved: '10.0000');
    }

    public function test_a_received_return_changes_neither_delivery_nor_coverage_counters(): void
    {
        $this->enableReturns();
        $order = $this->order('10');
        $this->ship($order, '10');
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(),
            [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '2']], 'Retour', 'restock', (string) Str::uuid(), true, 'UAT');
        app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);

        $this->assertCounters($order, shipped: '10.0000', delivered: '10.0000', reserved: '0.0000');
    }

    public function test_a_released_reservation_is_not_reported_as_coverage(): void
    {
        $order = $this->order('10');
        $reservation = InventoryReservation::query()->where('organization_id', $this->organization->id)->where('reference', $order->order_number)->sole();
        app(InventoryReservationManager::class)->release($this->owner, $this->organization, $reservation);

        $line = app(SalesOrderProcurementPlanner::class)->plan($order->fresh())['lines'][0];
        $this->assertSame('0.0000', app(FulfillmentEngine::class)->lineState($order->fresh())[$line['line_id']]['reserved']);
        $this->assertSame('0.0000', $line['internal_stock_covered_quantity']);
        $this->assertSame('0.0000', $line['total_covered_quantity']);
        $this->assertSame('10.0000', $line['uncovered_quantity']);
        $this->assertSame(SalesOrderProcurementPlanner::UNRESOLVED, $line['state']);
    }

    private function assertCounters(SalesOrder $order, string $shipped, string $delivered, string $reserved): void
    {
        $lineId = $order->lines()->first()->id;
        $state = app(FulfillmentEngine::class)->lineState($order->fresh())[$lineId];
        $this->assertSame($shipped, $state['shipped']);
        $this->assertSame($delivered, $state['delivered']);
        $this->assertSame($reserved, $state['reserved']);

        $plan = app(SalesOrderProcurementPlanner::class)->plan($order->fresh());
        $this->assertSame('covered', $plan['summary']['state']);
        $this->assertSame('10.0000', $plan['lines'][0]['total_covered_quantity']);
        $this->assertSame('0.0000', $plan['lines'][0]['uncovered_quantity']);
        $this->assertSame($reserved, $plan['lines'][0]['already_reserved_for_this_order']);

        $this->actingAs($this->owner)->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('order.lines.0.handed_over_quantity', $shipped)
            ->has('order.lines.0.allocation_summary', 1)
            ->where('order.lines.0.allocation_summary.0.quantity', '10.0000')
            ->where('fulfillment.lines.0.shipped', $shipped)
            ->where('fulfillment.lines.0.delivered', $delivered)
            ->where('documents.deliveryQuantities.0.shipped', $shipped)
            ->where('documents.deliveryQuantities.0.delivered', $delivered)
            ->where('procurementPlan.lines.0.total_covered_quantity', '10.0000'));
    }

    /**
     * Returns are disabled by default (ReturnPolicyService); enable them for this organization through the settings workflow,
     * exactly as an administrator does, rather than writing the setting directly.
     */
    private function enableReturns(): void
    {
        $this->actingAs($this->owner)->put(route('return-policy.update'), [
            'scope' => 'organization', 'inherit' => false, 'enabled' => true, 'window_value' => 30, 'window_unit' => 'days',
            'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->organization->refresh();
    }
}
