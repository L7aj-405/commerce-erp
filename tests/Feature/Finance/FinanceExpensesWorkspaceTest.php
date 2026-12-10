<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PaymentTestCase;

/** GF-04/05: the expenses & disbursements register, without the month-end closing panels. */
class FinanceExpensesWorkspaceTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withFreshAuthentication();
        [$this->owner, $this->org, $this->store] = $this->paymentFixture('100.0000');
        $this->activate($this->owner, $this->org, $this->store);
    }

    private function obligation(string $category, string $label, string $amount, string $currency = 'MAD', ?string $beneficiary = 'Atlas Fournitures', ?string $due = null): void
    {
        app(ManageFinanceObligationAction::class)->create($this->owner, $this->org, [
            'store_id' => null, 'category' => $category, 'label' => $label, 'supplier_id' => null, 'beneficiary_name' => $beneficiary,
            'reference' => null, 'due_date' => $due ?? now()->toDateString(), 'planned_amount' => $amount, 'currency_code' => $currency,
            'planned_payment_method' => 'bank_transfer', 'preferred_financial_account_id' => null, 'notes' => null,
        ]);
    }

    public function test_the_register_opens_in_expenses_view_with_suppliers_and_categories(): void
    {
        $this->obligation('supplier', 'Facture A', '800.0000');
        $this->obligation('rent', 'Loyer', '2000.0000', beneficiary: 'Bailleur');

        $this->actingAs($this->owner)->get(route('finance.expenses'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Finance/MonthlySituation')->where('view', 'expenses')
            ->where('kpis.planned', '2800.0000')->where('kpis.remaining', '2800.0000')
            ->has('supplierSummary', 2)->has('categories')->has('financialAccounts'));
    }

    public function test_the_month_end_page_keeps_its_own_view(): void
    {
        $this->actingAs($this->owner)->get(route('finance.monthly-situation.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('view', 'closing')->where('supplierSummary', []));
    }

    public function test_it_needs_the_month_end_permission_and_exposes_nothing_otherwise(): void
    {
        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->org, $viewer, ['finance.view'], 'active', 'R'.Str::random(5));
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->org, $this->store);

        $this->actingAs($viewer)->get(route('finance.expenses'))->assertForbidden();
    }

    public function test_currencies_are_listed_per_supplier_never_summed(): void
    {
        $this->obligation('supplier', 'MAD invoice', '100.0000');
        $this->obligation('supplier', 'EUR invoice', '50.0000', 'EUR');

        $this->actingAs($this->owner)->get(route('finance.expenses'))->assertInertia(fn (Assert $page) => $page
            ->where('kpis.planned', ['EUR' => '50.0000', 'MAD' => '100.0000'])->has('supplierSummary', 2));
    }

    public function test_overdue_headline_matches_the_supplier_table_and_the_overview(): void
    {
        $this->obligation('rent', 'Loyer', '4500.0000', beneficiary: 'Bailleur', due: now()->startOfMonth()->toDateString());
        $this->travelTo(now()->startOfMonth()->addDays(10));

        $this->actingAs($this->owner)->get(route('finance.expenses'))->assertInertia(fn (Assert $page) => $page
            ->where('overdueNow', '4500.0000')->where('supplierSummary.0.overdue', '4500.0000'));
        $this->actingAs($this->owner)->get(route('finance.index'))->assertInertia(fn (Assert $page) => $page
            // Rent is an operating charge: overdue in the charges group, never in the supplier debt.
            ->where('overview.positions.suppliers.suppliers.overdue', '0.0000')
            ->where('overview.positions.suppliers.charges.overdue', '4500.0000'));
    }
}
