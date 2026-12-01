<?php

namespace Tests\Feature\Payments;

use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Documents\UpdateInvoiceDraftAction;
use App\Actions\Finance\SetFinancialAccountOpeningPositionAction;
use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Payments\ReversePaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Actions\Sales\StartSalesOrderCorrectionAction;
use App\Actions\Sales\UpdateSalesOrderAction;
use App\Models\AuditLog;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentCorrection;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\DocumentSnapshotVerifier;
use App\Services\Finance\FinanceJournalService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinancialAccountBalanceService;
use App\Services\Finance\FinancialAccountMovementJournal;
use App\Services\SalesOrderPaymentCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Support\DocumentTestCase;

/** Correction of a mis-keyed payment: atomic reversal and replacement, never a refund. */
class PaymentCorrectionTest extends DocumentTestCase
{
    // ── The correction itself ───────────────────────────────────────────────

    public function test_cash_recorded_by_mistake_becomes_a_bank_transfer_on_the_bank_account(): void
    {
        [$owner, $organization, , $order, $cash, $bank] = $this->context();
        $original = $this->recordPayment($owner, $order, $cash, '100.0000', ['reference' => 'R-1']);
        $this->openingPositions($owner, $organization, [$cash, $bank]);
        $before = $this->invariants($order);
        $balances = $this->balances($organization);

        $this->correct($owner, $original, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id, 'reference' => 'VIR-9'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Paiement corrigé.');

        $original->refresh();
        $replacement = Payment::query()->where('status', 'posted')->sole();
        $this->assertSame(['reversed', 'cash', $cash->id, '100.0000'], [$original->status->value, $original->method->value, $original->financial_account_id, $original->amount]);
        $this->assertStringStartsWith('Correction de saisie — ', $original->reversal_reason);
        $this->assertSame(
            ['bank_transfer', $bank->id, '100.0000', 'MAD', $original->payment_date->toDateString(), 'VIR-9', $original->received_by_user_id],
            [$replacement->method->value, $replacement->financial_account_id, $replacement->amount, $replacement->currency_code,
                $replacement->payment_date->toDateString(), $replacement->reference, $replacement->received_by_user_id],
        );
        $this->assertSame([$order->id, '100.0000'], [$replacement->allocations()->sole()->sales_order_id, $replacement->allocations()->sole()->amount]);
        // Money, order, stock and fulfilment are as before; no refund, no second active receipt.
        $this->assertSame($before, $this->invariants($order));
        $this->assertSame(1, Payment::query()->where('status', 'posted')->count());
        $this->assertDatabaseCount('payment_refunds', 0);

        $after = $this->balances($organization);
        $this->assertSame(['0.0000', '100.0000'], [$after[$cash->id], $after[$bank->id]]);
        $this->assertSame(array_sum($balances), array_sum($after));
        foreach ([$cash, $bank] as $account) {
            $journal = app(FinancialAccountMovementJournal::class);
            $context = $journal->context($organization, $account, CarbonImmutable::now());
            $this->assertTrue($journal->reconcile($organization, $account, $context)['reconciled'], $account->code);
        }
        $events = app(FinanceJournalService::class)->events($organization, FinancePeriod::fromMonth(now()->format('Y-m')), $order->store);
        $this->assertSame([$replacement->payment_number], $events->where('type', 'payment')->pluck('number')->values()->all());
        $this->assertSame('Correction de saisie (écriture remplacée)', $events->firstWhere('type', 'payment_reversal')['label']);

        $correction = PaymentCorrection::query()->sole();
        $this->assertSame([$original->id, $replacement->id, 'Saisie erronée', $owner->id],
            [$correction->original_payment_id, $correction->replacement_payment_id, $correction->reason, $correction->corrected_by_user_id]);
        $audit = AuditLog::query()->where('event', 'payment.corrected')->sole();
        $this->assertSame(['cash', 'R-1'], [$audit->old_values['method'], $audit->old_values['reference']]);
        $this->assertSame(['bank_transfer', $bank->id, $replacement->id, '100.0000', 'MAD', 'Saisie erronée'], [
            $audit->new_values['method'], $audit->new_values['financial_account_id'], $audit->new_values['replacement_payment_id'],
            $audit->new_values['amount'], $audit->new_values['currency_code'], $audit->new_values['reason'],
        ]);
        $this->assertSame(0, AuditLog::query()->whereIn('event', ['payment.reversed', 'payment.refunded'])->count());
        foreach ([$original, $replacement] as $page) {
            $this->actingAs($owner)->get(route('payments.show', $page))->assertInertia(fn (Assert $inertia) => $inertia
                ->has('correction.history', 1)->where('correction.history.0.replacement.id', $replacement->id));
        }
    }

    public function test_every_method_can_be_corrected_in_both_directions_and_chained(): void
    {
        [$owner, , , $order, $cash, $bank] = $this->context();
        $card = $this->createFinancialAccount($order->organization, ['code' => 'TPE', 'type' => 'card_clearing', 'name' => 'TPE']);
        $cheque = $this->createFinancialAccount($order->organization, ['code' => 'CHQ', 'type' => 'cheque_clearing', 'name' => 'Cheques']);
        $payment = $this->recordPayment($owner, $order, $bank, '100.0000', ['method' => 'bank_transfer']);

        foreach ([['cash', $cash], ['card', $card], ['cheque', $cheque], ['bank_transfer', $bank]] as [$method, $account]) {
            $this->correct($owner, $payment, ['method' => $method, 'financial_account_id' => $account->id])->assertSessionHasNoErrors();
            $payment = Payment::query()->where('status', 'posted')->sole();
            $this->assertSame([$method, $account->id], [$payment->method->value, $payment->financial_account_id]);
        }

        $this->assertSame(4, PaymentCorrection::query()->count());
        $this->assertSame('100.0000', app(SalesOrderPaymentCalculator::class)->paidAmount($order->fresh()));
    }

    public function test_the_account_alone_or_the_reference_alone_can_be_corrected(): void
    {
        [$owner, , , $order, , $bank] = $this->context();
        $other = $this->createFinancialAccount($order->organization, ['code' => 'BANK-B', 'type' => 'bank', 'name' => 'Bank B']);
        $payment = $this->recordPayment($owner, $order, $bank, '100.0000', ['method' => 'bank_transfer']);

        $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $other->id])->assertSessionHasNoErrors();
        $moved = Payment::query()->where('status', 'posted')->sole();
        $this->assertSame(['bank_transfer', $other->id], [$moved->method->value, $moved->financial_account_id]);

        $this->correct($owner, $moved, ['method' => 'bank_transfer', 'financial_account_id' => $other->id, 'reference' => 'VIR-REAL'])->assertSessionHasNoErrors();
        $this->assertSame('VIR-REAL', Payment::query()->where('status', 'posted')->sole()->reference);
    }

    // ── Refusals ────────────────────────────────────────────────────────────

    public function test_invalid_targets_and_inputs_change_nothing(): void
    {
        [$owner, $organization, , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $inactive = $this->createFinancialAccount($organization, ['code' => 'OFF', 'type' => 'bank', 'status' => 'inactive']);
        $euro = $this->createFinancialAccount($organization, ['code' => 'EUR', 'type' => 'bank', 'currency_code' => 'EUR']);
        $stranger = User::factory()->create();
        $foreign = $this->createFinancialAccount($this->createOrganization($stranger), ['code' => 'FOREIGN', 'type' => 'bank']);
        $this->activate($owner, $organization, $order->store);
        $to = fn (FinancialAccount $account) => ['method' => 'bank_transfer', 'financial_account_id' => $account->id];

        foreach ([$cash, $inactive, $euro, $foreign] as $account) {
            $this->correct($owner, $payment, $to($account))->assertSessionHasErrors('financial_account_id');
        }
        $this->correct($owner, $payment, [...$to($bank), 'reason' => ''])->assertSessionHasErrors('reason');
        $this->correct($owner, $payment, [...$to($bank), 'method' => ''])->assertSessionHasErrors(['method' => 'Veuillez sélectionner une modalité de paiement.']);
        $this->correct($owner, $payment, [...$to($bank), 'method' => 'bitcoin'])->assertSessionHasErrors('method');
        foreach (['amount' => '50', 'currency_code' => 'EUR', 'payment_date' => '2026-01-01'] as $field => $value) {
            $this->correct($owner, $payment, [...$to($bank), $field => $value])->assertSessionHasErrors($field);
        }
        $this->correct($owner, $payment, ['method' => 'cash', 'financial_account_id' => $cash->id])->assertSessionHasErrors('payment');

        $this->assertUntouched($payment);
    }

    public function test_reversed_refunded_and_customer_account_payments_are_refused(): void
    {
        [$owner, $organization, , $order, $cash, $bank] = $this->context();
        $target = ['method' => 'bank_transfer', 'financial_account_id' => $bank->id];

        $reversed = $this->recordPayment($owner, $order, $cash, '40.0000');
        app(ReversePaymentAction::class)->execute($owner, $reversed, 'Annulé');
        $this->correct($owner, $reversed, $target)->assertSessionHasErrors('payment');

        $refunded = $this->recordPayment($owner, $order, $cash, '30.0000');
        app(RefundPaymentAction::class)->execute($owner, $refunded, $order->fresh(), 'Remboursé');
        $this->correct($owner, $refunded, $target)->assertSessionHasErrors('payment');

        $account = $this->recordPayment($owner, $order, $cash, '10.0000');
        $customer = $this->createCustomer($organization, 'Account holder');
        DB::table('payments')->where('id', $account->id)->update(['customer_id' => $customer->id]);
        $this->correct($owner, $account, $target)->assertSessionHasErrors('payment');
        $this->actingAs($owner)->get(route('payments.show', $account))->assertInertia(fn (Assert $page) => $page->has('correction.blockers', 1));

        $this->assertDatabaseCount('payment_corrections', 0);
        $this->assertSame(3, Payment::query()->count());
    }

    public function test_a_closed_period_blocks_the_correction(): void
    {
        [$owner, $organization, , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        DB::table('finance_month_reviews')->insert(['organization_id' => $organization->id, 'period' => now()->format('Y-m').'-01', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertSessionHasErrors('payment');
        $this->assertStringContainsString('clôturée', $response->baseResponse->getSession()->get('errors')->first('payment'));
        $this->assertUntouched($payment);
    }

    public function test_each_of_the_two_periods_is_protected_on_its_own(): void
    {
        [$owner, $organization, , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $earlier = now()->subMonthNoOverflow();
        DB::table('payments')->where('id', $payment->id)->update(['payment_date' => $earlier->toDateString()]);
        $close = fn (string $month) => DB::table('finance_month_reviews')->insert([
            'organization_id' => $organization->id, 'period' => $month.'-01', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $target = ['method' => 'bank_transfer', 'financial_account_id' => $bank->id];

        // The replacement would be booked on the original receipt date: that month must be open.
        $close($earlier->format('Y-m'));
        $this->correct($owner, $payment, $target)->assertSessionHasErrors('payment');
        // The reversal happens today: this month must be open too.
        DB::table('finance_month_reviews')->delete();
        $close(now()->format('Y-m'));
        $this->correct($owner, $payment, $target)->assertSessionHasErrors('payment');
        $this->assertUntouched($payment->fresh());

        DB::table('finance_month_reviews')->delete();
        $this->correct($owner, $payment, $target)->assertSessionHasNoErrors();
        $this->assertSame($earlier->toDateString(), Payment::query()->where('status', 'posted')->sole()->payment_date->toDateString());
    }

    public function test_the_permission_is_owner_only_and_grants_nothing_else(): void
    {
        [$owner, $organization, $store, $order, $cash, $bank] = $this->context();
        $holds = fn (string $slug) => $organization->roles()->where('slug', $slug)->firstOrFail()->permissions()->where('key', 'payments.correct')->exists();
        $this->assertSame([true, false, false], [$holds('owner'), $holds('admin'), $holds('sales-employee')]);
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $target = ['method' => 'bank_transfer', 'financial_account_id' => $bank->id];

        $other = $this->member($organization, $store, ['payments.view', 'payments.create', 'payments.reverse', 'payments.refund']);
        $this->correct($other, $payment, $target)->assertForbidden();
        $this->actingAs($other)->get(route('payments.show', $payment))->assertInertia(fn (Assert $page) => $page->where('correction.permitted', false)->has('correction.accounts', 0));

        $corrector = $this->member($organization, $store, ['payments.view', 'payments.correct']);
        $this->actingAs($corrector)->post(route('payments.reverse', $payment), ['reason' => 'No'])->assertForbidden();
        $this->assertUntouched($payment);

        $secondStore = $this->createStore($organization, $owner, 'Second');
        $this->activate($owner, $organization, $secondStore);
        $this->assertContains($this->actingAs($owner)->post(route('payments.correct', $payment->id), $this->payload($target))->status(), [403, 404]);
        $this->assertUntouched($payment);

        $this->correct($corrector, $payment, $target)->assertSessionHasNoErrors();
    }

    // ── Idempotency and atomicity ───────────────────────────────────────────

    public function test_a_resubmission_creates_one_correction(): void
    {
        [$owner, , , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $data = ['operation_id' => (string) Str::uuid(), 'method' => 'bank_transfer', 'financial_account_id' => $bank->id];

        $this->correct($owner, $payment, $data)->assertSessionHasNoErrors();
        $this->correct($owner, $payment, $data)->assertSessionHasNoErrors();
        $this->correct($owner, $payment, [...$data, 'reference' => 'Different'])->assertSessionHasErrors('payment');
        $this->correct($owner, $payment, [...$data, 'operation_id' => (string) Str::uuid()])->assertSessionHasErrors('payment');

        $this->assertSame([1, 2, 1], [PaymentCorrection::query()->count(), Payment::query()->count(), Payment::query()->where('status', 'posted')->count()]);
    }

    public function test_a_failure_after_the_reversal_rolls_everything_back(): void
    {
        [$owner, , , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $invoice = $this->createInvoice($owner, $order->fresh());
        $sequence = DB::table('payment_sequences')->value('next_number');
        PaymentCorrection::creating(fn () => throw new RuntimeException('Injected failure.'));

        $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertStatus(500);

        $this->assertUntouched($payment);
        $this->assertSame('ESPÈCES', $invoice->fresh()->payment_method_summary);
        $this->assertSame($sequence, DB::table('payment_sequences')->value('next_number'));
        $this->assertSame(0, AuditLog::query()->whereIn('event', ['payment.corrected', 'invoice.payment_summary_recalculated'])->count());
    }

    // ── Documents ───────────────────────────────────────────────────────────

    public function test_a_draft_invoice_follows_the_corrected_method_and_issues_with_it(): void
    {
        [$owner, , , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $draft = $this->createInvoice($owner, $order->fresh());
        $this->assertSame('ESPÈCES', $draft->payment_method_summary);

        $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertSessionHasNoErrors();

        $this->assertSame('VIREMENT', $draft->fresh()->payment_method_summary);
        $this->assertSame([$draft->id], PaymentCorrection::query()->sole()->document_effects['drafts_updated']);
        $issued = app(IssueInvoiceAction::class)->execute($owner, $draft->fresh());
        $this->actingAs($owner)->get(route('invoices.print', $issued))->assertOk()->assertSee('VIREMENT')->assertDontSee('ESPÈCES');
        app(DocumentSnapshotVerifier::class)->verifyInvoice($issued->fresh());
    }

    public function test_hand_written_draft_wording_is_kept_unless_it_names_the_old_method(): void
    {
        foreach (['Paiement comptant à la livraison' => 'Paiement comptant à la livraison', 'Réglé en Espèces' => 'VIREMENT'] as $typed => $expected) {
            [$owner, , , $order, $cash, $bank] = $this->context();
            $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
            $draft = $this->createInvoice($owner, $order->fresh());
            app(UpdateInvoiceDraftAction::class)->execute($owner, $draft, ['invoice_date' => $draft->invoice_date->toDateString(), 'payment_method_summary' => $typed]);

            $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertSessionHasNoErrors();

            $this->assertSame($expected, $draft->fresh()->payment_method_summary, $typed);
        }
    }

    public function test_an_issued_invoice_is_never_rewritten_and_is_flagged_for_review(): void
    {
        [$owner, $organization, , $order, $cash, $bank] = $this->context();
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $issued = app(IssueInvoiceAction::class)->execute($owner, $this->createInvoice($owner, $order->fresh()));
        $before = $issued->fresh()->getAttributes();
        $printed = $this->actingAs($owner)->get(route('invoices.print', $issued))->getContent();
        $this->artisan('finance:payment-consistency-report', ['--organization' => $organization->id])->expectsOutputToContain('No payment inconsistency found.')->assertSuccessful();

        // The payment page announces the related invoice before the correction, and flags it after.
        $this->actingAs($owner)->get(route('payments.show', $payment))->assertInertia(fn (Assert $page) => $page
            ->has('correction.invoices', 1)->where('correction.invoices.0.status', 'issued')->where('correction.invoices.0.differs', false));
        $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'doit être examinée'));
        $this->actingAs($owner)->get(route('payments.show', Payment::query()->where('status', 'posted')->sole()))
            ->assertInertia(fn (Assert $page) => $page->where('correction.invoices.0.differs', true));

        $this->assertSame($before, $issued->fresh()->getAttributes());
        $this->assertSame($printed, $this->actingAs($owner)->get(route('invoices.print', $issued))->getContent());
        app(DocumentSnapshotVerifier::class)->verifyInvoice($issued->fresh());
        $this->assertSame([$issued->id], PaymentCorrection::query()->sole()->document_effects['issued_to_review']);
        $this->actingAs($owner)->get(route('invoices.show', $issued))->assertInertia(fn (Assert $page) => $page
            ->where('paymentReview.recorded', 'ESPÈCES')->where('paymentReview.current', 'VIREMENT')->where('paymentReview.can_correct_order', true));
        $this->artisan('finance:payment-consistency-report', ['--organization' => $organization->id])->expectsOutputToContain('issued_after_correction')->assertSuccessful();
        $this->assertSame($before, $issued->fresh()->getAttributes());
    }

    /** The existing commercial correction is the supported way to a corrected official version (unfulfilled orders). */
    public function test_an_undelivered_order_gets_a_corrected_invoice_version_and_customer_through_the_commercial_correction(): void
    {
        [$owner, $organization, $store, $order, $cash, $bank] = $this->context(anonymous: true);
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $first = app(IssueInvoiceAction::class)->execute($owner, $this->createInvoice($owner, $order->fresh()));
        $original = $first->fresh()->only(['invoice_number', 'version', 'customer_id', 'customer_name', 'payment_method_summary', 'total_incl_tax', 'invoice_family_id']);
        $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertSessionHasNoErrors();
        $customer = $this->createCustomer($organization, 'Real Buyer');

        app(StartSalesOrderCorrectionAction::class)->execute($owner, $order->fresh(), 'Client et modalité à rectifier');
        app(UpdateSalesOrderAction::class)->execute($owner, $order->fresh(), [
            'customer_id' => $customer->id, 'sale_date' => $order->sale_date->toDateString(), 'currency_code' => 'MAD', 'notes' => null,
        ]);
        app(ConfirmSalesOrderAction::class)->execute($owner, $order->fresh());
        $second = app(IssueInvoiceAction::class)->execute($owner, $this->createInvoice($owner, $order->fresh()));

        $this->assertSame([$original['invoice_number'], 2, $customer->id, 'VIREMENT', $original['invoice_family_id']], [
            $second->invoice_number, $second->version, $second->customer_id, $second->payment_method_summary, $second->invoice_family_id,
        ]);
        $this->assertSame('superseded', $first->fresh()->status->value);
        $this->assertSame($original, $first->fresh()->only(array_keys($original)));
        $this->assertSame(1, Payment::query()->where('status', 'posted')->count());
        foreach ([$first, $second] as $invoice) {
            app(DocumentSnapshotVerifier::class)->verifyInvoice($invoice->fresh());
        }
    }

    public function test_a_delivered_order_has_no_document_correction_path_and_says_so(): void
    {
        [$owner, , , $order, $cash, $bank] = $this->context(anonymous: true, fulfilled: true);
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');
        $issued = app(IssueInvoiceAction::class)->execute($owner, $this->createInvoice($owner, $order->fresh()));
        $this->correct($owner, $payment, ['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertSessionHasNoErrors();

        $this->assertFalse($owner->can('correct', $order->fresh()));
        $this->actingAs($owner)->get(route('invoices.show', $issued))->assertInertia(fn (Assert $page) => $page
            ->where('paymentReview.can_correct_order', false)
            ->where('customerAssignment.blockers.0', fn (string $message) => str_contains($message, 'décision comptable')));
        $this->assertSame('ESPÈCES', $issued->fresh()->payment_method_summary);
    }

    // ── Sales order payment form (explicit method) ──────────────────────────

    public function test_a_sales_order_payment_needs_an_explicit_method_and_keeps_it(): void
    {
        [$owner, , , $order, $cash, $bank] = $this->context();
        $post = fn (array $entry) => $this->actingAs($owner)->post(route('sales.orders.payments.store', $order), [
            'client_operation_id' => (string) Str::uuid(),
            'payments' => [array_replace(['financial_account_id' => $cash->id, 'amount' => '40', 'payment_date' => now()->toDateString()], $entry)],
        ]);

        foreach ([[], ['method' => ''], ['method' => null], ['method' => 'bitcoin']] as $entry) {
            $post($entry)->assertSessionHasErrors(['payments.0.method' => 'Veuillez sélectionner une modalité de paiement.']);
        }
        $post(['method' => 'bank_transfer'])->assertSessionHasErrors('financial_account_id');
        $this->assertDatabaseCount('payments', 0);

        $post(['method' => 'bank_transfer', 'financial_account_id' => $bank->id])->assertSessionHasNoErrors();
        $post(['method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(['bank_transfer', 'cash'], Payment::query()->orderBy('id')->get()->map(fn (Payment $p) => $p->method->value)->all());
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @return array{User, Organization, Store, SalesOrder, FinancialAccount, FinancialAccount} */
    private function context(bool $anonymous = false, bool $fulfilled = false): array
    {
        if ($anonymous) {
            $owner = User::factory()->create();
            $organization = $this->createOrganization($owner);
            $store = $this->createStore($organization, $owner);
            $this->activate($owner, $organization, $store);
            $order = $this->createDraftOrder($owner, $organization, $store);
            $this->addCustomLine($owner, $order, ['unit_price_excl_tax' => '100.0000']);
            $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();
            if ($fulfilled) {
                $order = app(FulfillSalesOrderAction::class)->execute($owner, $order)->fresh();
            }
        } else {
            [$owner, $organization, $store, $order] = $this->documentFixture($fulfilled);
            $this->activate($owner, $organization, $store);
        }
        $cash = $this->createFinancialAccount($organization, ['code' => 'CASH-'.Str::random(5), 'type' => 'cash']);
        $bank = $this->createFinancialAccount($organization, ['code' => 'BANK-'.Str::random(5), 'type' => 'bank', 'name' => 'Bank', 'accepted_methods' => ['bank_transfer']]);

        return [$owner, $organization, $store, $order, $cash, $bank];
    }

    /** @param array<string, mixed> $data */
    private function payload(array $data): array
    {
        return array_replace(['operation_id' => (string) Str::uuid(), 'reason' => 'Saisie erronée'], $data);
    }

    /** @param array<string, mixed> $data */
    private function correct(User $actor, Payment $payment, array $data): TestResponse
    {
        return $this->actingAs($actor)->from(route('payments.show', $payment))->post(route('payments.correct', $payment), $this->payload($data));
    }

    private function assertUntouched(Payment $payment): void
    {
        $fresh = $payment->fresh();
        $this->assertSame('posted', $fresh->status->value);
        $this->assertSame([$payment->method->value, $payment->financial_account_id], [$fresh->method->value, $fresh->financial_account_id]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseCount('payment_corrections', 0);
    }

    /** @param list<FinancialAccount> $accounts */
    private function openingPositions(User $owner, Organization $organization, array $accounts): void
    {
        foreach ($accounts as $account) {
            app(SetFinancialAccountOpeningPositionAction::class)->execute($owner, $account, [
                'effective_date' => now()->startOfMonth()->toDateString(), 'amount' => '0', 'currency_code' => 'MAD', 'reference' => 'OPEN', 'notes' => null,
            ]);
        }
    }

    /** @return array<int, string> */
    private function balances(Organization $organization): array
    {
        return collect(app(FinancialAccountBalanceService::class)->organizationPosition($organization, CarbonImmutable::now())['accounts'])
            ->where('configured', true)->pluck('balance', 'id')->all();
    }

    /** @return array<string, mixed> */
    private function invariants(SalesOrder $order): array
    {
        $order = $order->fresh();
        $calculator = app(SalesOrderPaymentCalculator::class);
        $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        return [
            'order' => array_intersect_key($order->getAttributes(), array_flip(['order_number', 'status', 'payment_status', 'fulfillment_status', 'total_incl_tax', 'sale_date', 'confirmed_at'])),
            'paid' => $calculator->paidAmount($order),
            'remaining' => $calculator->remainingAmount($order),
            'orders' => DB::table('sales_orders')->count(),
            'movements' => $rows('inventory_movements'),
            'reservations' => $rows('inventory_reservations'),
            'balances' => $rows('inventory_balances'),
            'fulfillments' => $rows('fulfillments'),
        ];
    }

    /** @param list<string> $permissions */
    private function member(Organization $organization, Store $store, array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($organization, $user, $permissions, roleName: 'Role '.Str::random(6));
        $this->addStoreMember($store, $user);
        $this->activate($user, $organization, $store);

        return $user;
    }
}
