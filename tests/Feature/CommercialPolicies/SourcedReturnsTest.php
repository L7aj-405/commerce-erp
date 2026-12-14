<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ProcessCustomerReturnFinancialsAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\FinanceReconciliationService;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Services\Returns\ReturnConditionStock;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommercialFlowTestCase;

/** CP-06: returns and credit notes against partial / consolidated invoices, per-line stock disposition. */
class SourcedReturnsTest extends CommercialFlowTestCase
{
    private Invoice $invoice1;

    private Invoice $invoice2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
    }

    public function test_returning_two_units_of_invoice_one_credits_2000_on_it_and_preserves_the_originals(): void
    {
        $order = $this->twoInvoices();
        $advance = $this->receipt('3000.0000');
        app(InvoiceSettlementLedger::class)->assign($this->owner, $advance, $this->invoice1, '3000.0000');
        $stockBefore = $this->onHand();
        $snapshot = [$this->invoice1->fresh()->only(['invoice_number', 'total_incl_tax', 'status']), $this->invoice2->fresh()->only(['invoice_number', 'total_incl_tax', 'status'])];

        $return = $this->returnUnits($order, '2', invoice: $this->invoice1, disposition: 'resalable');

        $note = CreditNote::query()->where('customer_return_id', $return->id)->sole();
        $this->assertSame(['issued', '2000.0000', $this->invoice1->id], [$note->status, $note->total_incl_tax, $note->invoice_id]);
        $this->assertSame($snapshot, [$this->invoice1->fresh()->only(['invoice_number', 'total_incl_tax', 'status']), $this->invoice2->fresh()->only(['invoice_number', 'total_incl_tax', 'status'])], 'originals untouched');
        $this->assertSame(InventoryQuantity::add($stockBefore, '2'), $this->onHand(), 'resalable units back in stock once');

        $ledger = app(InvoiceSettlementLedger::class);
        // Invoice 1 is now worth 2 000: 1 000 of the advance moves to invoice 2. Cash stays 3 000.
        $this->assertSame(['0.0000', '5000.0000'], [$ledger->invoicePosition($this->invoice1->fresh())['outstanding'], $ledger->invoicePosition($this->invoice2->fresh())['outstanding']]);
        $receivables = app(FinanceReceivablesService::class);
        $this->assertSame('5000.0000', $receivables->orderExposureSummaryAsOf($this->organization, Carbon::parse('2999-12-31'), null)['total']);
        $position = $receivables->customerPositionAsOf($this->organization, $this->customer->id, [$this->store->id]);
        $this->assertSame(['5000.0000', '0.0000', '0.0000'], [$position['receivable'], $position['unbilled'], $position['overcollected']]);
        $this->assertSame('pass', app(FinanceReconciliationService::class)->r1ReceivablesEqualExposure($this->organization)['status']);

        // No double credit: invoice 1 has only 2 creditable units left; replaying financial processing changes nothing.
        $this->assertRefused(fn () => $this->returnUnits($order, '3', invoice: $this->invoice1));
        app(ProcessCustomerReturnFinancialsAction::class)->execute($this->owner, $return->fresh());
        $this->assertSame(1, CreditNote::query()->where('customer_return_id', $return->id)->count());
        $row = app(InvoicedQuantityLedger::class)->rows($order->fresh())[$order->lines()->first()->id];
        $this->assertSame(['10.0000', '2.0000', '2.0000', '0.0000'], [$row['invoiced'], $row['credited'], $row['returned'], $row['available']]);
    }

    public function test_uninvoiced_delivered_units_come_back_without_a_credit_note_and_reduce_what_can_be_invoiced(): void
    {
        $order = $this->order('10');
        $this->ship($order, '6');
        $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '4']]]);
        $return = $this->returnUnits($order, '1');
        $this->assertNull($return->lines->sole()->invoice_line_id, 'not-invoiced units first');
        $this->assertSame(0, CreditNote::query()->where('customer_return_id', $return->id)->count());
        $this->assertSame('1.0000', app(InvoicedQuantityLedger::class)->rows($order->fresh())[$order->lines()->first()->id]['available']);
        // Two more units now exceed the uninvoiced quantity: credited on the issued invoice.
        $second = $this->returnUnits($order, '2');
        $this->assertNotNull($second->lines->sole()->invoice_line_id);
        $this->assertSame('2000.0000', CreditNote::query()->where('customer_return_id', $second->id)->sole()->total_incl_tax);
    }

    public function test_quarantine_is_held_outside_stock_then_released_or_written_off_once(): void
    {
        $order = $this->twoInvoices();
        $before = $this->onHand();
        $quarantine = $this->returnUnits($order, '3', invoice: $this->invoice2, disposition: 'quarantine');
        $damaged = $this->returnUnits($order, '1', invoice: $this->invoice2, disposition: 'damaged');
        $noReturn = $this->returnUnits($order, '1', invoice: $this->invoice1, disposition: 'no_return');
        $this->assertSame($before, $this->onHand(), 'held units are not sellable');
        $conditions = app(ReturnConditionStock::class);
        $this->assertSame(['damaged' => '1.0000', 'quarantine' => '3.0000'], $this->sorted($conditions->balances($this->organization->id, $this->warehouse->id, $this->variant->id)));
        $this->assertSame(['credit notes' => 3, 'credited' => '5000.0000'], ['credit notes' => CreditNote::query()->where('status', 'issued')->count(),
            'credited' => Decimal::normalize((string) CreditNote::query()->where('status', 'issued')->sum('total_incl_tax'))]);

        // UAT-FIX-01 T24: each quantity is explicit; the loss is confirmed; a replay (same operation key) changes nothing.
        $line = $quarantine->lines->sole();
        $conditions->inspect($this->owner, $line, '2', '1', 'Contrôle qualité : 2 conformes, 1 rayé', 'insp-1', confirmLoss: true);
        $conditions->inspect($this->owner, $line, '2', '1', 'rejeu', 'insp-1', confirmLoss: true);
        $this->assertSame(InventoryQuantity::add($before, '2'), $this->onHand(), 'released once');
        $this->assertSame('0.0000', $conditions->held($line));
        $this->assertRefused(fn () => $conditions->inspect($this->owner, $damaged->lines->sole(), '1', '0', 'tentative', 'insp-2'));
        $conditions->inspect($this->owner, $damaged->lines->sole(), '0', '1', 'Perte', 'insp-3', confirmLoss: true);
        $this->assertSame(['damaged' => '0.0000', 'quarantine' => '0.0000'], $this->sorted($conditions->balances($this->organization->id, $this->warehouse->id, $this->variant->id)));
        $this->assertSame(0, DB::table('inventory_condition_movements')->where('customer_return_line_id', $noReturn->lines->sole()->id)->count());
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

    private function returnUnits(SalesOrder $order, string $quantity, ?Invoice $invoice = null, ?string $disposition = null): CustomerReturn
    {
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
            'sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity, 'invoice_id' => $invoice?->id, 'disposition' => $disposition,
        ]], 'Retour client', 'restock', (string) Str::uuid());

        return app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return)->fresh(['lines']);
    }

    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }

    private function assertRefused(callable $callback): void
    {
        try {
            $callback();
            $this->fail('expected a refusal');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
