<?php

namespace Tests\Feature\Payments;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Payments\CorrectPaymentAction;
use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentCorrection;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Payments\IssuedInvoicePaymentReview;
use App\Services\Payments\PaymentCorrectionEligibility;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\DocumentTestCase;

/** Tenant and store isolation of payment correction, its page data, its review flag and its diagnostic. */
class PaymentCorrectionIsolationTest extends DocumentTestCase
{
    public function test_another_organization_cannot_see_or_correct_a_payment(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();

        // The browser of organization B, and the domain action called directly with B's actor.
        $this->activate($b['owner'], $b['organization'], $b['store']);
        $this->assertContains($this->correct($b['owner'], $a['payment'], $b['bank'])->status(), [403, 404]);
        $this->assertContains($this->actingAs($b['owner'])->get(route('payments.show', $a['payment']->id))->status(), [403, 404]);
        foreach ([$a['bank'], $b['bank']] as $account) {
            $this->assertRefused(fn () => app(CorrectPaymentAction::class)->execute($b['owner'], $a['payment']->fresh(), $this->data($account)));
        }

        $this->assertUntouched($a);
        $this->assertUntouched($b);
    }

    public function test_another_store_of_the_same_organization_cannot_correct_the_payment(): void
    {
        $a = $this->tenant();
        $second = $this->createStore($a['organization'], $a['owner'], 'Second');
        $this->activate($a['owner'], $a['organization'], $second);

        $this->assertContains($this->correct($a['owner'], $a['payment'], $a['bank'])->status(), [403, 404]);
        $this->assertRefused(fn () => app(CorrectPaymentAction::class)->execute($a['owner'], $a['payment']->fresh(), $this->data($a['bank'])));

        $this->assertUntouched($a);
    }

    public function test_a_foreign_account_is_refused_and_the_same_operation_id_stays_per_organization(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $operation = (string) Str::uuid();

        $this->activate($a['owner'], $a['organization'], $a['store']);
        $this->correct($a['owner'], $a['payment'], $b['bank'], $operation)->assertSessionHasErrors('financial_account_id');
        $this->assertUntouched($a);
        $this->correct($a['owner'], $a['payment'], $a['bank'], $operation)->assertSessionHasNoErrors();

        // B reusing A's operation identifier gets its own correction, never A's replacement.
        $this->activate($b['owner'], $b['organization'], $b['store']);
        $this->correct($b['owner'], $b['payment'], $b['bank'], $operation)->assertSessionHasNoErrors();

        foreach ([$a, $b] as $tenant) {
            $correction = PaymentCorrection::query()->where('organization_id', $tenant['organization']->id)->sole();
            $this->assertSame($tenant['payment']->id, $correction->original_payment_id);
            $this->assertSame($tenant['organization']->id, $correction->replacementPayment->organization_id);
            $this->assertSame($tenant['order']->id, $correction->replacementPayment->allocations()->sole()->sales_order_id);
        }
    }

    public function test_eligibility_page_data_and_review_flag_only_reflect_their_own_organization(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        // B accumulates every kind of record that could block or flag; none of it may reach A.
        $this->activate($b['owner'], $b['organization'], $b['store']);
        $invoiceB = $this->issue($b);
        $this->correct($b['owner'], $b['payment'], $b['bank'])->assertSessionHasNoErrors();
        $extra = $this->recordPayment($b['owner'], $this->anotherOrder($b), $b['cash'], '100.0000');
        app(RefundPaymentAction::class)->execute($b['owner'], $extra, $extra->allocations()->sole()->salesOrder, 'Remboursé');
        DB::table('finance_month_reviews')->insert([
            'organization_id' => $b['organization']->id, 'period' => now()->format('Y-m').'-01', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->activate($a['owner'], $a['organization'], $a['store']);
        $invoiceA = $this->issue($a);
        $this->assertSame([], app(PaymentCorrectionEligibility::class)->blockers($a['payment']->fresh()));
        // Through the page itself, so the tenant context is the one a real request resolves.
        $page = $this->actingAs($a['owner'])->get(route('payments.show', $a['payment']->id))->assertOk()->viewData('page')['props']['correction'];
        $this->assertSame([true, []], [$page['permitted'], $page['blockers']]);
        $this->assertSame([$invoiceA->id], array_column($page['invoices'], 'id'));
        $this->assertSame([], $page['history']);
        $this->assertEqualsCanonicalizing([$a['cash']->id, $a['bank']->id], collect($page['accounts'])->pluck('id')->all());
        $this->assertNull(app(IssuedInvoicePaymentReview::class)->for($invoiceA->fresh()));
        $this->assertNotNull(app(IssuedInvoicePaymentReview::class)->for($invoiceB->fresh()));
    }

    public function test_the_diagnostic_reports_each_organization_separately(): void
    {
        $a = $this->tenant();
        $b = $this->tenant();
        $this->activate($b['owner'], $b['organization'], $b['store']);
        $invoiceB = $this->issue($b);
        $this->correct($b['owner'], $b['payment'], $b['bank'])->assertSessionHasNoErrors();
        // A's issued invoice differs too, but A recorded no correction: it must not borrow B's.
        $this->activate($a['owner'], $a['organization'], $a['store']);
        $invoiceA = $this->issue($a);
        DB::table('invoices')->where('id', $invoiceA->id)->update(['payment_method_summary' => 'VIREMENT']);
        $before = DB::table('invoices')->orderBy('id')->get();

        $forA = $this->report($a['organization']);
        $this->assertStringContainsString('issued_summary_differs: 1', $forA);
        $this->assertStringNotContainsString('issued_after_correction', $forA);
        $forB = $this->report($b['organization']);
        $this->assertStringContainsString('issued_after_correction: 1', $forB);
        $this->assertStringNotContainsString('issued_summary_differs', $forB);
        $this->assertStringContainsString($invoiceB->fresh()->invoice_number, $forB);
        $all = $this->report(null);
        $this->assertStringContainsString('issued_summary_differs: 1', $all);
        $this->assertStringContainsString('issued_after_correction: 1', $all);
        $this->assertEquals($before, DB::table('invoices')->orderBy('id')->get());
    }

    /** @return array{owner: User, organization: Organization, store: Store, order: SalesOrder, payment: Payment, cash: FinancialAccount, bank: FinancialAccount} */
    private function tenant(): array
    {
        [$owner, $organization, $store, $order] = $this->documentFixture();
        $this->activate($owner, $organization, $store);
        $cash = $this->createFinancialAccount($organization, ['code' => 'CASH-'.Str::random(5), 'type' => 'cash']);
        $bank = $this->createFinancialAccount($organization, ['code' => 'BANK-'.Str::random(5), 'type' => 'bank', 'name' => 'Bank']);
        $payment = $this->recordPayment($owner, $order, $cash, '100.0000');

        return compact('owner', 'organization', 'store', 'order', 'payment', 'cash', 'bank');
    }

    /** @param array<string, mixed> $tenant */
    private function anotherOrder(array $tenant): SalesOrder
    {
        $order = $this->createDraftOrder($tenant['owner'], $tenant['organization'], $tenant['store']);
        $this->addCustomLine($tenant['owner'], $order, ['unit_price_excl_tax' => '100.0000']);

        return app(ConfirmSalesOrderAction::class)->execute($tenant['owner'], $order)->fresh();
    }

    /** @param array<string, mixed> $tenant */
    private function issue(array $tenant): Invoice
    {
        $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($tenant['owner'], $tenant['order']->fresh());

        return app(IssueInvoiceAction::class)->execute($tenant['owner'], $invoice)->fresh();
    }

    /** @return array<string, mixed> */
    private function data(FinancialAccount $account, ?string $operation = null): array
    {
        return ['operation_id' => $operation ?? (string) Str::uuid(), 'method' => 'bank_transfer', 'financial_account_id' => $account->id, 'reason' => 'Saisie erronée'];
    }

    private function correct(User $actor, Payment $payment, FinancialAccount $account, ?string $operation = null): TestResponse
    {
        return $this->actingAs($actor)->post(route('payments.correct', $payment->id), $this->data($account, $operation));
    }

    private function report(?Organization $organization): string
    {
        Artisan::call('finance:payment-consistency-report', $organization ? ['--organization' => $organization->id] : []);

        return Artisan::output();
    }

    private function assertRefused(callable $call): void
    {
        try {
            $call();
            $this->fail('The correction should have been refused.');
        } catch (HttpException $exception) {
            $this->assertContains($exception->getStatusCode(), [403, 404]);
        }
    }

    /** @param array<string, mixed> $tenant */
    private function assertUntouched(array $tenant): void
    {
        $payment = $tenant['payment']->fresh();
        $this->assertSame(['posted', 'cash', $tenant['cash']->id], [$payment->status->value, $payment->method->value, $payment->financial_account_id]);
        $this->assertSame(1, Payment::query()->where('organization_id', $tenant['organization']->id)->count());
        $this->assertSame(0, PaymentCorrection::query()->where('organization_id', $tenant['organization']->id)->count());
    }
}
