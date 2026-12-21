<?php

namespace Tests\Feature\Uat;

use App\Actions\Documents\IssueInvoiceAction;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Support\InventoryQuantity;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-02 FIX-04 (T17 note "drafts 31 and 32 overlap potential source quantities"). Staging shape: SO-000034, 10 units delivered
 * on DN-000003 (4) and DN-000004 (6); draft 31 invoices 4 units BY QUANTITY (no note); grouped draft 32 invoices DN-000003 (4).
 * The investigation found no defect: a draft is a reservation in InvoicedQuantityLedger, so the two drafts hold 8 distinct units of
 * the 10 delivered, and issuance re-checks every quantity under the order lock. This pins that behaviour end to end.
 */
class UatSourcedDraftOverlapTest extends CommercialFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $this->actingAs($this->owner);
    }

    public function test_a_quantity_draft_and_a_note_draft_never_bill_more_than_was_delivered(): void
    {
        $order = $this->order('10');
        $line = $order->lines()->first();
        $this->ship($order, '4');
        $dn3 = $this->deliveryNote($order, '4');
        $this->ship($order, '6');
        $dn4 = $this->deliveryNote($order, '6');

        $draft31 = $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '4']]], issue: false);
        $draft32 = $this->sourcedInvoice(['delivery_note_ids' => [$dn3->id]], issue: false);
        $this->assertSame('4.0000', $this->quantity($draft31));
        $this->assertSame('4.0000', $this->quantity($draft32), 'DN-000003 still has its own 4 units: 8 of 10 are now held');
        $this->assertSame('2.0000', $this->available($order), 'the two drafts hold 8 distinct units');

        // DN-000004 (6 delivered) can only bring the 2 units nobody holds; a further quantity draft of 3 is refused.
        $notes = app(InvoicedQuantityLedger::class)->deliveryNoteInvoiceable($this->organization->id, [$dn4->id]);
        $this->assertSame('2.0000', $notes[$dn4->id]['remaining']);
        $this->assertRefused(fn () => $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '3']]], issue: false));
        $draft33 = $this->sourcedInvoice(['delivery_note_ids' => [$dn4->id]], issue: false);
        $this->assertSame('2.0000', $this->quantity($draft33));
        $this->assertSame('0.0000', $this->available($order));

        // Issuing the three drafts bills exactly the 10 delivered units, once.
        foreach ([$draft31, $draft32, $draft33] as $draft) {
            $this->issue($draft);
        }
        $issued = Invoice::query()->where('organization_id', $this->organization->id)->where('status', InvoiceStatus::Issued->value)->with('sources')->get();
        $this->assertCount(3, $issued);
        $this->assertSame('10.0000', $issued->flatMap->sources->reduce(fn (string $sum, $s) => InventoryQuantity::add($sum, (string) $s->quantity), '0'));
        $this->assertSame('10000.0000', $issued->reduce(fn (string $sum, Invoice $i) => bcadd($sum, (string) $i->total_incl_tax, 4), '0'));
        $this->assertRefused(fn () => $this->sourcedInvoice(['delivery_note_ids' => [$dn3->id, $dn4->id]], issue: false));
        $this->assertRefused(fn () => $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '1']]], issue: false));
    }

    public function test_a_draft_holding_every_delivered_unit_is_issued_once_only(): void
    {
        $order = $this->order('10');
        $line = $order->lines()->first();
        $this->ship($order, '10');
        $draft = $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '10']]], issue: false);
        $this->assertSame('0.0000', $this->available($order));

        $this->issue($draft);
        $this->assertRefused(fn () => app(IssueInvoiceAction::class)->execute($this->owner, $draft->fresh()));
        $this->assertSame(1, Invoice::query()->where('organization_id', $this->organization->id)->where('status', InvoiceStatus::Issued->value)->count());
    }

    private function issue(Invoice $draft): void
    {
        app(IssueInvoiceAction::class)->execute($this->owner, $draft->fresh());
        $this->actingAs($this->owner);
    }

    private function quantity(Invoice $invoice): string
    {
        return $invoice->fresh('sources')->sources->reduce(fn (string $sum, $s) => InventoryQuantity::add($sum, (string) $s->quantity), '0');
    }

    private function available(SalesOrder $order): string
    {
        return app(InvoicedQuantityLedger::class)->rows($order->fresh())[$order->lines()->first()->id]['available'];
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
