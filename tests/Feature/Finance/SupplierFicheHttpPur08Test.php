<?php

namespace Tests\Feature\Finance;

use App\Models\FinanceOutgoingPayment;
use App\Models\FinanceOutgoingPaymentAllocation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Procurement\Pur07TestCase;

/** PUR-08 T04/T05: the finance tabs of the supplier fiche, the advance endpoints, the invoice fiche PDF, the duplicate warning. */
class SupplierFicheHttpPur08Test extends Pur07TestCase
{
    use SupplierMoneyFixturesPur08;

    protected function setUp(): void
    {
        parent::setUp();
        $this->confirm($this->owner);
    }

    public function test_the_endpoint_records_an_advance_without_allocations(): void
    {
        $this->postAdvance('500')->assertRedirect();

        $advance = FinanceOutgoingPayment::query()->sole();
        $this->assertTrue($advance->is_advance);
        $this->assertSame('posted', $advance->status->value);
        $this->assertSame($this->store->id, (int) $advance->store_id);
        $this->assertSame('500.0000', $this->available($advance));
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
    }

    public function test_an_immediate_allocation_must_settle_a_debt_of_the_same_supplier(): void
    {
        $foreign = $this->manual('300', ['supplier_id' => null, 'beneficiary_name' => 'Bailleur']);
        $this->postAdvance('500', [['obligation_id' => $foreign->id, 'amount' => '300']])->assertStatus(422)->assertJsonValidationErrors('allocations');
        $this->assertDatabaseCount('finance_outgoing_payments', 0);

        $own = $this->manual('300');
        $this->postAdvance('500', [['obligation_id' => $own->id, 'amount' => '300']])->assertRedirect();
        $this->assertSame('200.0000', $this->available(FinanceOutgoingPayment::query()->sole()));
    }

    public function test_an_advance_is_allocated_and_de_allocated_through_the_endpoints(): void
    {
        $this->postAdvance('500')->assertRedirect();
        $advance = FinanceOutgoingPayment::query()->sole();
        $obligation = $this->manual('800');

        $this->postJson(route('finance.supplier-advances.allocate', $advance->id), [
            'effective_date' => self::TODAY, 'allocations' => [['obligation_id' => $obligation->id, 'amount' => '500']],
        ])->assertRedirect();
        $allocation = FinanceOutgoingPaymentAllocation::query()->sole();
        $this->assertSame('0.0000', $this->available($advance));
        $this->assertDecimal('500.0000', $this->values($obligation)['paid']);

        $this->postJson(route('finance.supplier-advances.deallocate', [$advance->id, $allocation->id]), ['reason' => 'Mauvaise échéance'])
            ->assertRedirect();
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
        $this->assertSame('500.0000', $this->available($advance));
    }

    public function test_without_the_permissions_the_endpoints_and_the_tabs_are_refused(): void
    {
        $member = $this->member(['suppliers.view']);

        $this->actingAs($member)->postAdvance('500')->assertForbidden();
        foreach (['statement', 'aging', 'advances', 'credits'] as $tab) {
            $this->actingAs($member)->get(route('procurement.suppliers.show', [$this->supplier->id, 'tab' => $tab]))->assertForbidden();
        }
        $this->actingAs($member)->get(route('procurement.suppliers.show', $this->supplier->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('finance.statement', false)->where('finance.pay', false)->where('financeTab', null));
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    public function test_another_organizations_supplier_and_advance_are_not_found(): void
    {
        $this->postAdvance('500')->assertRedirect();
        $advance = FinanceOutgoingPayment::query()->sole();

        $other = User::factory()->create();
        $organization = $this->createOrganization($other, 'Autre');
        $this->activate($other, $organization, $this->createStore($organization, $other));
        $this->confirm($other);

        $this->actingAs($other)->postAdvance('500')->assertNotFound();
        $this->actingAs($other)->postJson(route('finance.supplier-advances.allocate', $advance->id), [
            'allocations' => [['obligation_id' => 1, 'amount' => '1']],
        ])->assertNotFound();
        $this->assertDatabaseCount('finance_outgoing_payments', 1);
    }

    public function test_the_statement_tab_only_shows_the_stores_of_the_viewer(): void
    {
        $second = $this->createStore($this->organization, $this->owner, 'Second');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->manual('100', ['store_id' => $this->store->id, 'label' => 'Magasin A']);
        $this->manual('200', ['store_id' => $second->id, 'label' => 'Magasin B']);
        $member = $this->member(['suppliers.view', 'finance.monthly_situation.view', 'supplier_invoices.view']);

        $url = route('procurement.suppliers.show', [$this->supplier->id, 'tab' => 'statement']);
        $this->actingAs($member)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('financeTab.key', 'statement')
            ->has('financeTab.data.rows', 1)
            ->where('financeTab.data.rows.0.label', 'Magasin A')
            ->where('financeTab.data.closing', '100.0000'));
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('financeTab.data.rows', 2)
            ->where('financeTab.data.closing', '300.0000'));

        // A store the member does not belong to cannot receive their advance either.
        $payer = $this->member(['finance.outgoing_payments.manage']);
        $this->confirm($payer);
        $this->actingAs($payer)->postAdvance('50', [], $second)->assertForbidden();
    }

    public function test_the_invoice_fiche_is_a_pdf_for_a_viewer_only(): void
    {
        $invoice = $this->approvedInvoice($this->received('10'), '10');
        $url = route('finance.supplier-invoices.pdf', $invoice->id);

        $this->actingAs($this->owner)->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->member(['suppliers.view']))->get($url)->assertForbidden();
    }

    public function test_a_manual_debt_that_looks_like_an_invoice_is_recorded_only_after_confirmation(): void
    {
        $invoiced = $this->obligationOf($this->approvedInvoice($this->received('10'), '10'));
        $data = $this->manualData('1200', ['due_date' => $invoiced->due_date->toDateString()]);
        $count = fn () => DB::table('finance_obligations')->count();
        $before = $count();

        $this->actingAs($this->owner)->postJson(route('finance.monthly-situation.obligations.store'), $data)
            ->assertStatus(422)->assertJsonValidationErrors('duplicate_warning');
        $this->assertSame($before, $count());

        $this->actingAs($this->owner)->postJson(route('finance.monthly-situation.obligations.store'), $data + ['confirm_duplicate' => true])
            ->assertRedirect();
        $this->assertSame($before + 1, $count());
    }

    private function confirm(User $user): void
    {
        $this->actingAs($user)->postJson(route('security.confirm.password'), ['password' => 'password'])->assertOk();
    }

    /** A member of the first store only. @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Rôle '.Str::random(6));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }

    /** @param list<array<string, mixed>> $allocations */
    private function postAdvance(string $amount, array $allocations = [], ?Store $store = null)
    {
        return $this->postJson(route('finance.supplier-advances.store'), [
            'supplier_id' => $this->supplier->id, 'store_id' => ($store ?? $this->store)->id, 'financial_account_id' => $this->account()->id,
            'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => 'MAD', 'payment_date' => self::TODAY,
            'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(), 'allocations' => $allocations,
        ]);
    }
}
