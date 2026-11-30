<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Actions\Finance\ManageFinanceMonthReviewAction;
use App\Models\Payment;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Str;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-UAT group D: payments, advances, instruments and settlement guards. */
class SalesLifecycleSettlementTest extends SalesLifecycleUatTestCase
{
    public function test_d01_installments_with_mixed_methods_settle_the_order_once_per_ledger_entry(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '4800.0000');
        $this->assertSame($this->expected('4800'), $this->snapshot($order));
        $this->assertSame('partially_paid', $order->fresh()->payment_status->value);
        $this->pay($order, '3000.0000', $this->bank, 'bank_transfer');
        $this->assertIssuanceRefused($this->draft($order));
        $this->pay($order, '4200.0000', $this->bank, 'card');

        $this->assertSame($this->expected('12000', overrides: ['cash' => '4800.0000', 'bank' => '7200.0000']), $this->snapshot($order));
        $this->assertSame(3, Payment::query()->count());
        $this->assertSame('paid', $order->fresh()->payment_status->value);
        $this->issue($order->invoices()->sole());
    }

    public function test_d03_d05_installments_after_invoicing_reduce_the_receivable_to_zero(): void
    {
        $order = $this->sale($this->company);
        $invoice = $this->issue($this->draft($order));
        $this->assertSame($this->expected(issued: true), $this->snapshot($order));
        $this->pay($order, '4800.0000');
        $this->assertSame($this->expected('4800', issued: true), $this->snapshot($order));
        $this->pay($order, '7200.0000');
        $this->assertSame($this->expected('12000', issued: true), $this->snapshot($order));
        $this->assertSame('12000.0000', $this->money($invoice->fresh()->total_incl_tax));
    }

    public function test_d06_d07_an_advance_is_cash_once_its_allocation_and_release_move_no_money(): void
    {
        $order = $this->sale($this->individual);
        $this->web()->post(route('finance.clients.accounts.settlement.store', $this->individual), [
            'client_operation_id' => (string) Str::uuid(), 'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer',
            'amount' => '12000.0000', 'payment_date' => '2026-11-30', 'allocations' => [],
        ])->assertSessionHasNoErrors();
        $advance = Payment::query()->sole();
        $unallocated = $this->expected(overrides: ['bank' => '12000.0000', 'net_collected' => '12000.0000', 'advances' => '12000.0000']);
        $this->assertSame($unallocated, $this->snapshot($order), 'an advance settles nothing until it is allocated');
        $this->assertIssuanceRefused($this->draft($order));
        $allocate = fn () => $this->web()->post(route('finance.clients.accounts.advance.allocate', [$this->individual, $advance]),
            ['allocations' => [['sales_order_id' => $order->id, 'amount' => '12000.0000']]]);

        $allocate()->assertSessionHasNoErrors();
        $this->assertSame($this->expected('12000', overrides: ['cash' => '0.0000', 'bank' => '12000.0000']), $this->snapshot($order));
        $this->assertSame(1, Payment::query()->count(), 'allocating is not a second collection');
        $allocate()->assertSessionHasErrors('allocations');

        $this->web()->post(route('finance.clients.accounts.advance.deallocate', [$this->individual, $advance, $order]), ['reason' => 'QA retrait'])->assertSessionHasNoErrors();
        $this->assertSame($unallocated, $this->snapshot($order));
        $this->assertDatabaseHas('payment_allocation_releases', ['payment_id' => $advance->id, 'sales_order_id' => $order->id]);
        $this->assertIssuanceRefused($order->invoices()->sole());

        $allocate()->assertSessionHasNoErrors();
        $this->issue($order->invoices()->sole());
        $this->assertSame($this->expected('12000', issued: true, overrides: ['cash' => '0.0000', 'bank' => '12000.0000']), $this->snapshot($order));
    }

    public function test_d08_a_reversal_before_invoicing_restores_the_balance_and_blocks_issuance(): void
    {
        $order = $this->sale($this->individual);
        $payment = $this->pay($order, '12000.0000');
        $this->web()->post(route('payments.reverse', $payment), ['reason' => 'QA saisie erronée'])->assertSessionHasNoErrors();

        $this->assertSame($this->expected(), $this->snapshot($order));
        $this->assertSame('reversed', $payment->fresh()->status->value);
        $this->assertIssuanceRefused($this->draft($order));
    }

    /** The payment prerequisite is evaluated at issuance only: a later reversal turns the invoice into a receivable. */
    public function test_d08_a_reversal_after_invoicing_keeps_the_invoice_and_creates_a_receivable_even_for_a_prepaid_customer(): void
    {
        $order = $this->sale($this->individual);
        $payment = $this->pay($order, '12000.0000');
        $invoice = $this->issue($this->draft($order));
        $this->web()->post(route('payments.reverse', $payment), ['reason' => 'QA impayé'])->assertSessionHasNoErrors();

        $this->assertSame('issued', $invoice->fresh()->status->value);
        $this->assertSame($this->expected(issued: true), $this->snapshot($order));
    }

    public function test_d10_d11_a_pending_cheque_is_not_cash_and_clearance_posts_exactly_once(): void
    {
        $order = $this->sale($this->individual);
        $this->web()->post(route('finance.clients.instruments.store'), [
            'idempotency_key' => (string) Str::uuid(), 'customer_id' => $this->individual->id, 'type' => 'cheque', 'instrument_number' => 'QA-CHQ-1',
            'issuing_bank' => 'Banque fictive', 'amount' => '12000.0000', 'received_date' => '2026-11-30', 'financial_account_id' => $this->bank->id,
            'sales_order_id' => $order->id,
        ])->assertSessionHasNoErrors();
        $instrument = (int) \DB::table('customer_payment_instruments')->value('id');
        $move = fn (string $to) => $this->web()->post(route('finance.clients.instruments.transition', $instrument), ['to' => $to, 'date' => '2026-11-30', 'note' => 'QA']);
        $pending = $this->expected(overrides: ['pending_instruments' => '12000.0000']);
        $this->assertSame($pending, $this->snapshot($order));
        $move('submitted')->assertSessionHasNoErrors();
        $this->assertSame($pending, $this->snapshot($order));
        $this->assertSame(0, Payment::query()->count());
        $draft = $this->draft($order);
        $this->assertIssuanceRefused($draft);

        $move('cleared')->assertSessionHasNoErrors();
        $cleared = $this->expected('12000', overrides: ['cash' => '0.0000', 'bank' => '12000.0000']);
        $this->assertSame($cleared, $this->snapshot($order));
        $move('cleared')->assertSessionHasNoErrors();
        $this->assertSame($cleared, $this->snapshot($order));
        $this->assertSame(1, Payment::query()->count());
        $this->issue($draft);
    }

    /** Existing authoritative rule: a cheque entered through the direct payment form is a posted receipt immediately. */
    public function test_d10_a_cheque_recorded_as_a_direct_payment_counts_as_collected_on_posting(): void
    {
        $order = $this->sale($this->individual);
        $this->pay($order, '12000.0000', $this->bank, 'cheque');

        $this->assertSame($this->expected('12000', overrides: ['cash' => '0.0000', 'bank' => '12000.0000']), $this->snapshot($order));
    }

    public function test_d12_overpayment_is_refused_without_any_write(): void
    {
        $order = $this->sale($this->individual);
        foreach ([['0', '12000.0100'], ['4800', '7200.0100']] as [$paid, $tooMuch]) {
            if ($paid !== '0') {
                $this->pay($order, '4800.0000');
            }
            $before = $this->writeFootprint();
            $this->payHttp($order, $tooMuch)->assertSessionHasErrors();
            $this->assertSame($before, $this->writeFootprint());
            $this->assertSame($this->expected($paid), $this->snapshot($order));
        }
    }

    public function test_d13_a_repeated_submission_posts_one_payment_and_one_ledger_entry(): void
    {
        $order = $this->sale($this->individual);
        $operation = (string) Str::uuid();
        $this->payHttp($order, '4800.0000', operation: $operation)->assertSessionHasNoErrors();
        $before = $this->writeFootprint();
        $this->payHttp($order, '4800.0000', operation: $operation)->assertSessionHasNoErrors();

        $this->assertSame($before, $this->writeFootprint());
        $this->assertSame($this->expected('4800'), $this->snapshot($order));

        $draft = $this->draft($order);
        $this->draftHttp($order)->assertSessionHasErrors('order');
        $this->pay($order, '7200.0000');
        $this->issue($draft);
        $issued = $this->writeFootprint();
        $this->issueHttp($draft)->assertSessionHasErrors('invoice');
        $this->assertSame($issued, $this->writeFootprint(), 'a second issue allocates no number');
    }

    public function test_d14_a_closed_month_refuses_a_backdated_payment_and_advance_without_any_write(): void
    {
        $order = $this->sale($this->individual);
        app(ManageFinanceMonthReviewAction::class)->close($this->owner, $this->org->fresh(), FinancePeriod::fromMonth('2026-10'), 'QA', true);
        $before = $this->writeFootprint();

        $this->payHttp($order, '4800.0000', overrides: ['payment_date' => '2026-10-15'])->assertSessionHasErrors();
        $this->assertStringContainsString('clôturée', implode(' ', session('errors')->all()));
        $this->web()->post(route('finance.clients.accounts.settlement.store', $this->individual), [
            'client_operation_id' => (string) Str::uuid(), 'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer',
            'amount' => '4800.0000', 'payment_date' => '2026-10-15', 'allocations' => [],
        ])->assertSessionHasErrors('payment_date');

        $this->assertSame($before, $this->writeFootprint());
        $this->assertSame($this->expected(), $this->snapshot($order));
        $this->pay($order, '4800.0000');
    }
}
