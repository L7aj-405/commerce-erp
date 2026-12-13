<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Payments\ReversePaymentAction;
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
