<?php

namespace Tests\Feature\Procurement;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\QuotationTestCase;

/** PUR-02 D-B7: the pur:diagnose command reads and reports only; it never writes. */
class DiagnoseProcurementFinanceCommandTest extends QuotationTestCase
{
    public function test_every_report_and_lookup_runs_without_writing(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $before = DB::table('audit_logs')->count();

        $this->artisan('pur:diagnose', ['--organization' => $organization->id])->assertExitCode(0);
        $this->artisan('pur:diagnose', ['--organization' => $organization->id, '--requirement' => 'APV-000001', '--sales-order' => 'SO-000007'])->assertExitCode(0);

        $this->assertSame($before, DB::table('audit_logs')->count());
    }

    public function test_an_unknown_organization_is_refused(): void
    {
        $this->artisan('pur:diagnose', ['--organization' => 999999])->assertExitCode(2);
    }

    public function test_r13_tells_instrument_backed_payments_from_direct_ones_per_organization(): void
    {
        $this->travelTo(Carbon::parse('2026-11-15 10:00:00', 'UTC'));

        [$ownerA, $organizationA, $accountA] = $this->financeFixture('BANK-A');
        $direct = $this->directPayment($ownerA, $organizationA, $accountA);
        $backed = $this->clearedChequePayment($ownerA, $organizationA, $accountA);

        // Numbers are sequenced per organization: two earlier payments give org B's instrument-backed payment a number
        // that org A does not have, so its absence from org A's report is meaningful.
        [$ownerB, $organizationB, $accountB] = $this->financeFixture('BANK-B');
        $this->directPayment($ownerB, $organizationB, $accountB);
        $this->directPayment($ownerB, $organizationB, $accountB);
        $foreign = $this->clearedChequePayment($ownerB, $organizationB, $accountB);
        $this->assertNotContains($foreign->payment_number, [$direct->payment_number, $backed->payment_number]);

        // Test-only change: both accounts stop accepting the methods already used, so the payments fall under R-13.
        DB::table('financial_accounts')->whereIn('id', [$accountA->id, $accountB->id])
            ->update(['accepted_methods' => json_encode(['cash'])]);

        $counts = fn (): array => [
            DB::table('audit_logs')->count(),
            DB::table('finance_outgoing_payments')->count(),
            DB::table('finance_payment_instruments')->count(),
        ];
        $before = $counts();

        $this->assertSame(0, Artisan::call('pur:diagnose', ['--organization' => $organizationA->id]));
        $output = Artisan::output();

        $this->assertStringContainsString('R-13 payments whose method the account does not accept today: 2', $output);
        $section = Str::before(Str::after($output, 'R-13 payments'), 'R-14a');
        $this->assertSame(1, substr_count($section, $direct->payment_number));
        $this->assertSame(1, substr_count($section, $backed->payment_number));

        $directLine = $this->lineContaining($section, $direct->payment_number);
        $this->assertStringContainsString('direct', $directLine);
        $this->assertStringNotContainsString('instrument', $directLine);
        $backedLine = $this->lineContaining($section, $backed->payment_number);
        $this->assertStringContainsString('instrument', $backedLine);
        $this->assertStringNotContainsString('direct', $backedLine);

        $this->assertStringNotContainsString($foreign->payment_number, $output);
        $this->assertSame($before, $counts());
    }

    /** @return array{User, Organization, FinancialAccount} */
    private function financeFixture(string $accountCode): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $this->activate($owner, $organization, $store);
        $account = $this->createFinancialAccount($organization, ['type' => 'bank', 'code' => $accountCode, 'accepted_methods' => ['bank_transfer', 'cheque']]);

        return [$owner, $organization, $account];
    }

    private function supplierObligation(User $owner, Organization $organization): FinanceObligation
    {
        return app(ManageFinanceObligationAction::class)->create($owner, $organization, [
            'store_id' => null, 'category' => 'supplier', 'label' => 'Dette fournisseur', 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur',
            'reference' => null, 'due_date' => '2026-11-20', 'planned_amount' => '100.0000', 'currency_code' => 'MAD',
            'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null,
        ]);
    }

    private function directPayment(User $owner, Organization $organization, FinancialAccount $account): FinanceOutgoingPayment
    {
        $obligation = $this->supplierObligation($owner, $organization);

        return app(RecordFinanceOutgoingPaymentAction::class)->execute($owner, $organization, [
            'store_id' => null, 'financial_account_id' => $account->id, 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur',
            'payment_method' => 'bank_transfer', 'amount' => '10.0000', 'currency_code' => 'MAD', 'payment_date' => '2026-11-15',
            'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['obligation_id' => $obligation->id, 'amount' => '10.0000']],
        ]);
    }

    /** A cheque taken through the real lifecycle: clearing posts the payment and links the instrument to it. */
    private function clearedChequePayment(User $owner, Organization $organization, FinancialAccount $account): FinanceOutgoingPayment
    {
        $instruments = app(ManageFinancePaymentInstrumentAction::class);
        $cheque = $instruments->create($owner, $this->supplierObligation($owner, $organization), [
            'type' => 'cheque', 'external_reference' => 'CHQ-R13', 'amount' => '20.0000', 'issue_date' => '2026-11-01',
            'maturity_date' => '2026-11-20', 'financial_account_id' => $account->id,
        ]);
        $instruments->present($owner, $cheque);

        return $instruments->clear($owner, $cheque->fresh())->outgoingPayment;
    }

    private function lineContaining(string $output, string $needle): string
    {
        return (string) collect(explode("\n", $output))->first(fn (string $line) => str_contains($line, $needle));
    }
}
