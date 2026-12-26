<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Finance\Suppliers\ManageSupplierAdvanceAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinanceOutgoingPaymentAllocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Procurement\Pur07TestCase;

/** PUR-08 T06: supplier advances (P8-1..P8-4, F-1) and the duplicate-payable warning (P8-8). */
class SupplierAdvancePur08Test extends Pur07TestCase
{
    use SupplierMoneyFixturesPur08;

    /* ---------------------------------------------------------------- recording */

    public function test_an_advance_without_allocations_is_posted_and_fully_available(): void
    {
        $advance = $this->advance('5000')->fresh();

        $this->assertTrue($advance->is_advance);
        $this->assertSame('posted', $advance->status->value);
        $this->assertSame($this->supplier->id, (int) $advance->supplier_id);
        $this->assertSame('5000.0000', $this->available($advance));
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
    }

    public function test_an_advance_may_be_partly_allocated_when_it_is_recorded(): void
    {
        $obligation = $this->manual('1000');

        $advance = $this->advance('1500', [[$obligation, '600']]);

        $this->assertSame('900.0000', $this->available($advance));
        $this->assertDecimal('600.0000', $this->values($obligation)['paid']);
        $this->assertNull(FinanceOutgoingPaymentAllocation::query()->sole()->effective_date);
    }

    public function test_a_payment_that_is_not_an_advance_must_still_be_fully_allocated(): void
    {
        $obligation = $this->manual('1000');

        $this->assertRefused(fn () => $this->payment('500', [[$obligation, '400']]), 'allocations');
        $this->assertRefused(fn () => $this->payment('500'), 'allocations');
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    public function test_an_advance_requires_a_supplier(): void
    {
        $this->assertRefused(fn () => $this->advance('500', [], ['supplier_id' => null]), 'supplier_id');
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    public function test_the_allocations_of_an_advance_cannot_exceed_its_amount(): void
    {
        $obligation = $this->manual('1000');

        $this->assertRefused(fn () => $this->advance('500', [[$obligation, '500.0001']]), 'allocations');
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    /** A retried request (same idempotency key) must stay a no-op after part of the advance was allocated later. */
    public function test_replaying_an_advance_after_a_later_allocation_returns_the_same_payment_bug_probe(): void
    {
        $obligation = $this->manual('1000');
        $data = $this->paymentData('500', [], ['is_advance' => true]);
        $action = app(RecordFinanceOutgoingPaymentAction::class);
        $advance = $action->execute($this->owner, $this->organization, $data);
        $this->allocateAdvance($advance, [[$obligation, '200']]);

        // Currently refused on idempotency_key: the replay check compares the request with ALL allocations,
        // including those added after the payment.
        $replay = $action->execute($this->owner, $this->organization, $data);

        $this->assertSame($advance->id, $replay->id);
        $this->assertDatabaseCount('finance_outgoing_payments', 1);
    }

    /* ---------------------------------------------------------------- allocating later */

    public function test_a_later_allocation_takes_effect_today_and_is_audited(): void
    {
        $obligation = $this->manual('8000');
        $advance = $this->advance('5000');

        $this->allocateAdvance($advance, [[$obligation, '3000']]);

        $row = FinanceOutgoingPaymentAllocation::query()->sole();
        $this->assertSame(self::TODAY, $row->effective_date->toDateString());
        $this->assertSame($this->owner->id, (int) $row->allocated_by_user_id);
        $this->assertSame('2000.0000', $this->available($advance));
        $this->assertDecimal('5000.0000', $this->values($obligation)['remaining']);
        $this->assertDecimal('5000.0000', $advance->fresh()->amount, 'The cash movement never changes.');
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->organization->id,
            'event' => 'supplier_advance.allocated', 'actor_id' => $this->owner->id]);
    }

    public function test_the_available_amount_cannot_be_exceeded(): void
    {
        $first = $this->manual('1000');
        $second = $this->manual('1000', ['due_date' => '2027-02-15']);
        $advance = $this->advance('500');

        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$first, '500.0001']]), 'allocations');
        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$first, '300'], [$second, '200.0001']]), 'allocations');
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);

        $this->allocateAdvance($advance, [[$first, '300'], [$second, '200']]);
        $this->assertSame('0.0000', $this->available($advance));
    }

    public function test_cash_credit_and_committed_cheques_limit_what_can_be_allocated(): void
    {
        $obligation = $this->manual('1000');
        $this->pay($obligation, '300');
        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $this->approvedCredit('200'),
            [['obligation_id' => $obligation->id, 'amount' => '200']]);
        app(ManageFinancePaymentInstrumentAction::class)->create($this->owner, $obligation->fresh(), [
            'type' => 'cheque', 'external_reference' => 'CHQ-PUR08', 'amount' => '100.0000', 'issue_date' => self::TODAY,
            'maturity_date' => '2027-01-20', 'financial_account_id' => $this->account()->id,
        ]);
        $advance = $this->advance('1000');

        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$obligation, '400.0001']]), 'allocations');

        $this->allocateAdvance($advance, [[$obligation, '400']]);
        $this->assertDecimal('100.0000', $this->values($obligation)['remaining'], 'Only the cheque is left.');
        $this->assertSame('600.0000', $this->available($advance));
    }

    public function test_another_supplier_currency_or_store_is_refused(): void
    {
        $rabat = $this->createStore($this->organization, $this->owner, 'Rabat');
        $otherSupplier = $this->manual('100', ['supplier_id' => $this->supplier('MAD')->id]);
        $otherCurrency = $this->manual('100', ['currency_code' => 'EUR']);
        $otherStore = $this->manual('100', ['store_id' => $rabat->id]);
        $advance = $this->advance('500', [], ['store_id' => $this->store->id]);

        foreach ([$otherSupplier, $otherCurrency, $otherStore] as $obligation) {
            $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$obligation, '100']]), 'allocations');
        }
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
    }

    public function test_a_cancelled_obligation_is_refused(): void
    {
        $obligation = $this->manual('100');
        app(ManageFinanceObligationAction::class)->cancel($this->owner, $obligation, 'Doublon');
        $advance = $this->advance('500');

        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$obligation, '100']]), 'allocations');
    }

    public function test_an_obligation_receives_one_allocation_per_advance(): void
    {
        $recorded = $this->manual('1000');
        $later = $this->manual('1000', ['due_date' => '2027-02-15']);
        $advance = $this->advance('900', [[$recorded, '100']]);
        $this->allocateAdvance($advance, [[$later, '100']]);

        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$recorded, '50']]), 'allocations');
        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$later, '50']]), 'allocations');
        $this->assertSame('700.0000', $this->available($advance));
    }

    public function test_the_effective_date_stays_between_the_payment_date_and_today(): void
    {
        $this->on('2026-12-01');
        $obligation = $this->manual('1000');
        $this->on('2026-12-10');
        $advance = $this->advance('500');
        $this->on(self::TODAY);

        foreach (['2026-12-09', '2026-12-28', '10/12/2026'] as $date) {
            $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$obligation, '100']], $date), 'effective_date');
        }
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);

        $this->allocateAdvance($advance, [[$obligation, '100']], '2026-12-10');
        $this->assertSame('2026-12-10', FinanceOutgoingPaymentAllocation::query()->sole()->effective_date->toDateString());
    }

    public function test_an_allocation_cannot_predate_the_debt(): void
    {
        $this->on('2026-12-01');
        $advance = $this->advance('500');
        $this->on('2026-12-15');
        $manual = $this->manual('100');
        $this->on(self::TODAY);
        $invoiced = $this->obligationOf($this->approvedInvoice($this->received('10'), '10'));

        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$manual, '100']], '2026-12-14'), 'effective_date');
        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$invoiced, '100']], '2026-12-26'), 'effective_date');

        $this->allocateAdvance($advance, [[$manual, '100']], '2026-12-15');
        $this->assertSame('400.0000', $this->available($advance));
    }

    public function test_an_allocation_in_a_closed_period_is_refused(): void
    {
        $this->on('2026-11-10');
        $obligation = $this->manual('1000');
        $advance = $this->advance('500');
        $this->on(self::TODAY);
        $this->closeMonth('2026-11');

        $this->assertRefused(fn () => $this->allocateAdvance($advance, [[$obligation, '100']], '2026-11-20'), 'effective_date');
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);

        $this->allocateAdvance($advance, [[$obligation, '100']], '2026-12-10');
        $this->assertSame('400.0000', $this->available($advance));
    }

    public function test_only_a_posted_advance_can_be_allocated(): void
    {
        $paid = $this->manual('100');
        $open = $this->manual('100', ['due_date' => '2027-02-15']);
        $ordinary = $this->payment('100', [[$paid, '100']]);
        $reversed = $this->advance('100');
        $this->reversePayment($reversed);

        $this->assertRefused(fn () => $this->allocateAdvance($ordinary, [[$open, '50']]), 'payment');
        $this->assertRefused(fn () => $this->allocateAdvance($reversed, [[$open, '50']]), 'payment');
        $this->assertDecimal('100.0000', $this->values($open)['remaining']);
    }

    public function test_the_permission_is_required(): void
    {
        $obligation = $this->manual('100');
        $advance = $this->advance('100');
        $member = User::factory()->create();
        $this->addOrganizationMember($this->organization, $member, ['finance.monthly_situation.manage']);
        $this->activate($member, $this->organization, $this->store);

        $this->assertForbidden(fn () => app(ManageSupplierAdvanceAction::class)->allocate($member, $advance->fresh(),
            [['obligation_id' => $obligation->id, 'amount' => '50']]));
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
    }

    public function test_another_organizations_advance_or_obligation_is_out_of_reach(): void
    {
        $mine = $this->manual('100');
        $myAdvance = $this->advance('100');
        $me = [$this->owner, $this->organization, $this->store, $this->supplier];

        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner, 'Autre');
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = $this->supplier('MAD');
        $theirs = $this->manual('100');
        $theirAdvance = $this->advance('100');
        [$this->owner, $this->organization, $this->store, $this->supplier] = $me;

        $this->assertForbidden(fn () => $this->allocateAdvance($theirAdvance, [[$mine, '50']]));
        $this->assertRefused(fn () => $this->allocateAdvance($myAdvance, [[$theirs, '50']]), 'allocations');
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
    }

    public function test_four_decimals_are_kept_exactly(): void
    {
        $obligation = $this->manual('100.0003');
        $advance = $this->advance('100.0002');

        $this->allocateAdvance($advance, [[$obligation, '100.0001']]);

        $this->assertSame('0.0001', $this->available($advance));
        $this->assertDecimal('0.0002', $this->values($obligation)['remaining']);
    }

    /* ---------------------------------------------------------------- de-allocating and reversing */

    public function test_a_deallocation_returns_the_amount_to_the_advance_and_is_audited(): void
    {
        $obligation = $this->manual('1000');
        $advance = $this->advance('500');
        $this->allocateAdvance($advance, [[$obligation, '300']]);

        app(ManageSupplierAdvanceAction::class)->deallocate($this->owner, FinanceOutgoingPaymentAllocation::query()->sole(), 'Mauvaise échéance');

        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
        $this->assertSame('500.0000', $this->available($advance));
        $this->assertDecimal('1000.0000', $this->values($obligation)['remaining']);
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->organization->id,
            'event' => 'supplier_advance.deallocated', 'actor_id' => $this->owner->id]);

        // The obligation can then receive the new total.
        $this->allocateAdvance($advance, [[$obligation, '500']]);
        $this->assertSame('0.0000', $this->available($advance));
    }

    public function test_an_allocation_recorded_with_the_payment_cannot_be_removed(): void
    {
        $obligation = $this->manual('1000');
        $this->advance('500', [[$obligation, '300']]);

        $this->assertRefused(fn () => $this->deallocate('Erreur'), 'allocation');
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 1);
    }

    public function test_a_deallocation_needs_a_reason_and_an_open_period(): void
    {
        $obligation = $this->manual('1000');
        $this->allocateAdvance($this->advance('500'), [[$obligation, '300']]);

        $this->assertRefused(fn () => $this->deallocate('  '), 'reason');

        $this->closeMonth('2026-12');
        $this->assertRefused(fn () => $this->deallocate('Erreur'), 'allocation');
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 1);
    }

    public function test_reversing_an_advance_stops_every_allocation_from_counting(): void
    {
        $recorded = $this->manual('1000');
        $later = $this->manual('1000', ['due_date' => '2027-02-15']);
        $advance = $this->advance('900', [[$recorded, '100']]);
        $this->allocateAdvance($advance, [[$later, '200']]);

        $this->reversePayment($advance);

        foreach ([$recorded, $later] as $obligation) {
            $this->assertDecimal('0.0000', $this->values($obligation)['paid']);
            $this->assertDecimal('1000.0000', $this->values($obligation)['remaining']);
        }
        $this->assertNull($this->available($advance), 'A reversed payment has no advance left.');
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 2);
        $this->assertRefused(fn () => $this->deallocate('Erreur', $later), 'payment');
    }

    /* ---------------------------------------------------------------- F-1 */

    public function test_planned_equals_paid_plus_credited_plus_remaining_and_no_payment_is_over_allocated(): void
    {
        // Manual payable first: this test does not depend on the duplicate warning.
        $manual = $this->manual('500');
        $invoiced = $this->obligationOf($this->approvedInvoice($this->received('10'), '10'));
        $this->pay($invoiced, '200');
        $advance = $this->advance('400', [[$invoiced, '100']]);
        $this->allocateAdvance($advance, [[$manual, '150']]);
        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $this->approvedCredit('240'),
            [['obligation_id' => $invoiced->id, 'amount' => '240']]);

        $expected = [[$invoiced, '1200.0000', '300.0000', '240.0000', '660.0000'], [$manual, '500.0000', '150.0000', '0.0000', '350.0000']];
        foreach ($expected as [$obligation, $planned, $paid, $credited, $remaining]) {
            $values = $this->values($obligation);
            $this->assertSame([$planned, $paid, $credited, $remaining], [$values['planned'], $values['paid'], $values['credited'], $values['remaining']]);
            $this->assertDecimal($planned, $this->sum([$values['paid'], $values['credited'], $values['remaining']]));
        }
        foreach (FinanceOutgoingPayment::query()->with('allocations')->get() as $payment) {
            $allocated = $this->sum($payment->allocations->pluck('amount'));
            $amount = $this->decimal($payment->amount);
            $payment->is_advance
                ? $this->assertSame('150.0000', $this->sum([$amount, '-'.$allocated]))
                : $this->assertSame($amount, $allocated);
        }
    }

    /* ---------------------------------------------------------------- duplicate payable warning (P8-8) */

    public function test_the_same_amount_in_the_same_month_as_an_invoice_warns(): void
    {
        $invoiced = $this->invoiced();
        $month = $invoiced->due_date->format('Y-m');

        foreach (['1200', '1200.0100', '1199.9900'] as $amount) {
            $this->assertRefused(fn () => $this->manual($amount, ['due_date' => $month.'-05']), 'duplicate_warning');
        }
        $this->assertDatabaseCount('finance_obligations', 1);

        $this->manual('1200.0101', ['due_date' => $month.'-05']);
        $this->assertDatabaseCount('finance_obligations', 2);
    }

    public function test_the_invoice_number_as_reference_warns_whatever_the_amount_and_month(): void
    {
        $this->invoiced();
        $invoice = DB::table('supplier_invoices')->where('organization_id', $this->organization->id)->sole();

        foreach ([$invoice->invoice_number, Str::lower($invoice->internal_number)] as $reference) {
            $this->assertRefused(fn () => $this->manual('5', ['due_date' => '2027-05-10', 'reference' => $reference]), 'duplicate_warning');
        }
        $this->assertDatabaseCount('finance_obligations', 1);
    }

    public function test_a_confirmed_duplicate_is_recorded(): void
    {
        $invoiced = $this->invoiced();

        $this->manual('1200', ['due_date' => $invoiced->due_date->toDateString(), 'confirm_duplicate' => true]);

        $this->assertDatabaseCount('finance_obligations', 2);
    }

    public function test_a_different_month_supplier_currency_or_no_supplier_passes(): void
    {
        $invoiced = $this->invoiced();
        $due = $invoiced->due_date->toDateString();

        $this->manual('75', ['due_date' => $invoiced->due_date->copy()->addMonthNoOverflow()->toDateString()]);
        $this->manual('1200', ['due_date' => $invoiced->due_date->copy()->addMonthsNoOverflow(2)->toDateString()]);
        $this->manual('1200', ['due_date' => $due, 'supplier_id' => $this->supplier('MAD')->id]);
        $this->manual('1200', ['due_date' => $due, 'currency_code' => 'EUR']);
        $this->manual('1200', ['due_date' => $due, 'category' => 'rent', 'supplier_id' => null, 'beneficiary_name' => 'Bailleur']);

        $this->assertDatabaseCount('finance_obligations', 6);
    }

    /* ---------------------------------------------------------------- helpers */

    /** A 1 200 MAD payable of an approved supplier invoice. */
    private function invoiced(): FinanceObligation
    {
        return $this->obligationOf($this->approvedInvoice($this->received('10'), '10'));
    }

    private function deallocate(string $reason, ?FinanceObligation $obligation = null): void
    {
        $allocation = FinanceOutgoingPaymentAllocation::query()
            ->when($obligation, fn ($query) => $query->where('obligation_id', $obligation->id))->sole();
        app(ManageSupplierAdvanceAction::class)->deallocate($this->owner, $allocation, $reason);
    }

    private function closeMonth(string $month): void
    {
        DB::table('finance_month_reviews')->insert([
            'organization_id' => $this->organization->id, 'period' => $month.'-01', 'status' => 'closed',
            'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertForbidden(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected a 403 refusal.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
