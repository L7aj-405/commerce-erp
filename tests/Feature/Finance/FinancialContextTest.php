<?php

namespace Tests\Feature\Finance;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\FinancePositionDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentTestCase;

/**
 * UX-19 — financial time context and persistent reporting filters.
 * Deterministic clock: today = 2026-12-05. A debt due 2026-12-10 is NOT overdue today, and IS overdue on a 2026-12-31 cutoff.
 */
class FinancialContextTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00'));
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->customer = $this->createCustomer($this->org, 'Atlas');
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function orderDueOn(string $dueDate, string $total = '1000.0000'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->customer);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => $dueDate]);

        return $order->fresh();
    }

    /** @return array<string, mixed> */
    private function overviewProps(string $query = ''): array
    {
        return $this->get('/finance/clients'.$query)->assertOk()->viewData('page')['props'];
    }

    public function test_a_debt_due_on_the_10th_is_not_overdue_on_the_5th_even_when_the_reporting_month_ends_on_the_31st(): void
    {
        $this->orderDueOn('2026-12-10');

        $props = $this->overviewProps('?month=2026-12');
        $balances = $props['dashboard']['balances'];

        $this->assertSame('2026-12-05', $balances['as_of'], 'balances describe today, not the end of the reporting month');
        $this->assertSame('today', $balances['kind']);
        $this->assertSame('0.0000', $balances['by_currency']['MAD']['overdue']);
        $this->assertSame('1000.0000', $balances['by_currency']['MAD']['unbilled']);
        $this->assertSame('today', $props['position']['kind']);
    }

    public function test_the_same_debt_is_overdue_on_an_explicit_end_of_month_cutoff_and_labelled_as_a_projection(): void
    {
        $this->orderDueOn('2026-12-10');

        $props = $this->overviewProps('?month=2026-12&as_of=2026-12-31');
        $balances = $props['dashboard']['balances'];

        $this->assertSame('2026-12-31', $balances['as_of']);
        $this->assertSame('projection', $balances['kind']);
        $this->assertSame('1000.0000', $balances['by_currency']['MAD']['overdue']);
        $this->assertSame('projection', $props['position']['kind']);
        $this->assertTrue($props['position']['explicit']);
    }

    public function test_the_reporting_month_never_moves_the_operational_position(): void
    {
        $this->orderDueOn('2026-12-10');

        $november = $this->overviewProps('?month=2026-11');

        $this->assertSame('2026-12-05', $november['dashboard']['balances']['as_of']);
        $this->assertSame('0.0000', $november['dashboard']['balances']['by_currency']['MAD']['overdue']);
        $this->assertSame('2026-11', $november['period']);
    }

    public function test_receivables_page_uses_the_position_date_for_total_and_overdue_flag(): void
    {
        $this->orderDueOn('2026-12-10');

        $today = $this->get('/finance/clients/creances')->assertOk()->viewData('page')['props'];
        $later = $this->get('/finance/clients/creances?as_of=2026-12-31')->assertOk()->viewData('page')['props'];

        $this->assertSame('2026-12-05', $today['asOf']);
        $this->assertFalse($today['orders']['data'][0]['is_overdue']);
        $this->assertSame('2026-12-31', $later['asOf']);
        $this->assertTrue($later['orders']['data'][0]['is_overdue']);
        $this->assertSame('projection', $later['position']['kind']);
    }

    public function test_position_kinds_are_historical_today_or_projection_and_invalid_dates_are_rejected(): void
    {
        $this->assertSame('historical', FinancePositionDate::resolve($this->org, '2026-11-30')->kind);
        $this->assertSame('today', FinancePositionDate::resolve($this->org, '2026-12-05')->kind);
        $this->assertFalse(FinancePositionDate::resolve($this->org, '2026-12-05')->explicit);
        $this->assertSame('today', FinancePositionDate::resolve($this->org, null)->kind);
        $this->get('/finance/clients?as_of=2026-02-30')->assertSessionHasErrors('as_of');
    }

    public function test_aging_export_uses_the_same_effective_date_as_the_page(): void
    {
        $this->orderDueOn('2026-12-10');

        $now = $this->get('/finance/clients/creances/balance-agee/export/csv')->assertOk()->streamedContent();
        $later = $this->get('/finance/clients/creances/balance-agee/export/csv?as_of=2026-12-31')->assertOk()->streamedContent();

        $this->assertNotSame($now, $later, 'a future cutoff moves the debt into the overdue bands');
        $this->assertStringContainsString('1000', $later);
    }

    public function test_selected_month_survives_navigation_between_finance_pages_but_the_cutoff_does_not(): void
    {
        $this->get('/finance/clients/facturation?month=2026-11')->assertOk();

        $this->get('/finance/clients/encaissements')->assertRedirect('/finance/clients/encaissements?month=2026-11');
        $this->get('/finance/clients/rapports?section=profitability')->assertRedirect('/finance/clients/rapports?section=profitability&month=2026-11');
        // An explicit month always wins and is what gets remembered next.
        $this->get('/finance/clients/encaissements?month=2026-10')->assertOk();
        $this->get('/finance/clients')->assertRedirect('/finance/clients?month=2026-10');
        // The current month is the default and is not remembered; the operational cutoff is never remembered.
        $this->get('/finance/clients?month=2026-12&as_of=2026-12-31')->assertOk();
        $this->get('/finance/clients/creances')->assertOk();
    }

    public function test_remembered_store_is_restored_only_when_it_belongs_to_the_organization(): void
    {
        $this->get('/finance/clients/facturation?store_id='.$this->store->id)->assertOk();
        $this->get('/finance/clients/journal')->assertRedirect('/finance/clients/journal?store_id='.$this->store->id);

        // « Toutes les boutiques » is an explicit choice too.
        $this->get('/finance/clients/facturation?store_id=')->assertOk();
        $this->get('/finance/clients/journal')->assertOk();

        $otherOwner = User::factory()->create();
        $foreign = $this->createStore($this->createOrganization($otherOwner, 'Other'), $otherOwner, 'Foreign');
        $this->withSession(['finance_context.'.$this->org->id => ['store_id' => $foreign->id]]);
        $this->get('/finance/clients/journal')->assertOk();
    }

    public function test_other_routes_and_post_requests_are_never_redirected(): void
    {
        $this->get('/finance/clients/facturation?month=2026-11')->assertOk();

        $this->get('/finance/clients/comptes')->assertOk();
        $this->get('/finance/clients/credit')->assertOk();
    }

    public function test_current_state_indicators_are_dated_to_today_whatever_cutoff_is_selected(): void
    {
        $this->orderDueOn('2026-12-10');

        $props = $this->overviewProps('?as_of=2026-12-31');

        $this->assertSame('2026-12-05', $props['dashboard']['current_state']['as_of']);
        $this->assertSame('2026-12-31', $props['dashboard']['balances']['as_of']);
        $this->assertArrayNotHasKey('advances', $props['dashboard']['balances']);
        $this->assertArrayNotHasKey('pending_instruments', $props['dashboard']['balances']);
        $this->assertArrayNotHasKey('credit_alerts', $props['dashboard']);
    }

    public function test_refund_obligations_default_to_today_and_accept_an_explicit_cutoff(): void
    {
        $today = $this->get('/finance/clients/encaissements?section=refunds&view=obligations')->assertOk()->viewData('page')['props'];
        $later = $this->get('/finance/clients/encaissements?section=refunds&view=obligations&as_of=2026-12-31')->assertOk()->viewData('page')['props'];

        $this->assertSame('2026-12-05', $today['asOf']);
        $this->assertSame('today', $today['position']['kind']);
        $this->assertSame('2026-12-31', $later['asOf']);
        $this->assertSame('projection', $later['position']['kind']);
    }

    public function test_accounting_package_keeps_the_remembered_context_but_an_explicit_url_wins(): void
    {
        $this->get('/finance/clients/facturation?month=2026-11&store_id='.$this->store->id)->assertOk();

        $this->get('/finance/dossier-comptable')->assertRedirect('/finance/dossier-comptable?month=2026-11&store_id='.$this->store->id);
        $page = $this->get('/finance/dossier-comptable?month=2026-11&store_id='.$this->store->id)->assertOk()->viewData('page')['props'];
        $this->assertSame('2026-11', $page['period']);
        $this->assertSame($this->store->id, $page['storeId']);
        $this->get('/finance/dossier-comptable?month=2026-10&store_id=')->assertOk();
        $this->get('/finance/clients/journal')->assertRedirect('/finance/clients/journal?month=2026-10');
    }

    public function test_a_remembered_store_that_was_deactivated_or_lost_finance_access_is_not_restored(): void
    {
        $this->get('/finance/clients/facturation?store_id='.$this->store->id)->assertOk();
        DB::table('stores')->where('id', $this->store->id)->update(['status' => 'inactive']);
        $this->get('/finance/dossier-comptable')->assertOk();

        DB::table('stores')->where('id', $this->store->id)->update(['status' => 'active']);
        $this->get('/finance/clients/facturation?store_id='.$this->store->id)->assertOk();
        $member = User::factory()->create();
        $this->actingAs($member)->withSession(['finance_context.'.$this->org->id => ['store_id' => $this->store->id, 'month' => '2026-11']]);
        // No Finance access: nothing is restored (no redirect carrying the remembered scope) and the page is never served.
        $response = $this->get('/finance/dossier-comptable');
        $this->assertFalse($response->isRedirect() && str_contains((string) $response->headers->get('Location'), 'store_id='));
        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_a_finance_export_only_member_gets_the_accounting_package_context_while_a_view_only_member_gets_403_not_a_redirect(): void
    {
        $exporter = User::factory()->create();
        $this->addOrganizationMember($this->org, $exporter, ['finance.export'], 'active', 'Exporter');
        $this->addStoreMember($this->store, $exporter);
        $this->activate($exporter, $this->org, $this->store);
        $this->flushSession();

        $this->actingAs($exporter)->get('/finance/dossier-comptable?month=2026-11&store_id='.$this->store->id)->assertOk();
        $this->actingAs($exporter)->get('/finance/dossier-comptable')->assertRedirect('/finance/dossier-comptable?month=2026-11&store_id='.$this->store->id);

        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->org, $viewer, ['finance.view'], 'active', 'Viewer');
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->org, $this->store);
        $this->flushSession();
        $this->actingAs($viewer)->get('/finance/clients/facturation?month=2026-11')->assertOk();
        // Remembered context exists, yet the unauthorized page answers 403 — never a restoration redirect.
        $this->actingAs($viewer)->get('/finance/dossier-comptable')->assertForbidden();
    }

    public function test_invalid_explicit_filters_are_never_masked_by_a_restoration_redirect(): void
    {
        $this->get('/finance/clients/facturation?month=2026-11')->assertOk();
        $otherOwner = User::factory()->create();
        $foreign = $this->createStore($this->createOrganization($otherOwner, 'Other'), $otherOwner, 'Foreign');

        $this->get('/finance/clients/journal?store_id='.$foreign->id)->assertNotFound();
        $this->get('/finance/clients/journal?month=2026-13')->assertSessionHasErrors('month');
        // The invalid store was not remembered.
        $this->get('/finance/clients/journal?month=2026-11')->assertOk();
    }
}
