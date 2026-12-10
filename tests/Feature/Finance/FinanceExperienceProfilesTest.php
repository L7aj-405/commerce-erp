<?php

namespace Tests\Feature\Finance;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Settings\UpdateFinanceExperienceAction;
use App\Models\User;
use App\Services\Finance\Experience\FinanceFeatureRegistry;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\InvoiceRegisterTestCase;

/**
 * UX-R13 — one financial engine behind every feature level: the same records give the same figures and the same exports,
 * hidden views stay reachable for those who may open them, and the level never grants anything.
 */
class FinanceExperienceProfilesTest extends InvoiceRegisterTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function month(): void
    {
        $euro = $this->createFinancialAccount($this->org, ['name' => 'Banque EUR', 'code' => 'BQEUR', 'currency_code' => 'EUR']);
        foreach ([['34650.0000', 'MAD', $this->cash, '10000.0000'], ['2500.0000', 'EUR', $euro, '700.0000']] as [$amount, $currency, $account, $paid]) {
            $customer = $this->createCustomer($this->org, "Client {$currency}");
            $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => '2026-11-05', 'currency_code' => $currency]);
            $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $amount]);
            $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
            $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order));
            $this->alter($invoice, ['invoice_number' => 'F-'.Str::random(8), 'invoice_date' => '2026-11-10', 'due_date' => '2026-11-15']);
            $this->recordPayment($this->owner, $order, $account, $paid, ['payment_date' => '2026-11-25']);
        }
    }

    private function level(?string $profile, ?string $base = null, ?array $features = null): void
    {
        if ($profile === null) {
            DB::table('organizations')->where('id', $this->org->id)->update(['finance_experience_profile' => null]);

            return;
        }
        app(UpdateFinanceExperienceAction::class)->execute($this->owner, $this->org, $profile, $base, $features, null);
    }

    /** Page props without what is about the session or the level itself. */
    private function props(string $url, ?User $actor = null): array
    {
        $props = [];
        $this->actingAs($actor ?? $this->owner)->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return array_diff_key($props, array_flip(['financeExperience', 'notifications', 'flash', 'errors', 'auth', 'tenant', 'features', 'sandbox']));
    }

    private function download(string $url): string
    {
        return $this->actingAs($this->owner)->get($url)->assertOk()->streamedContent();
    }

    public function test_every_level_shows_the_same_figures_and_exports_the_same_files(): void
    {
        $this->month();
        $pages = [
            '/finance?month=2026-11', '/finance/clients?month=2026-11', '/finance/clients/comptes',
            '/finance/clients/creances?section=aging', '/finance/clients/facturation?month=2026-11', '/finance/clients/encaissements?month=2026-11',
            '/finance/clients/rapports?month=2026-11&section=profitability', '/finance/situation-fin-de-mois?month=2026-11',
            '/finance/espaces/activite?month=2026-11', '/finance/espaces/tresorerie?month=2026-11', '/financial-accounts',
        ];
        $exports = [
            '/finance/clients/creances/balance-agee/export/csv?month=2026-11', '/finance/clients/journal/export/csv?month=2026-11',
            '/finance/clients/rapports/rentabilite/export/csv?month=2026-11', '/finance/clients/comptes/export/csv',
        ];
        $snapshot = fn () => [
            'pages' => array_combine($pages, array_map(fn (string $url) => $this->props($url), $pages)),
            'exports' => array_combine($exports, array_map(fn (string $url) => $this->download($url), $exports)),
            'balances' => DB::table('payments')->orderBy('id')->get(['id', 'amount', 'currency_code', 'status'])->toJson(),
        ];

        $reference = $snapshot();
        foreach ([['essential'], ['standard'], ['advanced'], ['custom', 'essential', [...FinanceFeatureRegistry::preset('essential'), 'fin.reports.profitability']]] as $choice) {
            $this->level(...$choice);
            $current = $snapshot();
            foreach ($pages as $url) {
                $this->assertEquals($reference['pages'][$url], $current['pages'][$url], "{$choice[0]}: {$url}");
            }
            $this->assertSame($reference['exports'], $current['exports'], "{$choice[0]}: exports");
            $this->assertSame($reference['balances'], $current['balances']);
        }
    }

    public function test_hidden_views_stay_open_to_authorized_members_and_opening_them_changes_nothing(): void
    {
        $this->month();
        $this->level('essential');
        $before = DB::table('organizations')->where('id', $this->org->id)->first(['finance_experience_profile', 'finance_experience_config']);
        $hidden = [
            '/finance/clients/creances?section=aging', '/finance/clients/creances?section=forecasts', '/finance/clients/creances?section=reminders',
            '/finance/clients/credit', '/finance/clients/journal', '/finance/clients/instruments', '/finance/clients/rapports?section=profitability',
            '/finance/situation-fin-de-mois/echeanciers-fournisseurs',
        ];
        $outsider = $this->member(['sales_orders.view']);

        foreach ($hidden as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk();
            $this->actingAs($outsider)->get($url)->assertForbidden();
        }
        $this->assertEquals($before, DB::table('organizations')->where('id', $this->org->id)->first(['finance_experience_profile', 'finance_experience_config']));
    }

    public function test_the_activity_workspace_reconciles_with_the_monthly_figures_per_currency(): void
    {
        $this->month();
        $props = $this->props('/finance/espaces/activite?month=2026-11');
        $situation = app(FinanceMonthlyReportService::class)->situation($this->org, FinancePeriod::fromMonth('2026-11'), null);

        foreach (['ventes_nettes', 'facturation', 'avoirs', 'encaissements', 'remboursements', 'net_encaisse'] as $figure) {
            $this->assertSame($situation[$figure], $props['current'][$figure], $figure);
        }
        $this->assertSame(['EUR' => '700.0000', 'MAD' => '10000.0000'], $props['current']['net_encaisse']);
        $this->assertSame(['EUR', 'MAD'], array_column($props['trend'], 'currency'));
    }

    public function test_the_treasury_workspace_shows_only_what_the_member_may_see(): void
    {
        $this->month();

        $full = $this->props('/finance/espaces/tresorerie?month=2026-11');
        $this->assertSame(['EUR' => '700.0000', 'MAD' => '10000.0000'], array_map(fn (array $f) => $f['net'], $full['flows']['receipts']));
        $this->assertNotNull($full['obligations']);

        $accountsOnly = $this->props('/finance/espaces/tresorerie', $this->member(['financial_accounts.view']));
        $this->assertNotNull($accountsOnly['accounts']);
        $this->assertNull($accountsOnly['flows']['receipts']);
        $this->assertNull($accountsOnly['flows']['disbursements']);
        $this->assertNull($accountsOnly['obligations']);
        $this->assertNull($accountsOnly['estimate']);

        $this->actingAs($this->member(['financial_accounts.view']))->get('/finance/espaces/activite')->assertForbidden();
        $this->actingAs($this->member(['sales_orders.view']))->get('/finance/espaces/tresorerie')->assertForbidden();
    }

    public function test_workspaces_never_show_another_organization(): void
    {
        $this->month();
        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner);
        $this->activate($otherOwner, $other);

        $activity = $this->props('/finance/espaces/activite?month=2026-11', $otherOwner);
        $this->assertSame('0.0000', $activity['current']['ventes_nettes']);
        $this->assertSame([], $activity['trend']);
        $this->assertSame([], $this->props('/finance/espaces/tresorerie?month=2026-11', $otherOwner)['accounts']['rows']);
    }

    public function test_every_registry_permission_exists(): void
    {
        $known = DB::table('permissions')->pluck('key')->all();
        foreach (FinanceFeatureRegistry::ids() as $id) {
            $this->assertSame([], array_values(array_diff(FinanceFeatureRegistry::permissions($id), $known)), $id);
        }
    }
}
