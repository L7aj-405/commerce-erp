<?php

namespace Tests\Feature\Sales\Remediation;

use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\Documents\InvoiceEligibility;
use Illuminate\Support\Str;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-R / FC033-D01: a full invoice is never created or issued over returned goods that no credit note covers. */
class InvoiceAfterReturnTest extends SalesLifecycleUatTestCase
{
    private function createReturn(SalesOrder $order, string $quantity): CustomerReturn
    {
        $this->web()->post(route('sales.orders.returns.store', $order), ['client_operation_id' => (string) Str::uuid(), 'reason' => 'Retour QA',
            'disposition' => 'restock', 'lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity]]])
            ->assertSessionHasNoErrors()->assertRedirect();

        return CustomerReturn::query()->latest('id')->firstOrFail();
    }

    private function receive(CustomerReturn $return): CustomerReturn
    {
        $this->web()->post(route('sales.returns.receive', $return))->assertSessionHasNoErrors()->assertRedirect();

        return $return->fresh();
    }

    private function refund(CustomerReturn $return, Payment $payment, string $amount): void
    {
        $this->web()->post(route('sales.returns.refunds.store', $return), ['payment_id' => $payment->id, 'amount' => $amount, 'reason' => 'Remboursement QA',
            'client_operation_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
    }

    /** @return array{SalesOrder, Payment} */
    private function settledSale(): array
    {
        $order = $this->counterSale($this->individual);

        return [$order, Payment::query()->latest('id')->firstOrFail()];
    }

    /** Draft creation is refused over HTTP, with the business message, and nothing is written. */
    private function assertDraftBlocked(SalesOrder $order): void
    {
        $writes = $this->writeFootprint();
        $this->draftHttp($order)->assertSessionHasErrors(['order' => __('invoices.returned_goods')]);
        $this->assertSame($writes, $this->writeFootprint());
        $this->web()->get(route('sales.orders.show', $order))->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoiceBlockedReason', __('invoices.returned_goods')));
    }

    public function test_no_return_leaves_the_normal_workflow_available(): void
    {
        [$order] = $this->settledSale();

        $this->assertNull(app(InvoiceEligibility::class)->refusalReason($order));
        $this->web()->get(route('sales.orders.show', $order))->assertInertia(fn ($page) => $page->where('invoiceBlockedReason', null));
        $this->issue($this->draft($order));
    }

    public function test_a_draft_return_has_no_effect_until_it_is_received(): void
    {
        [$order] = $this->settledSale();
        $this->createReturn($order, '4');

        $this->assertNull(app(InvoiceEligibility::class)->refusalReason($order));
        $this->draft($order);
    }

    public function test_a_partial_return_blocks_the_full_invoice_whatever_the_refund_state(): void
    {
        [$order, $payment] = $this->settledSale();
        $return = $this->receive($this->createReturn($order, '4'));
        $this->assertDraftBlocked($order);

        $this->refund($return, $payment, '4800');
        $this->assertDraftBlocked($order);

        $snapshot = $this->snapshot($order);
        $this->assertSame(['0.0000', '0.0000', '0.0000'], [$snapshot['receivable'], $snapshot['to_collect'], $snapshot['net_invoiced']]);
    }

    public function test_a_full_return_blocks_the_invoice(): void
    {
        [$order, $payment] = $this->settledSale();
        $this->refund($this->receive($this->createReturn($order, '10')), $payment, '12000');

        $this->assertDraftBlocked($order);
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_a_return_received_after_the_draft_blocks_issuance_without_consuming_a_number(): void
    {
        [$order] = $this->settledSale();
        $return = $this->createReturn($order, '4');
        $invoice = $this->draft($order);
        $this->receive($return);
        $writes = $this->writeFootprint();

        $this->issueHttp($invoice)->assertSessionHasErrors(['invoice' => __('invoices.returned_goods')]);

        $this->assertSame($writes, $this->writeFootprint());
        $this->assertSame(['draft', null], [$invoice->fresh()->status->value, $invoice->fresh()->invoice_number]);
        $this->web()->get(route('invoices.show', $invoice))->assertOk()
            ->assertInertia(fn ($page) => $page->where('issueBlockedReason', __('invoices.returned_goods')));
    }

    public function test_a_return_received_after_issuance_keeps_the_invoice_and_issues_a_credit_note(): void
    {
        [$order] = $this->settledSale();
        $invoice = $this->issue($this->draft($order));
        $before = $invoice->toArray();

        $this->receive($this->createReturn($order, '4'));

        $this->assertSame($before, $invoice->fresh()->toArray());
        $this->assertSame('4800.0000', CreditNote::query()->where('status', 'issued')->sole()->total_incl_tax);
    }

    public function test_a_return_opened_before_the_invoice_and_received_after_it_is_still_credited(): void
    {
        [$order] = $this->settledSale();
        $return = $this->createReturn($order, '4');
        $invoice = $this->issue($this->draft($order));
        $this->assertSame(0, CreditNote::query()->count());

        $this->receive($return);
        $this->web()->post(route('sales.returns.receive', $return));

        $note = CreditNote::query()->sole();
        $this->assertSame(['issued', '4800.0000', $invoice->id], [$note->status, $note->total_incl_tax, $note->invoice_id]);
        $snapshot = $this->snapshot($order);
        $this->assertSame(['7200.0000', '0.0000', '0.0000', '4800.0000'],
            [$snapshot['net_invoiced'], $snapshot['receivable'], $snapshot['to_collect'], $snapshot['refund_due']]);
    }

    public function test_crediting_at_reception_requires_the_credit_note_permission(): void
    {
        [$order] = $this->settledSale();
        $return = $this->createReturn($order, '4');
        $this->issue($this->draft($order));
        $receiver = $this->member(['sales_returns.view', 'sales_returns.receive']);
        $writes = $this->writeFootprint();

        $this->actingAs($receiver)->post(route('sales.returns.receive', $return))->assertForbidden();

        $this->assertSame($writes, $this->writeFootprint());
        $this->assertSame('draft', $return->fresh()->status);
    }

    public function test_cancelling_the_return_before_reception_restores_eligibility(): void
    {
        [$order] = $this->settledSale();
        $return = $this->createReturn($order, '4');
        $this->web()->post(route('sales.returns.cancel', $return), ['reason' => 'QA'])->assertSessionHasNoErrors();

        $this->issue($this->draft($order));
    }
}
