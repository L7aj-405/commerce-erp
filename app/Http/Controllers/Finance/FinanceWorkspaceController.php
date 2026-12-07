<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\ActiveTenantContext;
use App\Services\Finance\CustomerFinanceDashboard;
use App\Services\Finance\FinanceAccessGuard;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinanceMonthlySituationService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceTreasuryForecastService;
use App\Services\Finance\FinancialAccountBalanceService;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UX-R13: two simplified workspaces over the existing engines. Every figure comes from the service behind the detailed
 * page it links to; nothing is recalculated, converted or estimated here. (The third workspace, « Situation des
 * clients », is the existing customer account register.)
 */
class FinanceWorkspaceController extends Controller
{
    /** Activité mensuelle & Comptabilité: what was sold, invoiced and received, and the accountant's documents. */
    public function activity(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceMonthlyReportService $report, CustomerFinanceDashboard $dashboard): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $period = $this->period($request, $organization);
        $store = $guard->resolveStore($organization, $request->query('store_id'));
        $previous = FinancePeriod::fromMonth($period->start->copy()->subMonthNoOverflow()->format('Y-m'));
        $figures = fn (FinancePeriod $p) => array_intersect_key($report->situation($organization, $p, $store), array_flip(['ventes_nettes', 'facturation', 'facturation_brute', 'avoirs', 'encaissements', 'remboursements', 'net_encaisse']));

        return Inertia::render('Finance/Workspaces/Activity', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'storeId' => $store?->getKey(),
            'stores' => $this->stores($organization),
            'current' => $figures($period),
            'previous' => $figures($previous),
            'advances' => $dashboard->unallocatedReceipts($organization, $store, $period),
            'trend' => $dashboard->monthlyTrend($organization, $period, $store),
            'can' => ['export' => $request->user()->hasPermission($organization, 'finance.export')],
        ]);
    }

    /** Trésorerie & Dépenses: money on the accounts, what moved this month, and what is still to pay. */
    public function treasury(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinancialAccountBalanceService $balances, FinanceMonthlyReportService $report, FinanceMonthlySituationService $situation, FinanceTreasuryForecastService $treasury): Response
    {
        $organization = $context->organizationOrFail();
        $user = $request->user();
        $can = [
            'accounts' => $user->hasPermission($organization, 'financial_accounts.view'),
            'obligations' => $user->hasPermission($organization, 'finance.monthly_situation.view'),
            'receipts' => $user->hasPermission($organization, 'finance.view'),
        ];
        abort_unless($can['accounts'] || $can['obligations'], 403);
        $period = $this->period($request, $organization);

        $position = $can['accounts'] ? $balances->organizationPosition($organization, FinancePeriod::businessToday($organization)) : null;
        $forecast = $can['obligations'] ? $treasury->forecast($organization, $period, null) : null;

        return Inertia::render('Finance/Workspaces/Treasury', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'accounts' => $position === null ? null : [
                'as_of' => $position['as_of'],
                'rows' => $position['accounts'],
                'available' => $this->available($position['accounts']),
                'unconfigured' => $position['unconfigured_count'],
            ],
            // Actual money of the month: customer receipts and refunds (finance.view), outgoing payments (month-end permission).
            'flows' => [
                'receipts' => $can['receipts'] ? $report->receiptFlowsByCurrency($organization, $period, null) : null,
                'disbursements' => $can['obligations'] ? $this->disbursements($organization->getKey(), $period) : null,
            ],
            'obligations' => $can['obligations'] ? [
                'kpis' => array_intersect_key($situation->kpis($organization, $period, null), array_flip(['planned', 'paid', 'remaining', 'overdue'])),
                'byCategory' => $situation->remainingByCategory($organization, $period, null),
            ] : null,
            // An ESTIMATE, kept apart from the balances: expected collections entered by hand and obligations still due.
            'estimate' => $forecast === null || $forecast['mode'] === 'historical' ? null
                : array_intersect_key($forecast, array_flip(['expected', 'remaining_outflows', 'projected'])),
            'can' => $can,
        ]);
    }

    private function period(Request $request, $organization): FinancePeriod
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'store_id' => ['nullable', 'integer']]);

        return $request->query('month') ? FinancePeriod::fromMonth($request->query('month')) : FinancePeriod::current($organization);
    }

    private function stores($organization)
    {
        return Store::query()->where('organization_id', $organization->getKey())->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code']);
    }

    /** @return array<string, string> per currency, only where every account of that currency has an opening position */
    private function available(array $accounts): array
    {
        $totals = [];
        $incomplete = [];
        foreach ($accounts as $account) {
            $currency = $account['currency_code'];
            if (! $account['configured']) {
                $incomplete[$currency] = true;

                continue;
            }
            $totals[$currency] = Decimal::add($totals[$currency] ?? '0.0000', $account['balance']);
        }

        return array_diff_key($totals, $incomplete);
    }

    /** @return array<string, string> posted outgoing payments dated in the month, per currency */
    private function disbursements(int $organizationId, FinancePeriod $period): array
    {
        return DB::table('finance_outgoing_payments')->where('organization_id', $organizationId)->where('status', 'posted')
            ->whereDate('payment_date', '>=', $period->start->toDateString())->whereDate('payment_date', '<=', $period->end->toDateString())
            ->groupBy('currency_code')->orderBy('currency_code')->select('currency_code')->selectRaw('ROUND(SUM(amount), 4) as total')->get()
            ->mapWithKeys(fn ($row) => [$row->currency_code => Decimal::normalize((string) $row->total)])->all();
    }
}
