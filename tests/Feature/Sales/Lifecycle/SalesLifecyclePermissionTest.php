<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Models\CustomerReturn;
use App\Models\Fulfillment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-UAT section 14: direct HTTP requests without the permission, from another store and from another organization. */
class SalesLifecyclePermissionTest extends SalesLifecycleUatTestCase
{
    private const VIEW_ONLY = ['sales_orders.view', 'invoices.view', 'payments.view', 'customers.view', 'finance.view', 'delivery_notes.view', 'sales_returns.view'];

    private const EVERY_MUTATION = ['sales_orders.view', 'sales_orders.confirm', 'sales_orders.update', 'sales_orders.cancel', 'sales_orders.fulfill',
        'payments.create', 'payments.reverse', 'payments.refund', 'fulfillment.dispatch', 'fulfillment.mark_delivered', 'invoices.view', 'invoices.create',
        'invoices.issue', 'invoices.update_draft', 'sales_returns.create', 'sales_returns.receive', 'finance.view', 'customers.view', 'finance.customers.terms.manage'];

    /**
     * Every guarded mutation of one lifecycle, prepared by the owner.
     *
     * @return array<string, callable(): TestResponse>
     */
    private function operations(): array
    {
        $unconfirmed = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->company);
        $this->addCatalogLine($this->owner, $unconfirmed, $this->variant, $this->warehouse);
        $open = $this->sale($this->company, '2.0000');
        $payment = $this->pay($open, '1200.0000');
        $shipped = $this->sale($this->company, '2.0000');
        $this->handOverHttp($shipped, '1')->assertSessionHasNoErrors();
        $shipment = Fulfillment::query()->sole()->id;
        $draftOrder = $this->sale($this->company, '1.0000');
        $draft = $this->draft($draftOrder);
        $issuedOrder = $this->sale($this->company, '1.0000');
        $issued = $this->issue($this->draft($issuedOrder));
        $fresh = $this->sale($this->company, '1.0000');

        return [
            'order confirmation' => fn () => $this->web()->post(route('sales.orders.confirm', $unconfirmed)),
            'payment creation' => fn () => $this->payHttp($open, '1.0000'),
            'payment reversal' => fn () => $this->web()->post(route('payments.reverse', $payment), ['reason' => 'QA']),
            'direct fulfillment' => fn () => $this->web()->post(route('sales.orders.fulfill', $open)),
            'carrier handover' => fn () => $this->handOverHttp($open, '1'),
            'delivery confirmation' => fn () => $this->deliverHttp($shipped, $shipment),
            'invoice creation' => fn () => $this->draftHttp($fresh),
            'invoice issuance' => fn () => $this->issueHttp($draft),
            'invoice correction' => fn () => $this->web()->post(route('invoices.corrections.store', $issued), ['reason' => 'QA']),
            'order correction' => fn () => $this->web()->post(route('sales.orders.corrections.store', $open), ['reason' => 'QA']),
            'order cancellation' => fn () => $this->web()->post(route('sales.orders.cancel', $open), ['reason' => 'QA']),
            'customer financial terms' => fn () => $this->setPolicy($this->company, 'after_full_payment'),
        ];
    }

    private function assertEveryOperationDenied(array $operations, User $actor, array $statuses): void
    {
        $this->actingAs($actor);
        $before = [$this->writeFootprint(), SalesOrder::query()->orderBy('id')->pluck('status', 'id')->map->value->all(), Invoice::query()->orderBy('id')->pluck('status', 'id')->map->value->all()];
        foreach ($operations as $label => $operation) {
            $this->assertContains($operation()->status(), $statuses, $label);
        }
        $this->assertSame($before, [$this->writeFootprint(), SalesOrder::query()->orderBy('id')->pluck('status', 'id')->map->value->all(), Invoice::query()->orderBy('id')->pluck('status', 'id')->map->value->all()]);
    }

    public function test_view_only_users_are_forbidden_from_every_lifecycle_mutation(): void
    {
        $operations = $this->operations();

        $this->assertEveryOperationDenied($operations, $this->member(self::VIEW_ONLY), [403]);
    }

    public function test_a_fully_permitted_user_of_another_store_cannot_touch_this_stores_documents(): void
    {
        $operations = $this->operations();
        unset($operations['customer financial terms']); // customers are organization-wide, not store-scoped

        $this->assertEveryOperationDenied($operations, $this->member(self::EVERY_MUTATION, $this->secondStore), [403, 404]);
    }

    public function test_the_owner_of_another_organization_cannot_touch_these_documents(): void
    {
        $operations = $this->operations();
        $stranger = User::factory()->create();
        $other = $this->createOrganization($stranger, 'Autre organisation fictive');
        $this->activate($stranger, $other, $this->createStore($other, $stranger));

        $this->assertEveryOperationDenied($operations, $stranger, [403, 404]);
    }

    public function test_invoice_creation_does_not_grant_issuance(): void
    {
        $order = $this->sale($this->company);
        $this->actingAs($this->member(['sales_orders.view', 'invoices.view', 'invoices.create']));
        $draft = $this->draft($order);

        $this->issueHttp($draft)->assertForbidden();
        $this->assertSame('draft', $draft->fresh()->status->value);
    }

    public function test_refund_requires_the_refund_permission(): void
    {
        $order = $this->counterSale($this->individual);
        $payment = Payment::query()->sole();
        $this->web()->post(route('sales.orders.returns.store', $order), ['client_operation_id' => (string) Str::uuid(), 'reason' => 'QA', 'disposition' => 'restock',
            'lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '1']]])->assertSessionHasNoErrors();
        $return = CustomerReturn::query()->sole();
        $this->web()->post(route('sales.returns.receive', $return))->assertSessionHasNoErrors();
        $before = $this->writeFootprint();
        $this->actingAs($this->member(['sales_orders.view', 'payments.create', 'payments.reverse', 'sales_returns.view', 'sales_returns.create', 'sales_returns.receive']));

        $this->web()->post(route('sales.returns.refunds.store', $return), ['payment_id' => $payment->id, 'amount' => '1200', 'reason' => 'QA', 'client_operation_id' => (string) Str::uuid()])
            ->assertForbidden();

        $this->assertSame($before, $this->writeFootprint());
    }
}
