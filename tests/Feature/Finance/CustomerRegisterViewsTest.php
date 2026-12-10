<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/**
 * UX-R06 — the canonical customer register and its work views. A view only FILTERS the existing register: the figures stay the ones of
 * CustomerFinancialPositionService, "Tous" remains the default, and a customer whose figures cannot be shown is never read as zero.
 */
class CustomerRegisterViewsTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private FinancialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->account = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['cash', 'bank_transfer', 'card', 'cheque']]);
        $this->actingAs($this->owner);
    }

    private function order(Customer $customer, string $total, int $dueInDays, string $currency = 'MAD'): void
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => now()->subDays(30)->toDateString(), 'currency_code' => $currency]);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => now()->addDays($dueInDays)->toDateString()]);
    }

    private function advance(Customer $customer, string $amount): void
    {
        app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
            'financial_account_id' => $this->account->id, 'method' => 'bank_transfer', 'amount' => $amount, 'payment_date' => now()->toDateString(), 'allocations' => [],
        ], (string) Str::uuid());
    }

    /** @return list<string> */
    private function names(string $query): array
    {
        $page = $this->get('/finance/clients/comptes'.$query)->assertOk()->viewData('page');

        return array_column($page['props']['customers']['data'], 'display_name');
    }

    private function scenario(): void
    {
        $this->order($this->createCustomer($this->org, 'Retard'), '500.0000', -10);
        $this->order($this->createCustomer($this->org, 'Gros retard'), '9000.0000', -10);
        $this->order($this->createCustomer($this->org, 'Avenir'), '300.0000', 20);
        $this->advance($this->createCustomer($this->org, 'Avance'), '250.0000');
        $mixed = $this->createCustomer($this->org, 'Multi devises');
        $this->order($mixed, '100.0000', -3);
        $this->order($mixed, '100.0000', -3, 'EUR');
        $this->createCustomer($this->org, 'Calme');
    }

    public function test_all_is_the_default_and_lists_every_customer(): void
    {
        $this->scenario();

        $this->assertEqualsCanonicalizing(['Retard', 'Gros retard', 'Avenir', 'Avance', 'Multi devises', 'Calme'], $this->names(''));
        $this->assertEqualsCanonicalizing($this->names(''), $this->names('?view=all'));
    }

    public function test_overdue_view_lists_only_customers_with_an_overdue_amount_largest_first(): void
    {
        $this->scenario();

        $this->assertEqualsCanonicalizing(['Gros retard', 'Retard', 'Multi devises'], $this->names('?view=overdue'), 'a multi-currency customer is judged on its per-currency figures: overdue in MAD counts');
        $this->assertSame('Gros retard', $this->names('?view=overdue')[0], 'largest overdue first');
    }

    public function test_credits_view_lists_money_held_for_the_customer_never_netted_with_debt(): void
    {
        $this->scenario();

        $this->assertSame(['Avance'], $this->names('?view=credits'));
    }

    public function test_todo_view_keeps_customers_whose_figures_cannot_be_shown_and_hides_the_calm_ones(): void
    {
        $this->scenario();

        $todo = $this->names('?view=todo');

        $this->assertEqualsCanonicalizing(['Gros retard', 'Retard', 'Avance', 'Multi devises'], $todo);
        $this->assertNotContains('Calme', $todo);
        $this->assertNotContains('Avenir', $todo, 'a debt that is not yet due needs no action today');
    }

    public function test_an_unknown_view_is_refused_and_another_organizations_customers_never_appear(): void
    {
        $this->scenario();
        $stranger = User::factory()->create();
        $otherOrg = $this->createOrganization($stranger);
        $otherStore = $this->createStore($otherOrg, $stranger);
        $this->activate($stranger, $otherOrg, $otherStore);
        $intruder = $this->createCustomer($otherOrg, 'Intrus');
        $order = $this->createDraftOrder($stranger, $otherOrg, $otherStore, $intruder, ['sale_date' => now()->subDays(30)->toDateString()]);
        $this->addCustomLine($stranger, $order, ['unit_price_excl_tax' => '7000.0000']);
        app(ConfirmSalesOrderAction::class)->execute($stranger, $order);
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => now()->subDays(5)->toDateString()]);
        $this->actingAs($this->owner);
        $this->activate($this->owner, $this->org, $this->store);

        $this->get('/finance/clients/comptes?view=nonsense')->assertSessionHasErrors('view');
        $this->assertNotContains('Intrus', $this->names('?view=overdue'));
        $this->assertNotContains('Intrus', $this->names('?view=todo'));
    }
}
