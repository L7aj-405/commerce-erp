<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Models\Fulfillment;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-UAT groups E (fulfillment) and F (unbilled register), reconciled on stock and money. */
class SalesLifecycleFulfillmentRegisterTest extends SalesLifecycleUatTestCase
{
    public function test_e01_full_direct_handover_consumes_the_reservation_once(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->fulfillAll($order);

        $this->assertSame($this->expected('12000', 10), $this->snapshot($order));
        $this->assertSame(['direct', 'finalized'], [$this->registerRow($order)['delivery_status'], $this->registerRow($order)['category']]);
    }

    public function test_e02_e03_four_then_six_units_are_delivered(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->deliverUnits($order, 4);

        $this->assertSame($this->expected('12000', 4), $this->snapshot($order));
        $this->assertSame('partially_fulfilled', $order->fresh()->fulfillment_status->value);

        $first = Fulfillment::query()->value('id');
        $this->handOverHttp($order, '6')->assertSessionHasNoErrors();
        $this->deliverHttp($order, Fulfillment::query()->where('id', '!=', $first)->value('id'))->assertSessionHasNoErrors();

        $this->assertSame($this->expected('12000', 10, overrides: ['consumption_movements' => 2]), $this->snapshot($order));
        $this->assertSame('fulfilled', $order->fresh()->fulfillment_status->value);
    }

    public function test_e04_e05_a_carrier_handover_is_not_a_delivery_and_confirmation_consumes_no_stock_twice(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->handOverHttp($order, '10')->assertSessionHasNoErrors();

        $this->assertSame($this->expected('12000', 10, delivered: 0), $this->snapshot($order));
        $this->assertNull(Fulfillment::query()->sole()->delivered_at);
        $this->assertNotContains($this->registerRow($order)['delivery_status'], ['delivered', 'direct']);

        $shipment = Fulfillment::query()->sole()->id;
        $this->deliverHttp($order, $shipment)->assertSessionHasNoErrors();
        $this->assertSame($this->expected('12000', 10), $this->snapshot($order));

        $footprint = $this->writeFootprint();
        $this->deliverHttp($order, $shipment)->assertSessionHasNoErrors();
        $this->assertSame($footprint, $this->writeFootprint(), 'E06 repeated confirmation');
        $this->assertSame($this->expected('12000', 10), $this->snapshot($order));
    }

    public function test_e06_repeated_handover_and_direct_fulfillment_are_not_applied_twice(): void
    {
        $order = $this->sale($this->individual);
        $operation = '0b4c1d2e-3f40-4a5b-8c6d-7e8f9a0b1c2d';
        $this->handOverHttp($order, '4', $operation)->assertSessionHasNoErrors();
        $footprint = $this->writeFootprint();
        $this->handOverHttp($order, '4', $operation)->assertSessionHasNoErrors();
        $this->assertSame($footprint, $this->writeFootprint());
        $this->assertSame($this->expected(shipped: 4, delivered: 0), $this->snapshot($order));

        $this->fulfillAll($order);
        $footprint = $this->writeFootprint();
        $response = $this->web()->post(route('sales.orders.fulfill', $order));
        $this->assertContains($response->status(), [302, 403]);
        $this->assertSame($footprint, $this->writeFootprint());
        $this->assertSame($this->expected(shipped: 10, delivered: 6, overrides: ['consumption_movements' => 2]), $this->snapshot($order));
    }

    public function test_e07_shipping_more_than_the_remaining_quantity_is_refused(): void
    {
        $order = $this->sale($this->individual);
        $line = $order->lines()->first()->id;
        foreach ([[0, '11'], [4, '6.0001']] as [$already, $tooMuch]) {
            if ($already > 0) {
                $this->deliverUnits($order, $already);
            }
            $before = $this->writeFootprint();
            $this->handOverHttp($order, $tooMuch)->assertSessionHasErrors("items.{$line}");
            $this->assertSame($before, $this->writeFootprint());
            $this->assertSame($this->expected(shipped: $already), $this->snapshot($order));
        }
    }

    public function test_e08_an_invoice_issued_before_a_partial_delivery_moves_no_stock(): void
    {
        $order = $this->sale($this->company);
        $this->issue($this->draft($order));
        $this->assertSame($this->expected(issued: true), $this->snapshot($order));

        $this->deliverUnits($order, 4);
        $this->assertSame($this->expected(shipped: 4, issued: true), $this->snapshot($order));
    }

    public function test_e09_a_partly_delivered_paid_order_can_be_invoiced_in_full_and_later_delivered(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->deliverUnits($order, 4);
        $this->issue($this->draft($order));
        $this->assertSame($this->expected('12000', 4, true), $this->snapshot($order));

        $this->fulfillAll($order);
        $this->assertSame($this->expected('12000', 10, true, overrides: ['consumption_movements' => 2]), $this->snapshot($order));
    }

    public function test_e10_a_non_stock_service_is_fulfilled_without_any_stock_effect(): void
    {
        $order = $this->serviceSale($this->individual);
        $this->pay($order, '1200.0000');
        $service = fn (array $overrides) => array_replace($this->expected(), [
            'ht' => '1000.0000', 'vat' => '200.0000', 'ttc' => '1200.0000', 'cost' => '0.0000', 'margin' => '0.0000',
            'collected' => '1200.0000', 'remaining' => '0.0000', 'cash' => '1200.0000', 'net_sales' => '1200.0000', 'net_collected' => '1200.0000',
            'unbilled' => '0.0000', 'to_collect' => '0.0000', 'reserved' => '0.0000',
        ], $overrides);
        $this->assertSame($service(['register' => 'to_finalize']), $this->snapshot($order));

        $this->fulfillAll($order);

        $this->assertSame($service(['register' => 'finalized']), $this->snapshot($order));
        $this->assertNull($order->lines()->first()->cost_total_snapshot, 'no cost is invented for a service');
    }

    public function test_f_a_zero_value_delivered_order_is_an_exception_listed_under_all(): void
    {
        $order = $this->serviceSale($this->individual, '0.0000');
        $this->fulfillAll($order);

        $row = $this->registerRow($order);
        $this->assertSame(['exception', 'zero_value', '0.0000'], [$row['category'], $row['payment_status'], $this->money($row['outstanding'])]);
    }

    public function test_f_an_older_paid_sale_stays_discoverable_through_all_periods(): void
    {
        $order = $this->sale($this->individual, saleDate: '2026-08-15');
        $this->pay($order, '12000.0000');
        $this->handOverHttp($order, '10')->assertSessionHasNoErrors();

        $this->assertSame('to_finalize', $this->registerRow($order)['category']);
        $this->assertSame('0.0000', $this->snapshot($order)['receivable'], 'a fully paid unbilled order is no receivable');
    }
}
