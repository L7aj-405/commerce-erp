<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\ManageCustomerInstrumentAction;
use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/** UX-R07 — the Paiements workspace: per-currency flows, filtered totals, available advances, instrument lifecycle, currency-safe preview. */
class PaymentsWorkspaceTest extends PaymentTestCase
{
    private Organization $org;

    private Store $store;

    private User $owner;

    private FinancialAccount $account;

    private FinancialAccount $euro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $methods = ['cash', 'bank_transfer', 'card', 'cheque'];
        $this->account = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => $methods]);
        $this->euro = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => $methods, 'currency_code' => 'EUR', 'name' => 'Banque EUR', 'code' => 'BQ-EUR']);
        $this->actingAs($this->owner);
    }

    private function order(Customer $customer, string $amount, string $currency = 'MAD'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => now()->toDateString(), 'currency_code' => $currency]);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $amount, 'tax_rate' => '0.0000']);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    private function pay(Customer $customer, FinancialAccount $account, string $amount, array $allocations = []): void
    {
        app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
            'financial_account_id' => $account->id, 'method' => 'cash', 'amount' => $amount, 'payment_date' => now()->toDateString(), 'allocations' => $allocations,
        ], (string) Str::uuid());
    }

    private function props(string $url): array
    {
        return $this->get($url)->assertOk()->viewData('page')['props'];
    }

    public function test_month_flows_and_filtered_totals_are_per_currency_and_never_summed(): void
    {
        $customer = $this->createCustomer($this->org, 'Atlas');
        $this->pay($customer, $this->account, '300.0000');
        $this->pay($customer, $this->euro, '40.0000');

        $props = $this->props('/finance/encaissements');

        $this->assertSame('300.0000', $props['flows']['MAD']['gross']);
        $this->assertSame('40.0000', $props['flows']['EUR']['gross']);
        $this->assertSame('40.0000', $props['flows']['EUR']['net']);
        $this->assertSame(['EUR' => '40.0000', 'MAD' => '300.0000'], collect($props['registerTotals']['gross_by_currency'])->sortKeys()->all());
        $this->assertSame([], $props['previousFlows'], 'nothing last month: no invented base');

        $filtered = $this->props('/finance/encaissements?financial_account_id='.$this->euro->id);
        $this->assertSame(['EUR' => '40.0000'], $filtered['registerTotals']['gross_by_currency'], 'filtered totals follow the filtered rows');
        $this->assertSame('300.0000', $filtered['flows']['MAD']['gross'], 'the month summary is the broader, unfiltered scope');
    }

    public function test_available_advances_are_totalled_per_currency_over_the_filtered_register(): void
    {
        $customer = $this->createCustomer($this->org, 'Atlas');
        $order = $this->order($customer, '100.0000');
        $this->pay($customer, $this->account, '150.0000', [['sales_order_id' => $order->id, 'amount' => '100.0000']]);
        $this->pay($customer, $this->euro, '25.0000');

        $available = collect($this->props('/finance/clients/avances')['available'])->pluck('total', 'currency_code')->all();

        $this->assertSame(['EUR' => '25.0000', 'MAD' => '50.0000'], $available);
        $this->assertSame([], $this->props('/finance/clients/avances?status=allocated')['available']);
    }

    public function test_automatic_allocation_preview_never_crosses_currencies(): void
    {
        $customer = $this->createCustomer($this->org, 'Sahara');
        $mad = $this->order($customer, '100.0000');
        $eur = $this->order($customer, '100.0000', 'EUR');

        $preview = $this->postJson("/finance/clients/comptes/{$customer->id}/reglement/apercu", ['amount' => '500.0000', 'currency_code' => 'EUR'])->assertOk()->json();

        $this->assertSame([$eur->id], array_column($preview['allocations'], 'sales_order_id'));
        $this->assertSame('400.0000', $preview['advance']);
        $this->assertNotSame($mad->id, $eur->id);
    }

    public function test_the_instrument_lifecycle_strip_covers_every_state_whatever_is_displayed(): void
    {
        $customer = $this->createCustomer($this->org, 'Chèques');
        $receive = fn (string $number) => app(ManageCustomerInstrumentAction::class)->receive($this->owner, $customer, [
            'type' => 'cheque', 'instrument_number' => $number, 'issuing_bank' => 'BMCE', 'amount' => '200.0000', 'received_date' => now()->toDateString(), 'financial_account_id' => $this->account->id,
        ], (string) Str::uuid());
        $receive('CHQ-1');
        app(ManageCustomerInstrumentAction::class)->transition($this->owner, $receive('CHQ-2'), 'cancelled', now()->toDateString(), 'Erreur');

        $props = $this->props('/finance/clients/instruments?section=cashed');

        $this->assertSame([], $props['instruments']['data']);
        $this->assertSame(['cancelled' => 1, 'received' => 1], collect($props['lifecycle'])->pluck('count', 'state')->sortKeys()->all());
        $this->assertSame([], $this->props('/finance/encaissements')['flows'], 'a pending instrument is not money received');
    }
}
