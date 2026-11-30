<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-UAT group G: returns, refunds, commercial revisions and cancellations. */
class SalesLifecycleCorrectionTest extends SalesLifecycleUatTestCase
{
    /** A restocked return of `$quantity` units, created and received over HTTP. */
    private function returnUnits(SalesOrder $order, string $quantity): CustomerReturn
    {
        $this->web()->post(route('sales.orders.returns.store', $order), [
            'client_operation_id' => (string) Str::uuid(), 'reason' => 'Retour QA', 'disposition' => 'restock',
            'lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $return = CustomerReturn::query()->latest('id')->firstOrFail();
        $this->web()->post(route('sales.returns.receive', $return))->assertSessionHasNoErrors()->assertRedirect();

        return $return->fresh();
    }

    private function refund(CustomerReturn $return, Payment $payment, string $amount, ?string $operation = null)
    {
        return $this->web()->post(route('sales.returns.refunds.store', $return), ['payment_id' => $payment->id, 'amount' => $amount,
            'reason' => 'Remboursement QA', 'client_operation_id' => $operation ?? (string) Str::uuid()]);
    }

    /** @return array{SalesOrder, Payment} a counter sale, paid and handed over */
    private function settledSale(?Customer $customer = null): array
    {
        $order = $this->counterSale($customer ?? $this->individual);

        return [$order, Payment::query()->latest('id')->firstOrFail()];
    }

    public function test_g01_partial_return_and_refund_before_invoicing(): void
    {
        [$order, $payment] = $this->settledSale();
        $return = $this->returnUnits($order, '4');
        $returned = ['net_sales' => '7200.0000', 'on_hand' => '9.0000', 'register' => 'finalized'];
        $this->assertSame($this->expected('12000', 10, overrides: $returned), $this->snapshot($order));
        $row = $this->registerRow($order);
        $this->assertSame(['7200.0000', '4800.0000'], [$this->money($row['net']), $this->money($row['returned'])]);
        $this->assertSame(0, CreditNote::query()->count(), 'no invoice, no credit note');

        $operation = (string) Str::uuid();
        $this->refund($return, $payment, '4800', $operation)->assertSessionHasNoErrors();
        $after = $this->expected('12000', 10, overrides: $returned + ['refunded' => '4800.0000', 'cash' => '7200.0000', 'net_collected' => '7200.0000']);
        $this->assertSame($after, $this->snapshot($order));

        $before = $this->writeFootprint();
        $this->refund($return, $payment, '4800', $operation)->assertSessionHasNoErrors();
        $this->refund($return, $payment, '0.01')->assertSessionHasErrors('amount');
        $this->assertSame($before, $this->writeFootprint());
    }

    public function test_g_full_return_before_invoicing_is_listed_as_an_exception(): void
    {
        [$order, $payment] = $this->settledSale();
        $this->refund($this->returnUnits($order, '10'), $payment, '12000')->assertSessionHasNoErrors();

        $this->assertSame($this->expected('12000', 10, overrides: ['refunded' => '12000.0000', 'cash' => '0.0000', 'net_collected' => '0.0000',
            'net_sales' => '0.0000', 'on_hand' => '15.0000', 'register' => 'exception']), $this->snapshot($order));
        $this->assertSame('fully_returned', $this->registerRow($order)['payment_status']);
    }

    /**
     * FC033-D01 (DEFECT, current behaviour pinned, not endorsed): invoicing an order after a received return issues the
     * full gross amount with no credit note, so a customer who owes nothing appears with a 4 800 MAD receivable.
     * When FC033-D01 is fixed this test must be updated.
     */
    public function test_defect_fc033_d01_invoicing_after_a_partial_return_creates_a_phantom_receivable(): void
    {
        [$order, $payment] = $this->settledSale();
        $this->refund($this->returnUnits($order, '4'), $payment, '4800')->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $this->snapshot($order)['to_collect']);

        $invoice = $this->issue($this->draft($order));

        $this->assertSame('12000.0000', $this->money($invoice->total_incl_tax));
        $this->assertSame(0, CreditNote::query()->count());
        $this->assertSame($this->expected('12000', 10, true, overrides: [
            'refunded' => '4800.0000', 'cash' => '7200.0000', 'net_collected' => '7200.0000', 'net_sales' => '7200.0000', 'on_hand' => '9.0000',
            'net_invoiced' => '12000.0000', 'receivable' => '4800.0000', 'to_collect' => '4800.0000', 'remaining' => '0.0000',
        ]), $this->snapshot($order), 'order says nothing is due, the customer position says 4 800 is receivable');
    }

    /** FC033-D01, worst case: the whole sale was returned and refunded, and a full invoice can still be issued. */
    public function test_defect_fc033_d01_a_fully_returned_and_refunded_order_can_still_be_invoiced_in_full(): void
    {
        [$order, $payment] = $this->settledSale();
        $this->refund($this->returnUnits($order, '10'), $payment, '12000')->assertSessionHasNoErrors();

        $this->issue($this->draft($order));

        $snapshot = $this->snapshot($order);
        $this->assertSame(['0.0000', '0.0000', '12000.0000', '12000.0000', '12000.0000'],
            [$snapshot['net_sales'], $snapshot['remaining'], $snapshot['net_invoiced'], $snapshot['receivable'], $snapshot['to_collect']]);
    }

    public function test_g02_g04_partial_return_after_invoicing_issues_a_credit_note_then_refunds_the_excess(): void
    {
        [$order, $payment] = $this->settledSale();
        $this->issue($this->draft($order));
        $return = $this->returnUnits($order, '4');
        $this->assertSame('4800.0000', $this->money(CreditNote::query()->where('status', 'issued')->sole()->total_incl_tax));
        $credited = ['net_sales' => '7200.0000', 'net_invoiced' => '7200.0000', 'on_hand' => '9.0000'];
        $this->assertSame($this->expected('12000', 10, true, overrides: $credited + ['refund_due' => '4800.0000']), $this->snapshot($order));

        $this->refund($return, $payment, '4800')->assertSessionHasNoErrors();
        $this->assertSame($this->expected('12000', 10, true, overrides: $credited + ['refunded' => '4800.0000', 'cash' => '7200.0000',
            'net_collected' => '7200.0000']), $this->snapshot($order));
    }

    public function test_g03_full_return_after_invoicing_nets_the_invoice_to_zero(): void
    {
        [$order, $payment] = $this->settledSale();
        $invoice = $this->issue($this->draft($order));
        $this->refund($this->returnUnits($order, '10'), $payment, '12000')->assertSessionHasNoErrors();

        $this->assertSame('issued', $invoice->fresh()->status->value);
        $this->assertSame($this->expected('12000', 10, true, overrides: ['refunded' => '12000.0000', 'cash' => '0.0000', 'net_collected' => '0.0000',
            'net_sales' => '0.0000', 'net_invoiced' => '0.0000', 'on_hand' => '15.0000']), $this->snapshot($order));
    }

    public function test_g_return_on_an_unpaid_invoice_reduces_the_receivable_and_allows_no_refund(): void
    {
        [$order, $payment] = $this->settledSale($this->company);
        $this->issue($this->draft($order));
        $this->web()->post(route('payments.reverse', $payment), ['reason' => 'QA impayé'])->assertSessionHasNoErrors();
        $this->returnUnits($order, '4');

        $this->assertSame($this->expected(shipped: 10, issued: true, overrides: ['remaining' => '7200.0000', 'net_sales' => '7200.0000',
            'net_invoiced' => '7200.0000', 'receivable' => '7200.0000', 'to_collect' => '7200.0000', 'on_hand' => '9.0000']), $this->snapshot($order));
        $this->refund(CustomerReturn::query()->sole(), $payment, '4800')->assertSessionHasErrors();
        $this->assertSame(0, DB::table('payment_refunds')->count());
    }

    /**
     * FC033-D03 (DEFECT / functional gap, current behaviour pinned): only the POS writes the order's return warehouse, so
     * a delivered back-office order can never be returned (hence never credited).
     */
    public function test_defect_fc033_d03_a_delivered_back_office_order_cannot_be_returned(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->fulfillAll($order);
        $before = $this->writeFootprint();

        $this->web()->post(route('sales.orders.returns.store', $order), [
            'client_operation_id' => (string) Str::uuid(), 'reason' => 'Retour QA', 'disposition' => 'restock',
            'lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '4']],
        ])->assertSessionHasErrors('order');

        $this->web()->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn ($page) => $page->where('can.createReturn', true));
        $this->assertNull($order->fresh()->pos_warehouse_id);
        $this->assertSame($before, $this->writeFootprint());
        $this->assertSame($this->expected('12000', 10), $this->snapshot($order));
    }

    private function reviseQuantity(SalesOrder $order, string $quantity): void
    {
        $this->web()->post(route('sales.orders.corrections.store', $order), ['reason' => 'Correction QA'])->assertSessionHasNoErrors()->assertRedirect();
        $line = $order->lines()->first();
        app(SaveSalesOrderLineAction::class)->execute($this->owner, $order->fresh(), [
            'line_type' => 'catalog', 'product_variant_id' => $this->variant->id, 'warehouse_id' => $this->warehouse->id,
            'quantity' => $quantity, 'discount_type' => 'none', 'discount_value' => '0.0000',
        ], $line);
        $this->web()->post(route('sales.orders.confirm', $order))->assertSessionHasNoErrors()->assertRedirect();
    }

    /** @return array<string, mixed> expected figures of the order revised down to 8 units (9 600 TTC) */
    private function revised(array $overrides): array
    {
        return array_replace($this->expected(), ['ht' => '8000.0000', 'vat' => '1600.0000', 'ttc' => '9600.0000', 'cost' => '4800.0000',
            'margin' => '3200.0000', 'net_sales' => '9600.0000', 'reserved' => '8.0000'], $overrides);
    }

    public function test_g06_commercial_revision_before_invoicing_keeps_payments_and_re_reserves(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '4800.0000');

        $this->reviseQuantity($order, '8');

        $this->assertSame($this->revised(['collected' => '4800.0000', 'cash' => '4800.0000', 'net_collected' => '4800.0000',
            'remaining' => '4800.0000', 'unbilled' => '4800.0000', 'to_collect' => '4800.0000']), $this->snapshot($order));
    }

    public function test_g06_revision_of_an_invoiced_order_reissues_a_new_version_under_the_same_number(): void
    {
        $order = $this->sale($this->company);
        $first = $this->issue($this->draft($order));
        $this->web()->post(route('invoices.corrections.store', $first), ['reason' => 'QA'])->assertForbidden();

        $this->reviseQuantity($order, '8');
        $between = $this->snapshot($order);
        $this->assertSame(['12000.0000', '12000.0000', '0.0000'], [$between['net_invoiced'], $between['receivable'], $between['unbilled']],
            'the issued invoice stays authoritative until the replacement is issued');

        $second = $this->issue($this->draft($order));

        $this->assertSame([$first->invoice_number, 2, $first->id], [$second->invoice_number, $second->version, $second->corrected_invoice_id]);
        $this->assertSame('superseded', $first->fresh()->status->value);
        $this->assertSame('12000.0000', $this->money($first->fresh()->total_incl_tax));
        $this->assertSame($this->revised(['remaining' => '9600.0000', 'net_invoiced' => '9600.0000', 'receivable' => '9600.0000',
            'to_collect' => '9600.0000', 'unbilled' => '0.0000', 'issued_invoices' => 1, 'register' => 'absent']), $this->snapshot($order));
    }

    public function test_g06_the_payment_prerequisite_also_applies_to_a_replacement_invoice(): void
    {
        $order = $this->sale($this->individual, '8.0000');
        $this->pay($order, '9600.0000');
        $first = $this->issue($this->draft($order));

        $this->reviseQuantity($order, '10');

        $this->assertIssuanceRefused($this->draft($order));
        $this->assertSame('issued', $first->fresh()->status->value);
    }

    public function test_g07_cancelling_an_unpaid_unfulfilled_order_releases_the_reservation(): void
    {
        $order = $this->sale($this->individual);
        $this->web()->post(route('sales.orders.cancel', $order), ['reason' => 'QA'])->assertSessionHasNoErrors();

        $this->assertSame($this->expected(overrides: ['remaining' => '0.0000', 'net_sales' => '0.0000', 'unbilled' => '0.0000',
            'to_collect' => '0.0000', 'reserved' => '0.0000', 'register' => 'absent']), $this->snapshot($order));
        $this->draftHttp($order)->assertSessionHasErrors('order');
    }

    public function test_g08_cancelling_a_paid_unfulfilled_order_refunds_it_once(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000');
        $this->web()->post(route('sales.orders.cancel', $order), ['reason' => 'QA'])->assertSessionHasNoErrors();

        $this->assertSame($this->expected('12000', overrides: ['refunded' => '12000.0000', 'remaining' => '0.0000', 'cash' => '0.0000',
            'net_sales' => '0.0000', 'net_collected' => '0.0000', 'unbilled' => '0.0000', 'to_collect' => '0.0000',
            'reserved' => '0.0000', 'register' => 'absent']), $this->snapshot($order));
        $before = $this->writeFootprint();
        $this->web()->post(route('sales.orders.cancel', $order), ['reason' => 'QA']);
        $this->assertSame($before, $this->writeFootprint());
    }

    public function test_g09_g10_cancellation_is_refused_after_a_partial_delivery_or_an_issued_invoice(): void
    {
        $delivered = $this->sale($this->individual);
        $this->deliverUnits($delivered, 4);
        $invoiced = $this->sale($this->company, '1.0000');
        $this->issue($this->draft($invoiced));
        $before = $this->writeFootprint();

        foreach ([$delivered, $invoiced] as $order) {
            $this->web()->post(route('sales.orders.cancel', $order), ['reason' => 'QA'])->assertForbidden();
            $this->assertSame('confirmed', $order->fresh()->status->value);
        }
        $this->assertSame($before, $this->writeFootprint());
        $this->assertSame(1, Invoice::query()->where('status', 'issued')->count());
    }
}
