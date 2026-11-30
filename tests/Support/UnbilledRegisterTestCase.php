<?php

namespace Tests\Support;

use App\Actions\Fulfillment\HandFulfillmentToCarrierAction;
use App\Actions\Fulfillment\MarkFulfillmentDeliveredAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Models\Fulfillment;
use App\Models\OrganizationContact;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use Illuminate\Support\Carbon;

/** Shared fixtures of the FC-03.2 register tests: orders confirmed, shipped and paid by the real actions. */
abstract class UnbilledRegisterTestCase extends InvoiceRegisterTestCase
{
    private ?OrganizationContact $transporter = null;

    /** A confirmed order of non-stock lines (one per amount, quantity `$quantity` each), without tax. */
    protected function sale(string $total = '100.0000', array $attributes = [], ?Store $store = null, string $quantity = '1.0000'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $store ?? $this->store, null, $attributes + ['sale_date' => '2026-11-02']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total, 'quantity' => $quantity]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    protected function at(string $instant, callable $callback): mixed
    {
        Carbon::setTestNow($instant);
        try {
            return $callback();
        } finally {
            Carbon::setTestNow('2026-11-30 12:00:00');
        }
    }

    protected function payOrder(SalesOrder $order, string $amount, string $date = '2026-11-20')
    {
        return $this->recordPayment($this->owner, $order->fresh(), $this->cash, $amount, ['payment_date' => $date]);
    }

    protected function handOver(SalesOrder $order, string $instant = '2026-11-05 10:00:00'): SalesOrder
    {
        return $this->at($instant, fn () => app(FulfillSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh());
    }

    /** A carrier shipment of `$quantity` of the order's first line (everything when null). */
    protected function ship(SalesOrder $order, ?string $quantity = null, string $instant = '2026-11-04 09:00:00'): Fulfillment
    {
        $this->transporter ??= tap(new OrganizationContact)->forceFill([
            'organization_id' => $this->org->id, 'full_name' => 'Transport Fictif', 'company_name' => 'Transport Fictif',
            'contact_type' => OrganizationContact::TYPE_TRANSPORT, 'active' => true,
        ]);
        $this->transporter->exists || $this->transporter->save();
        $line = $order->lines()->first();

        return $this->at($instant, fn () => app(HandFulfillmentToCarrierAction::class)->execute($this->owner, $order->fresh(), [
            'carrier_contact_id' => $this->transporter->id, 'handed_at' => $instant,
            'items' => [$line->id => $quantity ?? (string) $line->quantity],
        ]));
    }

    protected function deliver(Fulfillment $shipment, string $instant = '2026-11-06 15:00:00'): Fulfillment
    {
        return $this->at($instant, fn () => app(MarkFulfillmentDeliveredAction::class)->execute($this->owner, $shipment->salesOrder->fresh(), $shipment->fresh(), $instant));
    }

    protected function filters(array $query = [], ?Store $store = null): UnbilledOrderFilters
    {
        [$filters, $errors] = UnbilledOrderFilters::fromInput(FinancePeriod::fromMonth('2026-11'), $store, $query + ['u_category' => 'all']);
        $this->assertSame([], $errors);

        return $filters;
    }

    /** @return array<string, array<string, mixed>> register rows keyed by order number */
    protected function rows(array $query = [], ?Store $store = null): array
    {
        return app(FinanceUnbilledOrderRegister::class)->selection($this->org->fresh(), $this->filters($query, $store))['rows']
            ->keyBy('order_number')->all();
    }

    /** @return array<string, mixed>|null */
    protected function row(SalesOrder $order, array $query = ['u_period' => 'all']): ?array
    {
        return $this->rows($query)[$order->order_number] ?? null;
    }
}
