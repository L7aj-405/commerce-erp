<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\CreateSourcedInvoiceAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Invoice;
use App\Models\InvoiceLineSource;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommercialFlowTestCase;

/** CP-04: partial and consolidated invoices, sourced, exact, never billing a unit twice. */
class PartialInvoicingTest extends CommercialFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
    }

    public function test_ten_units_invoiced_as_4000_then_6000_from_two_delivery_notes(): void
    {
        $order = $this->order('10');
        $this->ship($order, '4');
        $bl1 = $this->deliveryNote($order, '4');
        $invoice1 = $this->sourcedInvoice(['delivery_note_ids' => [$bl1->id]]);
        $this->ship($order, '6');
        $bl2 = $this->deliveryNote($order, '6');
        $invoice2 = $this->sourcedInvoice(['delivery_note_ids' => [$bl2->id]]);

        $this->assertSame(['4000.0000', '6000.0000'], [$invoice1->total_incl_tax, $invoice2->total_incl_tax]);
        $this->assertSame('10000.0000', Decimal::add($invoice1->total_incl_tax, $invoice2->total_incl_tax));
        $this->assertSame((string) $order->fresh()->total_incl_tax, Decimal::add($invoice1->total_incl_tax, $invoice2->total_incl_tax));
        $this->assertNotSame($invoice1->invoice_number, $invoice2->invoice_number);
        $this->assertNotSame($invoice1->invoice_family_id, $invoice2->invoice_family_id);
        $this->assertSame([Invoice::SCOPE_PARTIAL, Invoice::SCOPE_PARTIAL], [$invoice1->scope, $invoice2->scope]);
        $this->assertSame($bl1->lines->sole()->id, $invoice1->sources->sole()->delivery_note_line_id);

        $row = app(InvoicedQuantityLedger::class)->rows($order->fresh())[$order->lines()->first()->id];
        $this->assertSame(['10.0000', '0.0000'], [$row['invoiced'], $row['available']]);
        $this->assertRefused(fn () => $this->sourcedInvoice(['delivery_note_ids' => [$bl1->id]]), 'a delivery note is invoiced once');
        $this->assertRefused(fn () => app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $order->fresh()), 'no full invoice on top');
    }

    public function test_partial_invoicing_of_delivered_quantities_without_delivery_note_never_exceeds_delivery(): void
    {
        $order = $this->order('10');
        $line = $order->lines()->first();
        $this->ship($order, '3');
        $this->assertRefused(fn () => $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '4']]]), 'only delivered');
        $draft = $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '3']]], issue: false);
        $this->assertRefused(fn () => $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '1']]], issue: false),
            'a draft already holds the 3 delivered units');
        $this->assertSame('3000.0000', $draft->total_incl_tax);
    }

    public function test_one_consolidated_invoice_from_delivery_notes_of_two_orders(): void
    {
        $a = $this->order('2');
        $b = $this->order('3');
        $this->ship($a, '2');
        $this->ship($b, '3');
        $blA = $this->deliveryNote($a, '2');
        $blB = $this->deliveryNote($b, '3');

        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$blA->id, $blB->id]]);
        $this->assertSame([Invoice::SCOPE_CONSOLIDATED, '5000.0000', 2], [$invoice->scope, $invoice->total_incl_tax, $invoice->lines->count()]);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $invoice->sources->pluck('sales_order_id')->unique()->values()->all());

        $other = $this->createCustomer($this->organization, 'Autre client', ['type' => 'company']);
        $c = $this->order('1', $other);
        $this->assertRefused(fn () => app(CreateSourcedInvoiceAction::class)->execute($this->owner, ['lines' => [
            ['sales_order_line_id' => $c->lines()->first()->id, 'quantity' => '1'], ['sales_order_line_id' => $a->lines()->first()->id, 'quantity' => '1'],
        ]]), 'different customers are never consolidated');
    }

    public function test_residuals_add_up_exactly_with_a_percentage_discount_and_vat(): void
    {
        $this->activate($this->owner, $this->organization, $this->store);
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store, $this->customer, ['sale_date' => '2026-10-29']);
        $tax = $this->createTaxRate($this->organization, 'TVA 20%', '20.0000');
        $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => '3', 'unit_price_excl_tax' => '333.3300',
            'tax_rate_id' => $tax->id, 'discount_type' => 'percentage', 'discount_value' => '7.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh();
        $line = $order->lines()->first();
        $this->ship($order, '3');
        $parts = [];
        foreach (['1', '1', '1'] as $qty) {
            $parts[] = $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => $qty]]]);
        }
        foreach (['subtotal_excl_tax', 'discount_amount', 'tax_amount', 'total_incl_tax'] as $field) {
            $sum = collect($parts)->reduce(fn ($carry, Invoice $i) => Decimal::add($carry, $i->lines->sole()->{$field}), '0.0000');
            $this->assertSame(Decimal::normalize((string) $line->{$field}), $sum, $field);
        }
        $this->assertSame(3, InvoiceLineSource::query()->where('sales_order_line_id', $line->id)->count());
    }

    public function test_partial_invoicing_is_refused_without_the_policy(): void
    {
        $this->enablePartialInvoicing(false);
        $order = $this->order('2');
        $this->ship($order, '2');
        $this->assertRefused(fn () => $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '1']]]), 'policy off');
    }

    private function assertRefused(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail($message);
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
