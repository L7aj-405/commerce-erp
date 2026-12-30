<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Enums\InventoryMovementType;
use App\Models\PurchaseOrder;
use App\Models\SupplierReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** PUR-07 T03: supplier credit notes through the draft and decide actions (P7-3, P7-6, P7-7, D-C2). */
class SupplierCreditNotePur07Test extends Pur07TestCase
{
    /* ---------------------------------------------------------------- draft */

    public function test_a_return_line_needs_a_shipped_credit_return_of_the_same_supplier_within_the_open_quantity(): void
    {
        $po = $this->received('10');
        $draftReturn = $this->draftReturn($po, [$this->returnLine($po, '2')]);
        $this->assertRefused(fn () => $this->draftNote([$this->creditLine($draftReturn, '1')]), 'lines.0.supplier_return_line_id');

        $replacement = $this->shippedReturn($po, '1', 'replacement');
        $this->assertRefused(fn () => $this->draftNote([$this->creditLine($replacement, '1')]), 'lines.0.supplier_return_line_id');

        $shipped = $this->ship($draftReturn);
        $otherSupplier = $this->supplier('MAD');
        $this->assertRefused(fn () => $this->draftNote([$this->creditLine($shipped, '1')], ['supplier_id' => $otherSupplier->id]),
            'lines.0.supplier_return_line_id');
        $this->assertRefused(fn () => $this->draftNote([$this->creditLine($shipped, '3')]), 'lines.0.quantity');

        $note = $this->draftNote([$this->creditLine($shipped, '2')], ['supplier_return_id' => $shipped->id]);
        $this->assertSame('draft', $note->status->value);
        $this->assertStringStartsWith('AVF-', $note->internal_number);
        $this->assertDecimal('240.0000', $note->total_ttc);
        $this->assertDecimal('0.0000', $shipped->lines()->sole()->credited_quantity, 'A draft credits nothing.');
    }

    public function test_a_price_line_must_be_an_order_line_of_the_supplier_in_the_note_currency(): void
    {
        $po = $this->received('10');
        $this->approvedInvoice($po, '10');
        $otherSupplier = $this->supplier('MAD');

        $this->assertRefused(fn () => $this->draftNote([$this->priceLine($po, '1', '5')], ['supplier_id' => $otherSupplier->id]),
            'lines.0.purchase_order_line_id');
        $this->assertRefused(fn () => $this->draftNote([$this->priceLine($po, '1', '5')], ['currency_code' => 'EUR', 'exchange_rate' => '10']),
            'lines.0.purchase_order_line_id');
    }

    public function test_the_supplier_number_is_unique_per_supplier_and_year(): void
    {
        $this->draftNote([$this->otherLine('50')], ['credit_note_number' => 'AV/2026-7']);

        $this->assertRefused(fn () => $this->draftNote([$this->otherLine('60')], ['credit_note_number' => 'av 2026 7']), 'credit_note_number');
        $this->draftNote([$this->otherLine('60')], ['credit_note_number' => 'AV/2026-7', 'supplier_id' => $this->supplier('MAD')->id]);
        $this->assertDatabaseCount('supplier_credit_notes', 2);
    }

    /** Supplier invoices free their number when voided (credit notes mirror them). Written from a code reading. */
    public function test_a_voided_note_frees_its_supplier_number(): void
    {
        $note = $this->draftNote([$this->otherLine('50')], ['credit_note_number' => 'AV-77']);
        $this->voidNote($note);

        $again = $this->draftNote([$this->otherLine('50')], ['credit_note_number' => 'AV-77']);

        $this->assertSame('draft', $again->status->value);
    }

    /* ---------------------------------------------------------------- approval */

    public function test_the_person_who_entered_the_note_cannot_approve_it_when_a_distinct_approver_is_required(): void
    {
        $note = $this->draftNote([$this->otherLine('50')]);
        config(['supplier_invoices.require_distinct_approver' => true]);

        $this->assertRefused(fn () => $this->approveNote($note), 'credit_note');
        $this->assertSame('draft', $note->fresh()->status->value);

        $approver = User::factory()->create();
        $this->addOrganizationMember($this->organization, $approver, ['supplier_credit_notes.approve'], roleName: 'Contrôleur '.Str::random(5));
        $this->addStoreMember($this->store, $approver);
        $this->activate($approver, $this->organization, $this->store);
        $this->approveNote($note, $approver);

        $this->assertSame('approved', $note->fresh()->status->value);
        $this->assertSame((int) $approver->id, (int) $note->fresh()->approved_by_user_id);
    }

    public function test_a_foreign_currency_note_needs_its_exchange_rate_to_be_approved(): void
    {
        $note = $this->draftNote([$this->otherLine('50')], ['currency_code' => 'EUR']);

        $this->assertRefused(fn () => $this->approveNote($note), 'exchange_rate');
        $this->assertSame('draft', $note->fresh()->status->value);
    }

    public function test_approval_raises_the_credited_quantity_and_values_nothing_for_return_lines(): void
    {
        $po = $this->received('10');
        $return = $this->shippedReturn($po, '2');
        $entries = $this->entries()->count();

        $this->approveNote($this->draftNote([$this->creditLine($return, '2')]));

        $this->assertDecimal('2.0000', $return->lines()->sole()->credited_quantity);
        $this->assertCount($entries, $this->entries());
        $this->assertValuationInvariants();
    }

    public function test_a_second_note_over_the_open_quantity_is_refused_at_approval(): void
    {
        $po = $this->received('10');
        $return = $this->shippedReturn($po, '2');
        $first = $this->draftNote([$this->creditLine($return, '2')]);
        $second = $this->draftNote([$this->creditLine($return, '1')]);
        $this->approveNote($first);

        $this->assertRefused(fn () => $this->approveNote($second), 'credit_note');

        $this->assertSame('draft', $second->fresh()->status->value);
        $this->assertDecimal('2.0000', $return->lines()->sole()->credited_quantity);
    }

    /* ---------------------------------------------------------------- price lines */

    public function test_a_price_credit_lowers_the_value_of_stock_still_held(): void
    {
        $po = $this->invoicedOrder();

        $this->approveNote($this->draftNote([$this->priceLine($po, '10', '5')]));

        $entry = $this->entries()->last();
        $this->assertSame('credit_adjustment', $entry->entry_type);
        $this->assertDecimal('-50.0000', $entry->value_delta);
        $this->assertDecimal('0.0000', $entry->expense_amount);
        $this->assertState('10.0000', '0.0000', '950.0000');
        $this->assertValuationInvariants();
    }

    public function test_a_price_credit_on_consumed_stock_is_entirely_an_expense(): void
    {
        $po = $this->invoicedOrder();
        $this->adjust(InventoryMovementType::AdjustmentOut, '10');

        $this->approveNote($this->draftNote([$this->priceLine($po, '10', '5')]));

        $entry = $this->entries()->last();
        $this->assertDecimal('0.0000', $entry->value_delta);
        $this->assertDecimal('-50.0000', $entry->expense_amount);
        $this->assertState('0.0000', '0.0000', '0.0000');
        $this->assertValuationInvariants();
    }

    public function test_a_price_credit_is_split_by_coverage(): void
    {
        $po = $this->invoicedOrder();
        $this->adjust(InventoryMovementType::AdjustmentOut, '5');

        $this->approveNote($this->draftNote([$this->priceLine($po, '10', '5')]));

        $entry = $this->entries()->last();
        $this->assertDecimal('-25.0000', $entry->value_delta);
        $this->assertDecimal('-25.0000', $entry->expense_amount);
        $this->assertState('5.0000', '0.0000', '475.0000');
        $this->assertValuationInvariants();
    }

    /** P7-3: a price line is a rebate on a PO line of an APPROVED invoice. Written from a code reading (no such check). */
    public function test_a_price_credit_without_an_approved_invoice_on_the_line_is_refused(): void
    {
        $po = $this->received('10');

        try {
            $this->approveNote($this->draftNote([$this->priceLine($po, '10', '5')]));
            $this->fail('A rebate on a line that was never invoiced must be refused.');
        } catch (ValidationException) {
            $this->assertState('10.0000', '0.0000', '1000.0000');
        }
    }

    /* ---------------------------------------------------------------- void */

    public function test_voiding_restores_the_credited_quantity_and_compensates_the_price_adjustments(): void
    {
        $po = $this->invoicedOrder();
        $return = $this->shippedReturn($po, '2');
        $note = $this->approveNote($this->draftNote([$this->creditLine($return, '2'), $this->priceLine($po, '8', '5')]));

        $this->voidNote($note);

        $this->assertSame('void', $note->fresh()->status->value);
        $this->assertDecimal('0.0000', $return->lines()->sole()->credited_quantity);
        $adjustments = $this->entries()->whereIn('entry_type', ['credit_adjustment', 'credit_adjustment_reversal']);
        $this->assertSame(['credit_adjustment', 'credit_adjustment_reversal'], $adjustments->pluck('entry_type')->values()->all());
        $this->assertDecimal('0.0000', $this->sum($adjustments->pluck('value_delta')));
        $this->assertDecimal('0.0000', $this->sum($adjustments->pluck('expense_amount')));
        $this->assertState('8.0000', '0.0000', '800.0000');
        $this->assertValuationInvariants();
        $this->assertRefused(fn () => $this->voidNote($note), 'credit_note');
    }

    public function test_void_is_refused_while_an_allocation_is_active(): void
    {
        $po = $this->received('10');
        $obligation = $this->obligationOf($this->approvedInvoice($po, '10'));
        $note = $this->approvedCredit('100');
        $allocator = app(AllocateSupplierCreditAction::class);
        $allocation = $allocator->allocate($this->owner, $note, [['obligation_id' => $obligation->id, 'amount' => '100']])[0];

        $this->assertRefused(fn () => $this->voidNote($note), 'credit_note');
        $this->assertSame('approved', $note->fresh()->status->value);

        $allocator->reverse($this->owner, $allocation, 'Erreur');
        $this->voidNote($note);
        $this->assertSame('void', $note->fresh()->status->value);
    }

    public function test_nothing_is_written_for_an_approved_note_that_is_approved_again(): void
    {
        $note = $this->approvedCredit('50');

        $this->assertRefused(fn () => $this->approveNote($note), 'credit_note');
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'supplier_credit_note.approved')->count());
    }

    /** Invoices and orders share one currency; a return line of a MAD order must not be credited in EUR. From a code reading. */
    public function test_a_return_line_cannot_be_credited_in_another_currency_than_its_order(): void
    {
        $po = $this->received('10');
        $return = $this->shippedReturn($po, '2');

        $this->assertRefused(fn () => $this->draftNote([$this->creditLine($return, '2')], ['currency_code' => 'EUR', 'exchange_rate' => '10']),
            'lines.0.supplier_return_line_id');
    }

    /* ---------------------------------------------------------------- helpers */

    private function invoicedOrder(): PurchaseOrder
    {
        $po = $this->received('10');
        $this->approvedInvoice($po, '10');
        $this->assertState('10.0000', '0.0000', '1000.0000');

        return $po;
    }

    /** @return array<string, mixed> */
    private function creditLine(SupplierReturn $return, string $quantity): array
    {
        return ['kind' => 'return', 'supplier_return_line_id' => $return->lines()->sole()->id, 'quantity' => $quantity,
            'unit_price_ht' => '100', 'tax_rate_percent' => '20'];
    }

    /** @return array<string, mixed> */
    private function priceLine(PurchaseOrder $po, string $quantity, string $rebate): array
    {
        return ['kind' => 'price', 'purchase_order_line_id' => $po->lines->sole()->id, 'description' => 'Remise sur prix',
            'quantity' => $quantity, 'unit_price_ht' => $rebate, 'tax_rate_percent' => '20'];
    }
}
