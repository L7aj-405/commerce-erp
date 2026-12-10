<?php

namespace Tests\Support;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** FC-03.3-R2 helpers over the FC-03.3 fixture: ordinary orders, returns and their separate financial steps over HTTP. */
abstract class ReturnFlowTestCase extends SalesLifecycleUatTestCase
{
    /** A confirmed, optionally paid and delivered ordinary order of `$quantity` standard units (1 200 TTC each). */
    protected function deliveredOrder(string $paid = '0', ?Customer $customer = null, string $quantity = '10'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer ?? $this->company, ['sale_date' => '2026-11-30']);
        $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => $quantity]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        if ($paid !== '0') {
            $this->pay($order, $paid);
        }
        $this->fulfillAll($order);

        return $order->fresh();
    }

    protected function openReturn(SalesOrder $order, string $quantity, ?int $lineId = null): CustomerReturn
    {
        $this->web()->actingAs($this->owner)->post(route('sales.orders.returns.store', $order), ['client_operation_id' => (string) Str::uuid(), 'reason' => 'Retour QA',
            'disposition' => 'restock', 'lines' => [['sales_order_line_id' => $lineId ?? $order->lines()->first()->id, 'quantity' => $quantity]]])
            ->assertSessionHasNoErrors()->assertRedirect();

        return CustomerReturn::query()->latest('id')->firstOrFail();
    }

    protected function receiveAs(CustomerReturn $return, ?User $actor = null): TestResponse
    {
        return $this->web()->actingAs($actor ?? $this->owner)->post(route('sales.returns.receive', $return));
    }

    protected function received(SalesOrder $order, string $quantity, ?int $lineId = null): CustomerReturn
    {
        $return = $this->openReturn($order, $quantity, $lineId);
        $this->receiveAs($return)->assertSessionHasNoErrors();

        return $return->fresh();
    }

    protected function processAs(CustomerReturn $return, ?User $actor = null): TestResponse
    {
        return $this->web()->actingAs($actor ?? $this->owner)->post(route('sales.returns.financials.store', $return));
    }

    protected function refundAs(CustomerReturn $return, string $amount, ?User $actor = null, ?string $operation = null): TestResponse
    {
        $payment = Payment::query()->whereHas('allocations', fn ($query) => $query->where('sales_order_id', $return->sales_order_id))->firstOrFail();

        return $this->web()->actingAs($actor ?? $this->owner)->post(route('sales.returns.refunds.store', $return), ['payment_id' => $payment->id,
            'amount' => $amount, 'reason' => 'Remboursement QA', 'client_operation_id' => $operation ?? (string) Str::uuid()]);
    }

    protected function replacement(ProductVariant $variant, string $quantity): array
    {
        return [['product_variant_id' => $variant->id, 'quantity' => $quantity]];
    }
}
