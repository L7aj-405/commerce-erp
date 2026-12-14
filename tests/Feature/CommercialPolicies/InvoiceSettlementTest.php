<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Payments\ReversePaymentAction;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\FinanceReconciliationService;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommercialFlowTestCase;

/** CP-05: invoice-level settlement of partial invoices; one payment = one cash event, never a second debt. */
class InvoiceSettlementTest extends CommercialFlowTestCase
{
    private Invoice $invoice1;

    private Invoice $invoice2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
    }

    public function test_advance_settles_the_first_invoice_and_exposure_and_cash_are_counted_once(): void
    {
        $order = $this->twoInvoices();
        $advance = $this->receipt('3000.0000');
        $ledger = app(InvoiceSettlementLedger::class);
        $this->assertSame('0.0000', $ledger->invoicePosition($this->invoice1)['settled'], 'an unallocated advance settles nothing');

        $ledger->assign($this->owner, $advance, $this->invoice1, '3000.0000');

        $this->assertSame('1000.0000', $ledger->invoicePosition($this->invoice1->fresh())['outstanding']);
        $this->assertSame('6000.0000', $ledger->invoicePosition($this->invoice2->fresh())['outstanding']);
        $receivables = app(FinanceReceivablesService::class);
        $this->assertSame('7000.0000', $receivables->orderExposureSummaryAsOf($this->organization, Carbon::parse('2999-12-31'), null)['total']);
        $position = $receivables->customerPositionAsOf($this->organization, $this->customer->id, [$this->store->id]);
        $this->assertSame(['7000.0000', '0.0000', '0.0000'], [$position['receivable'], $position['unbilled'], $position['overcollected']]);
        $this->assertSame('7000.0000', $receivables->totalAsOf($this->organization, Carbon::parse('2999-12-31'), null));
        $this->assertSame('3000.0000', Decimal::normalize((string) Payment::query()->where('organization_id', $this->organization->id)->where('status', 'posted')->sum('amount')), 'cash exactly 3 000');
        $this->assertSame('3000.0000', Decimal::normalize((string) DB::table('payment_allocations')->where('sales_order_id', $order->id)->sum('amount')));
        $r1 = app(FinanceReconciliationService::class)->r1ReceivablesEqualExposure($this->organization);
        $this->assertSame('pass', $r1['status'], json_encode($r1));
    }

    public function test_over_allocation_is_refused_and_reallocation_moves_money_between_invoices(): void
    {
        $this->twoInvoices();
        $advance = $this->receipt('3000.0000');
        $ledger = app(InvoiceSettlementLedger::class);
        $ledger->assign($this->owner, $advance, $this->invoice1, '3000.0000');
        try {
            $ledger->assign($this->owner, $advance, $this->invoice1, '1500.0000');
            $this->fail('over-allocation must be refused');
        } catch (ValidationException) {
        }
        $this->assertSame('3000.0000', $ledger->invoicePosition($this->invoice1->fresh())['settled'], 'refused change leaves nothing behind');

        $ledger->assign($this->owner, $advance, $this->invoice2, '1000.0000', 'Client demande à solder la 2e facture');
        $this->assertSame(['2000.0000', '5000.0000'], [
            $ledger->invoicePosition($this->invoice1->fresh())['outstanding'], $ledger->invoicePosition($this->invoice2->fresh())['outstanding']]);
    }

    public function test_a_manual_assignment_through_the_advance_is_recorded_as_manual_with_actor_and_reason(): void
    {
        // FIX-03: the advance allocation recalculates the order; its oldest-due sync used to settle invoice 1 `auto` with that
        // money, which assign then moved (release + manual). The user's intent must be ONE manual row on the invoice they chose.
        $order = $this->twoInvoices();
        $advance = $this->receipt('3000.0000');
        $ledger = app(InvoiceSettlementLedger::class);
        $paymentsBefore = Payment::query()->where('organization_id', $this->organization->id)->count();

        $ledger->assign($this->owner, $advance, $this->invoice2, '3000.0000', 'Le client règle la 2e livraison');

        $rows = DB::table('invoice_settlements')->where('payment_id', $advance->id)->get();
        $this->assertCount(1, $rows, 'no auto row moved afterwards: '.json_encode($rows));
        $this->assertSame(['manual', 'Le client règle la 2e livraison', $this->owner->id, $this->invoice2->id, '3000.0000'], [
            $rows[0]->kind, $rows[0]->reason, (int) $rows[0]->created_by_user_id, (int) $rows[0]->invoice_id, Decimal::normalize((string) $rows[0]->amount)]);
        // Amounts are those the previous behaviour reached; no extra payment, the allocation is the advance itself.
        $this->assertSame(['4000.0000', '3000.0000'], [
            $ledger->invoicePosition($this->invoice1->fresh())['outstanding'], $ledger->invoicePosition($this->invoice2->fresh())['outstanding']]);
        $this->assertSame($paymentsBefore, Payment::query()->where('organization_id', $this->organization->id)->count());
        $this->assertSame('3000.0000', Decimal::normalize((string) DB::table('payment_allocations')->where('payment_id', $advance->id)->where('sales_order_id', $order->id)->sum('amount')));
        $audit = AuditLog::query()->where('event', 'invoice_settlement.assigned')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->owner->id, (int) $audit->actor_id);
        $this->assertSame('Le client règle la 2e livraison', $audit->new_values['reason'] ?? null);

        // Money of another payment that the user did not assign keeps settling oldest due first, `auto`.
        $other = $this->receipt('500.0000', [[$order, '500.0000']]);
        $this->assertSame('auto', DB::table('invoice_settlements')->where('payment_id', $other->id)->value('kind'));
        $this->assertSame((int) $this->invoice1->id, (int) DB::table('invoice_settlements')->where('payment_id', $other->id)->value('invoice_id'));
    }

    public function test_payments_on_the_order_settle_oldest_due_first_and_a_reversal_releases_them(): void
    {
        $order = $this->twoInvoices();
        $payment = $this->receipt('5000.0000', [[$order, '5000.0000']]);
        $ledger = app(InvoiceSettlementLedger::class);
        $this->assertSame(['0.0000', '5000.0000'], [
            $ledger->invoicePosition($this->invoice1->fresh())['outstanding'], $ledger->invoicePosition($this->invoice2->fresh())['outstanding']]);

        app(ReversePaymentAction::class)->execute($this->owner, $payment->fresh(), 'Virement rejeté');
        $this->assertSame(['4000.0000', '6000.0000'], [
            $ledger->invoicePosition($this->invoice1->fresh())['outstanding'], $ledger->invoicePosition($this->invoice2->fresh())['outstanding']]);
        $this->assertSame('10000.0000', app(FinanceReceivablesService::class)->totalAsOf($this->organization, Carbon::parse('2999-12-31'), null));
    }

    public function test_payment_before_issuance_settles_the_invoice_when_it_is_issued(): void
    {
        $order = $this->order('10');
        $this->receipt('2500.0000', [[$order, '2500.0000']]);
        $this->ship($order, '4');
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]]);
        $this->assertSame('1500.0000', app(InvoiceSettlementLedger::class)->invoicePosition($invoice)['outstanding']);
        $position = app(FinanceReceivablesService::class)->customerPositionAsOf($this->organization, $this->customer->id, [$this->store->id]);
        $this->assertSame(['1500.0000', '6000.0000'], [$position['receivable'], $position['unbilled']], 'receivable + unbilled = 7 500 remaining');
    }

    public function test_a_consolidated_invoice_never_duplicates_debt_across_its_orders(): void
    {
        $a = $this->order('2');
        $b = $this->order('3');
        $this->ship($a, '2');
        $this->ship($b, '3');
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($a, '2')->id, $this->deliveryNote($b, '3')->id]]);
        $this->receipt('1500.0000', [[$a, '1500.0000']]);

        $ledger = app(InvoiceSettlementLedger::class);
        $this->assertSame(['5000.0000', '1500.0000', '3500.0000'], array_values(array_intersect_key($ledger->invoicePosition($invoice->fresh()),
            array_flip(['total', 'settled', 'outstanding']))));
        $this->assertSame('1500.0000', Decimal::normalize((string) DB::table('invoice_settlements')->where('sales_order_id', $a->id)->sum('amount')));
        $this->assertSame(0, DB::table('invoice_settlements')->where('sales_order_id', $b->id)->count(), 'order A money never settles order B');

        $receivables = app(FinanceReceivablesService::class);
        $position = $receivables->customerPositionAsOf($this->organization, $this->customer->id, [$this->store->id]);
        $this->assertSame(['3500.0000', '0.0000'], [$position['receivable'], $position['unbilled']]);
        $this->assertSame('3500.0000', $receivables->orderExposureSummaryAsOf($this->organization, Carbon::parse('2999-12-31'), null)['total']);
        $this->assertSame('3500.0000', $receivables->totalAsOf($this->organization, Carbon::parse('2999-12-31'), null));
        $this->assertSame(1, Invoice::query()->where('scope', Invoice::SCOPE_CONSOLIDATED)->count(), 'one invoice row, not one per order');
        $this->assertSame('pass', app(FinanceReconciliationService::class)->r1ReceivablesEqualExposure($this->organization)['status']);
    }

    private function twoInvoices(): SalesOrder
    {
        $order = $this->order('10');
        $this->ship($order, '4');
        $this->invoice1 = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]]);
        $this->ship($order, '6');
        $this->invoice2 = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '6')->id]]);

        return $order;
    }
}
