<?php

namespace Tests\Feature\Sales\Remediation;

use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\SalesOrderPaymentCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReturnFlowTestCase;

/**
 * FC-03.3 final integration: the Finance remediation (netted returns, pending credits, return responsibilities) and the
 * POS transaction-integrity work (customer identification, payment correction) on the same documents.
 */
class FinanceAndPosIntegrationTest extends ReturnFlowTestCase
{
    /** An anonymous POS counter sale (12 000 TTC, cash), with a return of `$returned` units received before any invoice. */
    private function anonymousSaleWithReceivedReturn(string $returned = '4'): SalesOrder
    {
        $this->web()->post(route('pos.sales.store'), [
            'client_operation_id' => (string) Str::uuid(), 'warehouse_id' => $this->warehouse->id,
            'lines' => [['line_type' => 'catalog', 'product_variant_id' => $this->variant->id, 'quantity' => '10.0000', 'discount_type' => 'none', 'discount_value' => '0.0000']],
            'payments' => [['method' => 'cash', 'financial_account_id' => $this->cash->id, 'amount' => '12000.0000', 'cash_received' => '12000.0000', 'reference' => null]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $order = SalesOrder::query()->whereNull('customer_id')->latest('id')->firstOrFail();
        $this->received($order, $returned);

        return $order->fresh();
    }

    /** @return array{0: string, 1: string} total and netted return count of the draft */
    private function draftFigures(Invoice $invoice): array
    {
        $invoice = $invoice->fresh();

        return [(string) $invoice->total_incl_tax, (string) count($invoice->netted_returns ?? [])];
    }

    /** @param array<string, mixed> $overrides */
    private function assignHttp(SalesOrder $order, Invoice $draft, array $overrides = [])
    {
        return $this->web()->postJson(route('sales.orders.customer-assignment.store', $order->getKey()), array_replace([
            'operation_id' => (string) Str::uuid(), 'reason' => 'Facture demandée', 'source' => 'invoice', 'invoice_id' => $draft->id,
            'customer_id' => $this->company->id,
        ], $overrides));
    }

    /** @return array<string, string> money the order owes or is owed, from the payment calculator */
    private function owed(SalesOrder $order): array
    {
        $calculator = app(SalesOrderPaymentCalculator::class);
        $summary = $calculator->summary($order->fresh());

        return ['collected' => (string) $summary['collected'], 'refunded' => (string) $summary['refunded'], 'remaining' => (string) $summary['remaining'],
            'owed_back' => (string) $calculator->owedBackAmount($order->fresh())];
    }

    // ── A. Pending financial return filter ──────────────────────────────────

    public function test_the_pending_filter_lists_historical_returns_awaiting_a_credit_note_and_nothing_else(): void
    {
        $warehouseUser = $this->member(['sales_returns.view', 'sales_returns.receive']);
        $this->activate($this->owner, $this->org, $this->store);
        // Billed, then received: awaits a credit note. Its stored status is cleared to mimic a return received before R04.
        $billed = $this->deliveredOrder('3600.0000', null, '3');
        $this->issue($this->draft($billed));
        $awaiting = $this->openReturn($billed, '1');
        // Received before invoicing: netted by the invoice, never pending.
        $netted = $this->deliveredOrder('3600.0000', null, '3');
        $nettedReturn = $this->received($netted, '1');
        $this->issue($this->draft($netted));
        // Never invoiced: needs no credit note.
        $uninvoiced = $this->deliveredOrder('3600.0000', null, '3');
        $uninvoicedReturn = $this->received($uninvoiced, '1');
        // Credit note already issued: processed.
        $processed = $this->deliveredOrder('3600.0000', null, '3');
        $this->issue($this->draft($processed));
        $processedReturn = $this->received($processed, '1');
        $this->processAs($processedReturn)->assertSessionHasNoErrors();

        $this->receiveAs($awaiting, $warehouseUser)->assertSessionHasNoErrors();
        $this->assertSame('pending', CustomerReturn::query()->findOrFail($awaiting->id)->financial_status);
        DB::table('customer_returns')->whereIn('id', [$awaiting->id, $nettedReturn->id, $uninvoicedReturn->id, $processedReturn->id])->update(['financial_status' => null]);
        $this->assertSame(0, CreditNote::query()->where('customer_return_id', $nettedReturn->id)->count());

        $this->web()->actingAs($this->owner)->get(route('sales.returns.index', ['financial' => 'pending']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pendingFinancials', 1)->has('returns.data', 1)->where('returns.data.0.id', $awaiting->id));
        $this->web()->actingAs($this->owner)->get(route('sales.returns.index'))->assertInertia(fn (Assert $page) => $page->has('returns.data', 4)->where('pendingFinancials', 1));
        // The detail page agrees with the list.
        $this->web()->actingAs($this->owner)->get(route('sales.returns.show', $awaiting))->assertInertia(fn (Assert $page) => $page->where('stage', 'financial_pending'));
        foreach ([$nettedReturn, $uninvoicedReturn] as $return) {
            $this->web()->actingAs($this->owner)->get(route('sales.returns.show', $return))->assertInertia(fn (Assert $page) => $page->where('stage', fn ($stage) => $stage !== 'financial_pending'));
        }
    }

    // ── D. Net invoice traceability ─────────────────────────────────────────

    public function test_a_net_invoice_keeps_immutable_references_to_its_order_and_the_returns_it_nets(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $return = $this->received($order, '4');
        $this->assertSame(0, CreditNote::query()->count(), 'no credit note is created for a sale that was never invoiced');

        $draft = $this->draft($order);
        $issued = $this->issue($draft);

        $reference = $issued->fresh()->netted_returns[0];
        $this->assertSame([$return->return_number, $order->order_number, $return->id], [$reference['return_number'], $reference['sales_order_number'], $reference['customer_return_id']]);
        $this->assertNotNull($reference['received_at']);
        $this->assertSame(['7200.0000', 1], [$issued->total_incl_tax, count($issued->netted_returns)]);
        $this->assertSame(0, CreditNote::query()->count());
        $this->assertStringContainsString($return->return_number, $this->web()->get(route('invoices.print', $issued))->assertOk()->getContent());

        // The references are a snapshot: they do not move when the return document changes afterwards.
        DB::table('customer_returns')->where('id', $return->id)->update(['return_number' => 'CHANGED']);
        $this->assertSame($reference['return_number'], $issued->fresh()->netted_returns[0]['return_number']);
    }

    // ── Integration scenarios ───────────────────────────────────────────────

    public function test_identifying_the_customer_of_a_netted_draft_keeps_the_netting_and_the_amounts(): void
    {
        $order = $this->anonymousSaleWithReceivedReturn();
        $draft = $this->draft($order);
        $this->assertSame(['7200.0000', '1'], $this->draftFigures($draft));
        $before = $this->owed($order);

        $this->assignHttp($order, $draft)->assertOk();

        $this->assertSame($this->company->id, $order->fresh()->customer_id);
        $this->assertSame($this->company->id, $draft->fresh()->customer_id);
        $this->assertSame(['7200.0000', '1'], $this->draftFigures($draft), 'netting and totals survive the identification');
        $this->assertSame($before, $this->owed($order), 'identification touches no money');
        $issued = $this->issue($draft);
        $this->assertSame('7200.0000', $issued->total_incl_tax);
        $this->assertSame(1, AuditLog::query()->where('event', 'sales_order.customer_assigned')->count());
    }

    public function test_correcting_the_payment_of_a_netted_draft_changes_neither_the_netting_nor_the_amount_owed(): void
    {
        $order = $this->anonymousSaleWithReceivedReturn();
        $draft = $this->draft($order);
        $owedBefore = $this->owed($order);
        $payment = Payment::query()->where('status', 'posted')->latest('id')->firstOrFail();

        $this->web()->post(route('payments.correct', $payment), ['operation_id' => (string) Str::uuid(), 'method' => 'bank_transfer',
            'financial_account_id' => $this->bank->id, 'reason' => 'Virement reçu'])->assertSessionHasNoErrors();

        $this->assertSame(['7200.0000', '1'], $this->draftFigures($draft), 'netted return coverage is not erased');
        $this->assertSame($owedBefore, $this->owed($order), 'the amount owed does not change');
        $this->assertStringNotContainsStringIgnoringCase('esp', (string) $draft->fresh()->payment_method_summary, 'the draft follows the corrected method');
    }

    public function test_one_return_cannot_be_refunded_invoiced_or_credited_twice(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $this->issue($this->draft($order));
        $return = $this->received($order, '4');
        $warehouse = $this->member(['sales_returns.view', 'sales_returns.receive']);
        $finance = $this->member(['sales_returns.view', 'credit_notes.view', 'credit_notes.issue']);

        $this->receiveAs($return, $warehouse)->assertSessionHasNoErrors();
        $this->processAs($return, $finance)->assertSessionHasNoErrors();
        $this->processAs($return, $finance)->assertSessionHasNoErrors();

        $this->assertSame(1, CreditNote::query()->where('customer_return_id', $return->id)->where('status', 'issued')->count());
        $operation = (string) Str::uuid();
        $this->refundAs($return, '4800', null, $operation)->assertSessionHasNoErrors();
        $this->refundAs($return, '4800', null, $operation);
        $this->assertSame(1, DB::table('payment_refunds')->count());
        $this->refundAs($return, '4800')->assertSessionHasErrors();
        $this->assertSame(1, DB::table('payment_refunds')->count(), 'no second refund beyond what is owed back');
        $this->assertSame(1, Invoice::query()->where('status', 'issued')->count());
    }

    public function test_a_received_return_stays_one_unit_of_work_across_warehouse_and_finance(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $this->issue($this->draft($order));
        $return = $this->openReturn($order, '4');
        $warehouse = $this->member(['sales_returns.view', 'sales_returns.receive']);

        $this->receiveAs($return, $warehouse)->assertSessionHasNoErrors();

        $this->assertSame('pending', CustomerReturn::query()->findOrFail($return->id)->financial_status);
        $this->assertSame(0, CreditNote::query()->where('status', 'issued')->count(), 'a warehouse-only user cannot issue the credit note');
    }
}
