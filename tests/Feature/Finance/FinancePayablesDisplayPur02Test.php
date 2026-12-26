<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Actions\Finance\ManageFinanceSupplierInstallmentPlanAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Models\FinanceObligation;
use App\Models\FinanceSupplierInstallmentPlan;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\FinanceMonthlySituationService;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PaymentTestCase;

/** PUR-02 T20: P-26, P-27 (RT-32, RT-33), A-10 (RT-34) and the D-A10 plan lock flag. */
class FinancePayablesDisplayPur02Test extends PaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-17');
    }

    public function test_plan_list_presents_the_installment_count(): void
    {
        [$owner, $organization, $store, $account, $supplier] = $this->fixture();
        $this->plan($owner, $organization, $store, $account, $supplier);

        $this->actingAs($owner)->get(route('finance.monthly-situation.installments.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('plans.data.0.installment_count', 2));
    }

    public function test_cancelled_obligation_is_presented_with_nothing_remaining_and_keeps_its_stored_amount(): void
    {
        [$owner, $organization] = $this->fixture();
        $action = app(ManageFinanceObligationAction::class);
        $obligation = $action->create($owner, $organization, ['store_id' => null, 'category' => 'supplier', 'label' => 'Dette', 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur', 'reference' => null, 'due_date' => '2026-10-20', 'planned_amount' => '500.0000', 'currency_code' => 'MAD', 'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null]);
        $action->cancel($owner, $obligation, 'Doublon');

        $this->actingAs($owner)->get(route('finance.monthly-situation.index', ['month' => '2026-10']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('obligations.data.0.status', 'cancelled')
                ->where('obligations.data.0.remaining_amount', '0.0000')
                ->where('obligations.data.0.planned_amount', '500.0000')
                ->where('obligations.data.0.locked_by_plan', false));

        $row = app(FinanceMonthlySituationService::class)->exportRows($organization, FinancePeriod::fromMonth('2026-10'), null, [])->first();
        $this->assertSame('Annulée', $row['status']);
        $this->assertSame('0.0000', $row['remaining']);
        $this->assertSame('500.0000', $row['planned']);
        $this->assertSame('500.0000', (string) $obligation->fresh()->planned_amount);
    }

    public function test_plan_detail_presents_a_removed_installment_with_nothing_remaining(): void
    {
        [$owner, $organization, $store, $account, $supplier] = $this->fixture();
        $plan = $this->plan($owner, $organization, $store, $account, $supplier);
        app(ManageFinanceSupplierInstallmentPlanAction::class)->update($owner, $plan, $this->planData($supplier, $store, $account, [['2026-10-20', '120000.0000']]));

        $this->actingAs($owner)->get(route('finance.monthly-situation.installments.show', $plan))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('plan.obligations.data.1.cancelled', true)
                ->where('plan.obligations.data.1.remaining', '0.0000')
                ->where('plan.obligations.data.1.amount', '60000.0000'));
    }

    public function test_next_due_date_skips_fully_paid_installments_in_the_plan_list_and_supplier_summary(): void
    {
        [$owner, $organization, $store, $account, $supplier] = $this->fixture();
        $plan = $this->plan($owner, $organization, $store, $account, $supplier);
        $this->pay($owner, $organization, $store, $account, $supplier, $plan->obligations->first(), '60000.0000');

        $this->actingAs($owner)->get(route('finance.monthly-situation.installments.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('plans.data.0.next_due_date', fn ($date) => str_starts_with((string) $date, '2026-11-20')));
        $summary = app(FinanceMonthlySituationService::class)->supplierSummary($organization, FinancePeriod::fromMonth('2026-10'), null);
        $this->assertNull($summary[0]['next_due_date']);
    }

    public function test_locked_by_plan_follows_the_plan_freeze(): void
    {
        [$owner, $organization, $store, $account, $supplier] = $this->fixture();
        $plan = $this->plan($owner, $organization, $store, $account, $supplier);
        $this->assertLocked($owner, $plan, false);

        // A payment on ANOTHER installment (November) freezes the whole plan, the October row included.
        $this->pay($owner, $organization, $store, $account, $supplier, $plan->obligations->last(), '100.0000');
        $this->assertLocked($owner, $plan, true);
    }

    public function test_an_instrument_freezes_the_plan_even_after_its_cancellation(): void
    {
        [$owner, $organization, $store, $account, $supplier] = $this->fixture();
        $plan = $this->plan($owner, $organization, $store, $account, $supplier);
        $instruments = app(ManageFinancePaymentInstrumentAction::class);
        $cheque = $instruments->create($owner, $plan->obligations->first(), ['type' => 'cheque', 'external_reference' => 'EXT-1', 'amount' => '100.0000', 'issue_date' => '2026-10-01', 'maturity_date' => '2026-10-20', 'financial_account_id' => $account->id, 'notes' => null]);
        $this->assertLocked($owner, $plan, true);

        // Mirrors the server: restructuring stays refused once any instrument was recorded.
        $instruments->cancel($owner, $cheque->fresh(), 'Chèque annulé');
        $this->assertLocked($owner, $plan, true);
    }

    private function assertLocked(User $owner, FinanceSupplierInstallmentPlan $plan, bool $locked): void
    {
        $this->actingAs($owner)->get(route('finance.monthly-situation.index', ['month' => '2026-10']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('obligations.data.0.supplier_installment_plan_id', $plan->id)
                ->where('obligations.data.0.locked_by_plan', $locked));
    }

    /** @return array{User, Organization, Store, FinancialAccount, Supplier} */
    private function fixture(): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $this->activate($owner, $organization, $store);
        $account = $this->createFinancialAccount($organization, ['type' => 'bank', 'code' => 'BANK-'.Str::random(5), 'accepted_methods' => ['bank_transfer', 'cheque']]);
        $supplier = new Supplier;
        $supplier->organization_id = $organization->id;
        $supplier->name = 'Fournisseur '.Str::random(4);
        $supplier->active = true;
        $supplier->save();

        return [$owner, $organization, $store, $account, $supplier];
    }

    private function plan(User $owner, Organization $organization, Store $store, FinancialAccount $account, Supplier $supplier): FinanceSupplierInstallmentPlan
    {
        return app(ManageFinanceSupplierInstallmentPlanAction::class)->create($owner, $organization, $this->planData($supplier, $store, $account, [['2026-10-20', '60000.0000'], ['2026-11-20', '60000.0000']]));
    }

    /**
     * @param  array<int, array{string, string}>  $rows
     * @return array<string, mixed>
     */
    private function planData(Supplier $supplier, Store $store, FinancialAccount $account, array $rows): array
    {
        return ['supplier_id' => $supplier->id, 'sales_order_procurement_id' => null, 'store_id' => $store->id, 'label' => 'Facture fournisseur', 'reference' => 'INV-77', 'agreed_total' => '120000.0000', 'currency_code' => 'MAD', 'planned_payment_method' => 'cheque', 'preferred_financial_account_id' => $account->id, 'notes' => null,
            'installments' => array_map(fn (array $row) => ['due_date' => $row[0], 'amount' => $row[1]], $rows)];
    }

    private function pay(User $owner, Organization $organization, Store $store, FinancialAccount $account, Supplier $supplier, FinanceObligation $obligation, string $amount): void
    {
        app(RecordFinanceOutgoingPaymentAction::class)->execute($owner, $organization, ['store_id' => $store->id, 'financial_account_id' => $account->id, 'supplier_id' => $supplier->id, 'beneficiary_name' => null, 'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => 'MAD', 'payment_date' => '2026-10-10', 'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(), 'allocations' => [['obligation_id' => $obligation->id, 'amount' => $amount]]]);
    }
}
