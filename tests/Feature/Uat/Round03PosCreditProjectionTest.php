<?php

namespace Tests\Feature\Uat;

use App\Actions\Finance\Customers\SaveCustomerFinancialTermsAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\CustomerCreditGuard;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PosTestCase;

/**
 * UAT-FIX-03 closure — POS credit control judges the exposure the customer is really left with once the checkout's verified
 * money is posted (cash / card / transfer; never a cheque), not the gross sale amount. The review step shows the same decision
 * before the irreversible confirmation (read-only preview); the checkout re-evaluates under lock and stays the authority.
 */
class Round03PosCreditProjectionTest extends PosTestCase
{
    private const EXCEEDED = 'Attention : le plafond de crédit de ce client est dépassé.';

    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private Customer $customer;

    private FinancialAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $this->activate($this->owner, $this->org, $this->store);
        $this->customer = $this->createCustomer($this->org, 'Client crédit');
        $this->cash = $this->createPosAccount($this->org, 'cash', 'POS-CASH', 'POS Cash');
        $this->actingAs($this->owner);
    }

    public function test_projection_helpers(): void
    {
        $this->assertSame('0.0000', CustomerCreditGuard::projectedIncrease('500.0000', '500.0000'));
        $this->assertSame('0.0000', CustomerCreditGuard::projectedIncrease('500.0000', '650.0000'), 'change is never credit');
        $this->assertSame('150.0000', CustomerCreditGuard::projectedIncrease('500.0000', '350.0000'));
        $this->assertSame('500.0000', CustomerCreditGuard::projectedIncrease('500.0000', '0'));
        $this->assertSame('300.0000', CustomerCreditGuard::checkoutSettlement([
            ['method' => 'cash', 'amount' => '100.0000'], ['method' => 'card', 'amount' => '150.0000'],
            ['method' => 'bank_transfer', 'amount' => '50.0000'], ['method' => 'cheque', 'amount' => '999.0000'],
        ]), 'a cheque can bounce: it never reduces the projected exposure');
    }

    public function test_a_fully_paid_sale_is_accepted_in_block_mode_even_above_the_limit(): void
    {
        $this->policy('block', '100.0000');
        $this->sell('500.0000', [$this->posPayment($this->cash, '500.0000')])->assertSessionHasNoErrors()->assertSessionMissing('credit_warning');
        $this->assertSame(1, $this->confirmedOrders());
    }

    public function test_a_partially_paid_sale_is_judged_on_the_unpaid_part(): void
    {
        $this->policy('block', '100.0000');
        $this->sell('500.0000', [$this->posPayment($this->cash, '450.0000')])->assertSessionHasNoErrors();
        $this->sell('500.0000', [$this->posPayment($this->cash, '400.0000')])->assertSessionHasErrors('order', 'already 50 owed + 100 = 150 > 100');
        $this->assertSame(1, $this->confirmedOrders());
    }

    public function test_exact_limit_boundary_and_one_centime_above(): void
    {
        $this->policy('warn', '100.0000');
        $this->sell('500.0000', [$this->posPayment($this->cash, '400.0000')])->assertSessionHasNoErrors()->assertSessionMissing('credit_warning');
        $this->sell('500.0000', [$this->posPayment($this->cash, '499.9900')])->assertSessionHasNoErrors()->assertSessionHas('credit_warning', self::EXCEEDED);
        $this->assertSame(2, $this->confirmedOrders(), 'warn never refuses');
    }

    public function test_an_unpaid_sale_and_existing_debt_still_count(): void
    {
        $this->policy('block', '100.0000');
        $this->sell('80.0000', [])->assertSessionHasNoErrors();
        $this->sell('500.0000', [$this->posPayment($this->cash, '470.0000')])->assertSessionHasErrors('order', '80 owed + 30 = 110 > 100');
        $this->sell('500.0000', [$this->posPayment($this->cash, '500.0000')])->assertSessionHasNoErrors('a fully paid sale adds nothing to the existing debt');
        $this->assertSame(2, $this->confirmedOrders());
    }

    public function test_a_cheque_tender_does_not_reduce_the_projected_exposure(): void
    {
        $this->policy('block', '100.0000');
        $cheques = $this->createPosAccount($this->org, 'cheque_clearing', 'POS-CHQ');
        $this->sell('500.0000', [$this->posPayment($cheques, '500.0000', ['method' => 'cheque', 'cash_received' => null, 'reference' => 'CHQ-1'])])
            ->assertSessionHasErrors('order');
        $this->assertSame(0, $this->confirmedOrders());
    }

    public function test_available_advances_are_deducted_only_when_the_organization_opts_in(): void
    {
        $this->policy('block', '100.0000');
        $bank = $this->createPosAccount($this->org, 'bank', 'BNK');
        $this->post(route('finance.clients.accounts.settlement.store', $this->customer), [
            'client_operation_id' => (string) Str::uuid(), 'financial_account_id' => $bank->id, 'method' => 'bank_transfer',
            'amount' => '300.0000', 'payment_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->sell('500.0000', [$this->posPayment($this->cash, '100.0000')])->assertSessionHasErrors('order', '400 > 100 without advances');
        $this->org->settings = array_replace_recursive($this->org->settings ?? [], ['customer_credit' => ['deduct_advances' => true]]);
        $this->org->save();
        $this->sell('500.0000', [$this->posPayment($this->cash, '100.0000')])->assertSessionHasNoErrors('400 - 300 advance = 100, at the limit');
    }

    public function test_a_financially_blocked_customer_keeps_its_restriction_even_when_paying_in_full(): void
    {
        $this->policy('warn', '100000.0000', status: 'blocked');
        $this->sell('50.0000', [$this->posPayment($this->cash, '50.0000')])->assertSessionHas('credit_warning', 'Attention : ce client est bloqué financièrement.');
    }

    public function test_the_review_preview_states_the_same_decision_without_side_effects(): void
    {
        $this->policy('block', '100.0000');
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse, $this->customer->id);
        // The cart endpoint takes whole units only (regex ^[1-9]\d*$), unlike the 4-decimal checkout payload.
        $this->postJson("/pos/drafts/{$draft->id}/lines", $this->posCustomLine(['unit_price_excl_tax' => '500.0000', 'quantity' => '1']))->assertOk();
        $draft->refresh();
        $this->assertSame('500.0000', (string) $draft->total_incl_tax, 'fixture: no tax');
        DB::table('customer_credit_exceptions')->insert(['organization_id' => $this->org->id, 'customer_id' => $this->customer->id,
            'authorized_amount' => '50.0000', 'reason' => 'Partielle', 'authorized_by_user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $audits = DB::table('audit_logs')->count();

        $this->postJson("/pos/drafts/{$draft->id}/credit-preview", ['payments' => []])->assertOk()
            ->assertJson(['status' => 'block', 'reason' => 'limit_exceeded', 'projected_increase' => '500.0000', 'exposure_after' => '500.0000', 'credit_limit' => '100.0000']);
        $this->postJson("/pos/drafts/{$draft->id}/credit-preview", ['payments' => [['method' => 'cash', 'amount' => '350.0000']]])->assertOk()
            ->assertJson(['status' => 'none', 'projected_increase' => '150.0000'], 'excess 50 covered by the exception: no warning, nothing consumed');
        $this->postJson("/pos/drafts/{$draft->id}/credit-preview", ['payments' => [['method' => 'cheque', 'amount' => '500.0000']]])->assertOk()
            ->assertJson(['status' => 'block']);
        $this->postJson("/pos/drafts/{$draft->id}/credit-preview", ['payments' => [['method' => 'card', 'amount' => '500.0000']]])->assertOk()
            ->assertJson(['status' => 'none', 'projected_increase' => '0.0000']);

        $this->assertNull(DB::table('customer_credit_exceptions')->value('consumed_at'), 'a preview never consumes an exception');
        $this->assertSame($audits, DB::table('audit_logs')->count(), 'a preview is never audited');
        $this->assertSame('draft', $draft->fresh()->status->value);

        $stranger = User::factory()->create();
        $other = $this->createOrganization($stranger, 'Autre');
        $this->activate($stranger, $other, $this->createStore($other, $stranger));
        $this->actingAs($stranger)->postJson("/pos/drafts/{$draft->id}/credit-preview", ['payments' => []])->assertNotFound();
    }

    private function policy(string $enforcement, string $limit, string $customerPolicy = 'block', string $status = 'normal'): void
    {
        $this->org->settings = array_replace_recursive($this->org->settings ?? [], ['customer_credit' => ['enforcement' => $enforcement]]);
        $this->org->save();
        app(SaveCustomerFinancialTermsAction::class)->execute($this->owner, $this->customer, [
            'credit_enabled' => true, 'credit_limit' => $limit, 'policy' => $customerPolicy, 'financial_status' => $status,
        ]);
    }

    /** @param list<array<string, mixed>> $payments */
    private function sell(string $amount, array $payments)
    {
        return $this->post(route('pos.sales.store'), $this->posPayload(
            $this->warehouse, [$this->posCustomLine(['unit_price_excl_tax' => $amount])], ['customer_id' => $this->customer->id, 'payments' => $payments],
        ));
    }

    private function confirmedOrders(): int
    {
        return SalesOrder::query()->where('organization_id', $this->org->id)->where('status', 'confirmed')->count();
    }
}
