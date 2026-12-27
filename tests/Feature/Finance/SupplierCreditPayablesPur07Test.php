<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceSupplierInstallmentPlanAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\Procurement\Returns\DecideSupplierCreditNoteAction;
use App\Actions\Procurement\Returns\SaveSupplierCreditNoteDraftAction;
use App\Models\FinanceObligation;
use App\Models\FinanceSupplierInstallmentPlan;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditAllocation;
use App\Models\SupplierCreditNote;
use App\Models\User;
use App\Services\Finance\FinanceMonthlySituationService;
use App\Services\Finance\FinanceObligationCalculator;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceTreasuryForecastService;
use App\Services\Finance\FiscalDocumentProtection;
use App\Services\OrganizationBackups\OrganizationBackupSchema;
use App\Services\Sandbox\SandboxInventoryGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PaymentTestCase;

/** PUR-07 P7-5: payables are net of allocated supplier credit; cash figures stay cash only. */
class SupplierCreditPayablesPur07Test extends PaymentTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private FinancialAccount $account;

    private Supplier $supplier;

    private FinanceSupplierInstallmentPlan $plan;

    private FinanceObligation $first;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true, 'supplier_invoices.require_distinct_approver' => false, 'platform.currency_code' => 'MAD']);
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->actingAs($this->owner);
        $this->account = $this->createFinancialAccount($this->organization, ['type' => 'bank', 'code' => 'BANK-P7', 'accepted_methods' => ['bank_transfer']]);
        $this->supplier = new Supplier;
        $this->supplier->organization_id = $this->organization->id;
        $this->supplier->name = 'MIFA';
        $this->supplier->active = true;
        $this->supplier->save();

        $this->plan = app(ManageFinanceSupplierInstallmentPlanAction::class)->create($this->owner, $this->organization, [
            'supplier_id' => $this->supplier->id, 'sales_order_procurement_id' => null, 'store_id' => $this->store->id, 'label' => 'Facture', 'reference' => 'INV-P7',
            'agreed_total' => '300.0000', 'currency_code' => 'MAD', 'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null,
            'installments' => [['due_date' => '2026-11-20', 'amount' => '100.0000'], ['due_date' => '2026-12-20', 'amount' => '200.0000']],
        ]);
        $this->first = FinanceObligation::query()->where('supplier_installment_plan_id', $this->plan->id)->orderBy('due_date')->firstOrFail();
    }

    public function test_an_allocated_credit_reduces_what_is_owed_everywhere_without_moving_cash(): void
    {
        $this->assertOwed('100.0000', '0.0000');

        $this->allocate('40.0000');

        $this->assertOwed('60.0000', '40.0000');
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
        $situation = app(FinanceMonthlySituationService::class);
        $period = FinancePeriod::fromMonth('2026-11');
        $kpis = $situation->kpis($this->organization, $period, null);
        $this->assertSame(['100.0000', '0.0000', '60.0000'], [$kpis['planned'], $kpis['paid'], $kpis['remaining']]);
        $summary = $situation->supplierSummary($this->organization, $period, null);
        $this->assertSame(['0.0000', '40.0000', '60.0000', '60.0000'], [$summary[0]['paid'], $summary[0]['credited'], $summary[0]['remaining'], $summary[0]['overdue']]);

        $this->get(route('finance.monthly-situation.installments.show', $this->plan))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('plan.obligations.data.0.paid', '0.0000')->where('plan.obligations.data.0.credited', '40.0000')
            ->where('plan.obligations.data.0.remaining', '60.0000'));
        $this->get(route('finance.monthly-situation.installments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('plans.data.0.paid', '0.0000')->where('plans.data.0.credited', '40.0000')
            ->where('plans.data.0.remaining', '260.0000')->where('plans.data.0.overdue', '60.0000'));
    }

    public function test_a_fully_credited_installment_is_neither_overdue_nor_forecast(): void
    {
        $this->allocate('100.0000');

        $this->assertOwed('0.0000', '100.0000');
        $this->assertSame('paid', app(FinanceObligationCalculator::class)->values($this->first->fresh(), now())['status']);
        $this->get(route('finance.monthly-situation.installments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('plans.data.0.overdue', '0.0000')->where('plans.data.0.next_due_date', fn ($date) => str_starts_with((string) $date, '2026-12-20')));
    }

    public function test_a_cash_payment_cannot_exceed_planned_minus_credit(): void
    {
        $this->allocate('40.0000');

        try {
            $this->pay('60.0100');
            $this->fail('The payment should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('allocations', $exception->errors());
        }
        $this->assertDatabaseCount('finance_outgoing_payments', 0);

        $this->pay('60.0000');

        $this->assertOwed('0.0000', '40.0000');
        $kpis = app(FinanceMonthlySituationService::class)->kpis($this->organization, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame(['60.0000', '0.0000'], [$kpis['paid'], $kpis['remaining']]);
        $this->assertDatabaseHas('finance_outgoing_payments', ['amount' => '60.0000']);
    }

    public function test_reversing_the_allocation_restores_what_is_owed(): void
    {
        $allocation = $this->allocate('40.0000');

        app(AllocateSupplierCreditAction::class)->reverse($this->owner, $allocation, 'Erreur d’imputation');

        $this->assertOwed('100.0000', '0.0000');
    }

    public function test_the_pur07_tables_are_registered_for_backup_test_mode_and_fiscal_protection(): void
    {
        $tables = [
            'supplier_return_sequences', 'supplier_returns', 'supplier_return_lines',
            'supplier_credit_note_sequences', 'supplier_credit_notes', 'supplier_credit_note_lines', 'supplier_credit_allocations',
        ];
        $backup = app(OrganizationBackupSchema::class)->tenantTables();
        foreach ($tables as $table) {
            $this->assertContains($table, $backup, $table);
            $this->assertContains($table, SandboxInventoryGuard::PRODUCTION_TABLES, $table);
        }
        $position = array_flip($backup);
        foreach ([['supplier_returns', 'supplier_return_lines'], ['supplier_return_lines', 'inventory_condition_movements'],
            ['supplier_invoices', 'supplier_credit_notes'], ['finance_obligations', 'supplier_credit_allocations'],
            ['supplier_credit_note_lines', 'inventory_valuation_entries']] as [$parent, $child]) {
            $this->assertLessThan($position[$child], $position[$parent], "{$parent} before {$child}");
        }
        $this->assertContains('supplier_credit_notes', app(FiscalDocumentProtection::class)->tables());
    }

    private function assertOwed(string $remaining, string $credited): void
    {
        $values = app(FinanceObligationCalculator::class)->values($this->first->fresh(), now());
        $this->assertSame([$remaining, $credited], [$values['remaining'], $values['credited']]);
        // November forecasts only the first installment.
        $forecast = app(FinanceTreasuryForecastService::class)->forecast($this->organization, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame($remaining, $forecast['remaining_outflows']);
        $rows = app(FinanceMonthlySituationService::class)->rows($this->organization, FinancePeriod::fromMonth('2026-11'), null, []);
        $this->assertSame($remaining, $rows->items()[0]['remaining_amount']);
    }

    private function allocate(string $amount): SupplierCreditAllocation
    {
        $note = app(SaveSupplierCreditNoteDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'currency_code' => 'MAD',
            'credit_note_date' => '2026-11-25', 'credit_note_number' => 'AV-'.Str::random(6),
            'lines' => [['kind' => 'other', 'description' => 'Remise', 'quantity' => '1', 'unit_price_ht' => $amount, 'tax_rate_percent' => '0']],
        ]);
        app(DecideSupplierCreditNoteAction::class)->approve($this->owner, $note);

        return app(AllocateSupplierCreditAction::class)
            ->allocate($this->owner, SupplierCreditNote::query()->findOrFail($note->id), [['obligation_id' => $this->first->id, 'amount' => $amount]])[0];
    }

    private function pay(string $amount): void
    {
        app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->organization, [
            'store_id' => null, 'financial_account_id' => $this->account->id, 'supplier_id' => null, 'beneficiary_name' => null,
            'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => 'MAD', 'payment_date' => '2026-11-25',
            'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['obligation_id' => $this->first->id, 'amount' => $amount]],
        ]);
    }
}
