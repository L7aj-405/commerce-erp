<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\ManageCustomerOpeningBalanceAction;
use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceReportTrends;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/** UX-R09 — report trends, per-currency receipts, opening balances beside the aging report. */
class ReportingWorkspaceTest extends PaymentTestCase
{
    private Organization $org;

    private Store $store;

    private User $owner;

    private FinancialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->account = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['cash']]);
        $this->actingAs($this->owner);
    }

    private function trends(): array
    {
        return app(FinanceReportTrends::class)->build($this->org->fresh(), FinancePeriod::current($this->org), null);
    }

    private function confirmedOrder(string $amount, string $currency): void
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->createCustomer($this->org, 'C '.$currency), ['sale_date' => now()->toDateString(), 'currency_code' => $currency]);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $amount, 'tax_rate' => '0.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $order);
    }

    public function test_trends_cover_six_months_and_split_receipts_per_currency(): void
    {
        $euro = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['cash'], 'currency_code' => 'EUR', 'name' => 'EUR', 'code' => 'EUR']);
        $customer = $this->createCustomer($this->org, 'Atlas');
        foreach ([[$this->account, '300.0000'], [$euro, '40.0000']] as [$account, $amount]) {
            app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
                'financial_account_id' => $account->id, 'method' => 'cash', 'amount' => $amount, 'payment_date' => now()->toDateString(),
            ], (string) Str::uuid());
        }
        $this->confirmedOrder('100.0000', 'MAD');

        $trends = $this->trends();

        $this->assertCount(6, $trends['months']);
        $this->assertSame('MAD', $trends['commercial_currency']);
        $this->assertSame('40.0000', end($trends['receipts']['EUR'])['net']);
        $this->assertSame('300.0000', end($trends['receipts']['MAD'])['net']);
        $this->assertSame('0.0000', $trends['receipts']['MAD'][0]['gross']);
    }

    public function test_commercial_totals_are_not_consolidated_across_currencies(): void
    {
        $this->confirmedOrder('100.0000', 'MAD');
        $this->confirmedOrder('100.0000', 'EUR');

        $trends = $this->trends();

        $this->assertNull($trends['commercial_currency']);
        $this->assertNull(end($trends['months'])['sales'], 'never a MAD + EUR sum');
    }

    public function test_reports_page_defers_the_trends_and_the_aging_report_states_opening_debt_apart(): void
    {
        app(ManageCustomerOpeningBalanceAction::class)->record($this->owner, $this->createCustomer($this->org, 'Historique'), [
            'effective_date' => now()->subMonth()->toDateString(), 'amount' => '250.0000', 'currency_code' => 'MAD', 'reference' => 'OUV-1', 'reason' => 'Reprise',
        ]);

        $this->assertArrayNotHasKey('trends', $this->get('/finance/clients/rapports')->assertOk()->viewData('page')['props']);
        $aging = $this->get('/finance/clients/creances?section=aging')->assertOk()->viewData('page')['props'];

        $this->assertSame(['MAD' => '250.0000'], $aging['openingByCurrency']);
        $this->assertSame([], (array) $aging['aging']['totals']);
    }
}
