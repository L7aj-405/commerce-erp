<?php

namespace Tests\Feature\Uat;

use App\Actions\Fulfillment\HandFulfillmentToCarrierAction;
use App\Actions\Fulfillment\MarkFulfillmentDeliveredAction;
use App\Models\Fulfillment;
use App\Models\SalesOrder;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-02 T14 (D-R02-01): an order of 10 units fully covered by internal stock, dispatched 4 then 6, must never report a
 * supplier shortage. A partial dispatch shrinks the line's allocation by the shipped quantity (the shipped units move to
 * their own consumed reservation); the planner used to read only the shrunken allocation, so the line looked short by the
 * dispatched quantity, before and after delivery. A genuine shortage must still report exactly the missing quantity.
 *
 * Fixture (CommercialFlowTestCase): one warehouse with 30 units opened, a professional customer, 10 units per order.
 */
class UatProcurementShortageAfterDispatchTest extends CommercialFlowTestCase
{
    public function test_a_fully_reserved_order_needs_no_procurement_before_any_dispatch(): void
    {
        $line = $this->line($order = $this->order('10'));

        $this->assertCovered($order, $line, reserved: '10.0000');
    }

    public function test_dispatching_4_of_10_fully_reserved_units_raises_no_supplier_shortage(): void
    {
        $order = $this->order('10');
        $this->handOver($order, '4');

        $line = $this->line($order);
        $this->assertCovered($order, $line, reserved: '6.0000');
        $this->assertSame('10.0000', $line['internal_stock_covered_quantity'], 'shipped 4 + reserved 6 are internal stock');
        $this->assertSame('0.0000', $line['procurement_quantity']);
        $this->assertSame('0.0000', $line['remaining_to_order']);
        $this->assertSame([], app(SalesOrderProcurementPlanner::class)->derivable($order->fresh()), 'no requirement may be derived for shipped units');

        // The order page shows the same figures (the Logistics/procurement card reads this prop).
        $this->actingAs($this->owner)->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('procurementPlan.summary.state', 'covered')
            ->where('procurementPlan.summary.unresolved_count', 0)
            ->where('procurementPlan.lines.0.state', SalesOrderProcurementPlanner::COVERED)
            ->where('procurementPlan.lines.0.uncovered_quantity', '0.0000'));
    }

    public function test_the_order_stays_covered_after_partial_delivery_and_after_full_delivery(): void
    {
        $order = $this->order('10');
        $this->deliver($order, $this->handOver($order, '4'));
        $this->assertCovered($order, $this->line($order), reserved: '6.0000');

        $this->deliver($order, $this->handOver($order, '6'));
        $line = $this->line($order);
        $this->assertCovered($order, $line, reserved: '0.0000');
        $this->assertSame('10.0000', $line['total_covered_quantity'], 'delivered 10/10: the whole line was covered by stock');
    }

    public function test_three_partial_dispatches_keep_the_line_covered(): void
    {
        $order = $this->order('10');
        $this->handOver($order, '4');
        $this->handOver($order, '3');
        $this->assertCovered($order, $this->line($order), reserved: '3.0000');

        $this->handOver($order, '3');
        $this->assertCovered($order, $this->line($order), reserved: '0.0000');
    }

    public function test_a_genuine_shortage_still_reports_exactly_the_missing_quantity(): void
    {
        // Another order holds 10 and has shipped 4: on hand 26, reserved 6, free 20.
        $this->handOver($this->order('10'), '4');

        // A draft for 25 units: 20 can come from free stock, 5 are genuinely missing (no supplier confirmed).
        $draft = $this->createDraftOrder($this->owner, $this->organization, $this->store, $this->customer, ['sale_date' => '2026-10-29']);
        $this->addCatalogLine($this->owner, $draft, $this->variant, $this->warehouse, ['quantity' => '25']);

        $plan = app(SalesOrderProcurementPlanner::class)->plan($draft->fresh());
        $line = $plan['lines'][0];
        $this->assertSame(SalesOrderProcurementPlanner::UNRESOLVED, $line['state']);
        $this->assertSame('20.0000', $line['internal_stock_covered_quantity']);
        $this->assertSame('5.0000', $line['uncovered_quantity'], 'the real shortage, neither 0 nor the other order\'s shipped 4');
        $this->assertSame('no_supplier_confirmation', $line['unresolved_reason']);
        $this->assertSame(1, $plan['summary']['unresolved_count']);
        $this->assertFalse($plan['summary']['confirmation_ready']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** Physical hand-over to the carrier only (consumes stock; not delivered yet). */
    private function handOver(SalesOrder $order, string $quantity): Fulfillment
    {
        return app(HandFulfillmentToCarrierAction::class)->execute($this->owner, $order->fresh(), [
            'carrier_contact_id' => $this->carrier->id, 'handed_at' => '2026-10-29 09:00:00',
            'items' => [$order->lines()->first()->id => $quantity],
        ]);
    }

    private function deliver(SalesOrder $order, Fulfillment $fulfillment): void
    {
        app(MarkFulfillmentDeliveredAction::class)->execute($this->owner, $order->fresh(), $fulfillment);
    }

    /** @return array<string, mixed> */
    private function line(SalesOrder $order): array
    {
        return app(SalesOrderProcurementPlanner::class)->plan($order->fresh())['lines'][0];
    }

    /** @param array<string, mixed> $line */
    private function assertCovered(SalesOrder $order, array $line, string $reserved): void
    {
        $this->assertSame(SalesOrderProcurementPlanner::COVERED, $line['state']);
        $this->assertSame('0.0000', $line['uncovered_quantity'], 'no supplier shortage');
        $this->assertNull($line['unresolved_reason']);
        $this->assertSame([], $line['requirements']);
        $this->assertSame($reserved, $line['already_reserved_for_this_order'], 'units still held for this order');

        $summary = app(SalesOrderProcurementPlanner::class)->plan($order->fresh())['summary'];
        $this->assertSame('covered', $summary['state']);
        $this->assertSame(0, $summary['unresolved_count']);
        $this->assertFalse($summary['required']);
    }
}
