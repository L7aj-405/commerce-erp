<?php

namespace Tests\Feature\Uat;

use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Support\InventoryQuantity;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-01 final correction.
 *  1. A consolidated draft is judged on EVERY source order's own invoicing condition (30 % deposit here), on the invoice
 *     page as in IssueInvoiceAction, and the failing order is named; it does not matter which order is the primary one.
 *  2. A partly invoiced delivery note stays selectable while something is still invoiceable through it, shows delivered /
 *     already invoiced / remaining, and brings exactly that remainder; a note with nothing left is no longer offered.
 */
class UatConsolidatedInvoiceEligibilityTest extends CommercialFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $this->actingAs($this->owner);
    }

    private function companyDeposit(): void
    {
        $this->put('/settings/commercial-policies/invoicing', ['company' => 'after_deposit', 'deposit_percent' => '30', 'reason' => 'UAT-01 acompte 30 %'])
            ->assertSessionHasNoErrors();
    }

    /** Two 10 000 MAD orders, 2 units delivered on one note each, paid $paidA / $paidB, one consolidated draft. */
    private function consolidatedDraft(string $paidA, string $paidB): array
    {
        $a = $this->order('10');
        $b = $this->order('10');
        $this->receipt($paidA, [[$a, $paidA]]);
        $this->receipt($paidB, [[$b, $paidB]]);
        $this->actingAs($this->owner);
        $this->ship($a, '2');
        $this->ship($b, '2');
        $draft = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($a, '2')->id, $this->deliveryNote($b, '2')->id]], issue: false);
        $this->assertSame([Invoice::SCOPE_CONSOLIDATED, 'draft'], [$draft->scope, $draft->status->value]);
        $this->actingAs($this->owner);

        return [$a, $b, $draft];
    }

    private function assertBlockedBy(Invoice $draft, SalesOrder $failing): void
    {
        $this->get("/invoices/{$draft->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->has('issuePolicyRefusals', 1)
            ->where('issuePolicyRefusals.0.order_id', $failing->id)
            ->where('issuePolicyRefusals.0.order_number', $failing->order_number)
            ->where('issuePolicyRefusals.0.refusal.code', 'after_deposit')
            ->where('issuePolicyRefusals.0.refusal.required', '3000.00')
            ->where('issuePolicyRefusals.0.refusal.paid', '2000.00')
            ->where('issuePolicyRefusal.code', 'after_deposit')
            ->where('issuePolicyBlock', fn ($text) => str_starts_with((string) $text, "Commande {$failing->order_number} : ")));

        $this->post("/invoices/{$draft->id}/issue")->assertSessionHasErrors('invoice');
        $this->assertStringStartsWith("Commande {$failing->order_number} : Un acompte minimum de 30.00 %", session('errors')->first('invoice'));
        $this->assertSame('draft', $draft->fresh()->status->value, 'the consolidated invoice stays blocked');
    }

    public function test_consolidated_draft_is_blocked_when_the_second_order_misses_its_deposit(): void
    {
        $this->companyDeposit();
        [, $b, $draft] = $this->consolidatedDraft('3000', '2000');
        $this->assertBlockedBy($draft, $b);
    }

    public function test_consolidated_draft_is_blocked_when_the_first_order_misses_its_deposit(): void
    {
        $this->companyDeposit();
        [$a, $b, $draft] = $this->consolidatedDraft('2000', '3000');
        $this->assertSame($a->id, $draft->sales_order_id, 'the failing order is the primary one here');
        $this->assertBlockedBy($draft, $a);
        $this->assertNotSame($a->id, $b->id);
    }

    public function test_consolidated_invoice_is_issued_when_every_order_meets_its_policy(): void
    {
        $this->companyDeposit();
        [, , $draft] = $this->consolidatedDraft('3000', '3000');

        $this->get("/invoices/{$draft->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('issuePolicyRefusals', [])->where('issuePolicyRefusal', null)->where('issuePolicyBlock', null));
        $this->post("/invoices/{$draft->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame('issued', $draft->fresh()->status->value);
        $this->assertSame('4000.0000', (string) $draft->fresh()->total_incl_tax);
    }

    public function test_the_consolidated_page_names_the_order_that_would_block_issuance(): void
    {
        $this->companyDeposit();
        $a = $this->order('10');
        $b = $this->order('10');
        $this->receipt('3000', [[$a, '3000']]);
        $this->actingAs($this->owner);
        $this->ship($a, '2');
        $this->ship($b, '2');
        $this->deliveryNote($a, '2');
        $this->deliveryNote($b, '2');

        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertOk()->assertInertia(fn ($page) => $page
            ->has('notes', 2)
            ->where('notes.0.order_id', $a->id)->where('notes.0.policy_refusal', null)
            ->where('notes.1.order_id', $b->id)->where('notes.1.policy_refusal.code', 'after_deposit')->where('notes.1.policy_refusal.paid', '0.00'));
    }

    public function test_partly_invoiced_note_stays_selectable_with_its_real_remainder_then_disappears(): void
    {
        $order = $this->order('10');
        $line = $order->lines()->first();
        $this->ship($order, '6');
        $note = $this->deliveryNote($order, '6');
        // 3 of the 6 delivered units invoiced by quantity, without the note.
        $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '3']]], issue: false);
        $this->actingAs($this->owner);

        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertOk()->assertInertia(fn ($page) => $page
            ->has('notes', 1)->where('notes.0.id', $note->id)
            ->where('notes.0.delivered', '6.0000')->where('notes.0.invoiced', '0.0000')
            ->where('notes.0.unavailable', '3.0000')->where('notes.0.remaining', '3.0000'));
        $this->get("/sales/orders/{$order->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where("documents.deliveryNoteInvoicing.{$note->id}.remaining", '3.0000'));

        // Selecting it invoices exactly the 3 units still invoiceable (it used to be refused as 6 > 3).
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$note->id]], issue: false);
        $this->assertSame('3.0000', (string) $invoice->sources->sole()->quantity);
        $this->assertSame($note->lines->sole()->id, $invoice->sources->sole()->delivery_note_line_id);
        $this->assertSame('3000.0000', (string) $invoice->total_incl_tax);
        $this->assertSame('0.0000', app(InvoicedQuantityLedger::class)->rows($order->fresh())[$line->id]['available']);
        $this->actingAs($this->owner);

        // Nothing left: no longer offered anywhere, and the server refuses it.
        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertInertia(fn ($page) => $page->has('notes', 0));
        $this->get("/delivery-notes/{$note->id}")->assertInertia(fn ($page) => $page->where('invoicing.open', false)->where('invoicing.remaining', '0.0000'));
        $this->assertRefused(fn () => $this->sourcedInvoice(['delivery_note_ids' => [$note->id]], issue: false));
    }

    public function test_notes_sharing_an_order_line_never_invoice_more_than_it_has_left(): void
    {
        $order = $this->order('10');
        $line = $order->lines()->first();
        $this->ship($order, '4');
        $first = $this->deliveryNote($order, '4');
        $this->ship($order, '4');
        $second = $this->deliveryNote($order, '4');
        // 5 of the 8 delivered units invoiced by quantity: 3 are left for the two notes together.
        $this->sourcedInvoice(['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '5']]], issue: false);
        $this->actingAs($this->owner);

        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertInertia(fn ($page) => $page
            ->has('notes', 2)->where('notes.0.remaining', '3.0000')->where('notes.1.remaining', '3.0000'));

        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$first->id, $second->id]], issue: false);
        $this->assertSame('3.0000', $invoice->sources->reduce(fn (string $sum, $s) => InventoryQuantity::add($sum, (string) $s->quantity), '0'));
        $this->assertSame('3000.0000', (string) $invoice->total_incl_tax);
        $this->assertSame([$first->lines->sole()->id], $invoice->sources->pluck('delivery_note_line_id')->all(), 'the earlier note is invoiced first');
        $this->assertSame('0.0000', app(InvoicedQuantityLedger::class)->rows($order->fresh())[$line->id]['available']);
        $this->actingAs($this->owner);
        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertInertia(fn ($page) => $page->has('notes', 0));
    }

    public function test_a_fully_invoiced_note_is_never_offered_and_never_invoiced_twice(): void
    {
        $order = $this->order('10');
        $this->ship($order, '4');
        $note = $this->deliveryNote($order, '4');
        $this->sourcedInvoice(['delivery_note_ids' => [$note->id]]);
        $this->actingAs($this->owner);

        $this->get("/customers/{$this->customer->id}/consolidated-invoice")->assertInertia(fn ($page) => $page->has('notes', 0));
        $this->assertRefused(fn () => $this->sourcedInvoice(['delivery_note_ids' => [$note->id]], issue: false));
        $this->assertSame(1, Invoice::query()->where('sales_order_id', $order->id)->count());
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
