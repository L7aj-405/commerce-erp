<?php

namespace Tests\Feature\Procurement;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\SupplierInvoices\VoidSupplierInvoiceAction;
use App\Models\FinanceObligation;
use App\Models\SupplierCreditAllocation;
use App\Models\SupplierCreditNote;
use Illuminate\Support\Facades\DB;

/** PUR-07 T04: allocation of approved supplier credits to payables (P7-4, P7-5, R-3, R-5). */
class SupplierCreditAllocationPur07Test extends Pur07TestCase
{
    public function test_an_allocation_reduces_the_remaining_amount(): void
    {
        $obligation = $this->invoiceObligation();
        $this->assertDecimal('1200.0000', $this->values($obligation)['remaining']);

        $this->allocate($this->approvedCredit('240'), $obligation, '240');

        $values = $this->values($obligation);
        $this->assertDecimal('960.0000', $values['remaining']);
        $this->assertDecimal('240.0000', $values['credited']);
        $this->assertDecimal('0.0000', $values['paid'], 'A credit is not cash.');
        $this->assertSame('partial', $values['status']);
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    public function test_a_fully_covered_obligation_is_paid(): void
    {
        $obligation = $this->invoiceObligation();

        $this->allocate($this->approvedCredit('1200'), $obligation, '1200');

        $values = $this->values($obligation);
        $this->assertDecimal('0.0000', $values['remaining']);
        $this->assertSame('paid', $values['status']);
    }

    public function test_another_supplier_or_currency_is_refused(): void
    {
        $obligation = $this->invoiceObligation();
        $foreignSupplier = $this->approveNote($this->draftNote([$this->otherLine('100')], ['supplier_id' => $this->supplier('MAD')->id]));
        $foreignCurrency = $this->approveNote($this->draftNote([$this->otherLine('100')], ['currency_code' => 'EUR', 'exchange_rate' => '10']));

        $this->assertRefused(fn () => $this->allocate($foreignSupplier, $obligation, '100'), 'allocations');
        $this->assertRefused(fn () => $this->allocate($foreignCurrency, $obligation, '100'), 'allocations');
        $this->assertDatabaseCount('supplier_credit_allocations', 0);
    }

    public function test_a_cancelled_obligation_is_refused(): void
    {
        $po = $this->received('10');
        $invoice = $this->approvedInvoice($po, '10');
        $obligation = $this->obligationOf($invoice);
        app(VoidSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), ['reason_code' => 'wrong_data_entry', 'reason' => 'Erreur']);

        $this->assertRefused(fn () => $this->allocate($this->approvedCredit('100'), $obligation, '100'), 'allocations');
    }

    public function test_an_allocation_cannot_exceed_what_is_left_after_a_cash_payment(): void
    {
        $obligation = $this->invoiceObligation();
        $this->pay($obligation, '1000');
        $note = $this->approvedCredit('240');

        $this->assertRefused(fn () => $this->allocate($note, $obligation, '240'), 'allocations');

        $this->allocate($note, $obligation, '200');
        $this->assertDecimal('0.0000', $this->values($obligation)['remaining']);
    }

    public function test_allocations_cannot_exceed_the_credit(): void
    {
        $first = $this->invoiceObligation();
        $second = $this->invoiceObligation();
        $note = $this->approvedCredit('300');
        $this->allocate($note, $first, '200');

        $this->assertRefused(fn () => $this->allocate($note, $second, '100.0001'), 'allocations');

        $this->allocate($note, $second, '100');
        $this->assertDecimal('300.0000', $this->sum(DB::table('supplier_credit_allocations')->whereNull('reversed_at')->pluck('amount')));
    }

    public function test_a_draft_or_void_note_cannot_be_allocated(): void
    {
        $obligation = $this->invoiceObligation();
        $draft = $this->draftNote([$this->otherLine('100')]);
        $void = $this->approvedCredit('100');
        $this->voidNote($void);

        $this->assertRefused(fn () => $this->allocate($draft, $obligation, '100'), 'credit_note');
        $this->assertRefused(fn () => $this->allocate($void, $obligation, '100'), 'credit_note');
        $this->assertDatabaseCount('supplier_credit_allocations', 0);
    }

    public function test_reversing_an_allocation_restores_the_remaining_amount_once(): void
    {
        $obligation = $this->invoiceObligation();
        $allocation = $this->allocate($this->approvedCredit('240'), $obligation, '240');
        $allocator = app(AllocateSupplierCreditAction::class);

        $allocator->reverse($this->owner, $allocation, 'Mauvaise échéance');

        $this->assertDecimal('1200.0000', $this->values($obligation)['remaining']);
        $this->assertDatabaseCount('supplier_credit_allocations', 1);
        $this->assertRefused(fn () => $allocator->reverse($this->owner, $allocation->fresh(), 'Encore'), 'allocation');
    }

    public function test_an_invoice_with_an_allocated_credit_cannot_be_voided(): void
    {
        $po = $this->received('10');
        $invoice = $this->approvedInvoice($po, '10');
        $this->allocate($this->approvedCredit('100'), $this->obligationOf($invoice), '100');

        $this->assertRefused(fn () => app(VoidSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(),
            ['reason_code' => 'wrong_data_entry', 'reason' => 'Erreur']), 'invoice');
    }

    /** A credit settles like a payment. Written from a code reading: cancel() and update() only look at cash. */
    public function test_a_manual_obligation_with_an_allocated_credit_cannot_be_cancelled_or_shrunk_below_it(): void
    {
        $data = ['store_id' => $this->store->id, 'category' => 'supplier', 'label' => 'Facture manuelle', 'supplier_id' => $this->supplier->id,
            'beneficiary_name' => null, 'reference' => null, 'due_date' => '2027-01-10', 'planned_amount' => '500', 'currency_code' => 'MAD',
            'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null];
        $manage = app(ManageFinanceObligationAction::class);
        $obligation = $manage->create($this->owner, $this->organization, $data);
        $this->allocate($this->approvedCredit('300'), $obligation, '300');

        $this->assertRefused(fn () => $manage->update($this->owner, $obligation->fresh(), ['planned_amount' => '200'] + $data), 'planned_amount');
        $this->assertRefused(fn () => $manage->cancel($this->owner, $obligation->fresh(), 'Doublon'), 'obligation');
    }

    public function test_the_payables_identity_holds(): void
    {
        $first = $this->invoiceObligation();
        $second = $this->invoiceObligation();
        $note = $this->approvedCredit('500');
        $this->pay($first, '700');
        $this->allocate($note, $first, '200');
        $reversed = $this->allocate($note, $second, '100');
        app(AllocateSupplierCreditAction::class)->reverse($this->owner, $reversed, 'Erreur');
        $this->allocate($note, $second, '50');

        $invoices = $this->sum(DB::table('supplier_invoices')->where('status', 'approved')->pluck('total_ttc'));
        $cash = $this->sum(DB::table('finance_outgoing_payment_allocations as a')->join('finance_outgoing_payments as p', 'p.id', '=', 'a.outgoing_payment_id')
            ->where('p.status', 'posted')->pluck('a.amount'));
        $credit = $this->sum(DB::table('supplier_credit_allocations')->whereNull('reversed_at')->pluck('amount'));
        $remaining = $this->sum([$this->values($first)['remaining'], $this->values($second)['remaining']]);

        $this->assertDecimal('2400.0000', $invoices);
        $this->assertDecimal('700.0000', $cash);
        $this->assertDecimal('250.0000', $credit);
        $this->assertDecimal('1450.0000', $remaining, 'invoices - cash - credit');
        $this->assertDecimal('250.0000', $this->sum([(string) $note->total_ttc, '-'.$credit]), 'unallocated credit');
    }

    private function invoiceObligation(): FinanceObligation
    {
        $po = $this->received('10');

        return $this->obligationOf($this->approvedInvoice($po, '10'));
    }

    private function allocate(SupplierCreditNote $note, FinanceObligation $obligation, string $amount): SupplierCreditAllocation
    {
        return app(AllocateSupplierCreditAction::class)->allocate($this->owner, $note->fresh(), [['obligation_id' => $obligation->id, 'amount' => $amount]])[0];
    }
}
