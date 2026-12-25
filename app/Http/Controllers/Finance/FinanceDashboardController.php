<?php

namespace App\Http\Controllers\Finance;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\Store;
use App\Services\ActiveTenantContext;
use App\Services\Finance\CurrencyTotals;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\CustomerCollectionForecast;
use App\Services\Finance\CustomerFinanceDashboard;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\CustomerReminderTemplates;
use App\Services\Finance\Export\InvoiceRegisterColumns;
use App\Services\Finance\Export\UnbilledOrderColumns;
use App\Services\Finance\FinanceAccessGuard;
use App\Services\Finance\FinanceBillingReconciliation;
use App\Services\Finance\FinanceCaEncaisseService;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinanceDocumentContext;
use App\Services\Finance\FinanceInvoiceReadModel;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinanceOverviewService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinancePositionDate;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\FinanceRefundOrigins;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Services\Finance\ReceivablesWorkQueue;
use App\Services\Finance\UnbilledOrderFilters;
use App\Services\Finance\UnbilledOrderPage;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Situation mensuelle + its four drill-downs.
 *
 * Authorization is Finance's own path (FinanceAccessGuard): organization +
 * finance.view only. The organization itself still comes from
 * ActiveTenantContext (that's just "which tenant is this user working in" —
 * completely normal), but the STORE filter is independent of the user's
 * active-store switcher: an explicit, validated `store_id` query parameter,
 * defaulting to "all stores in the organization." See FinanceAccessGuard for
 * why InvoicePolicy/PaymentPolicy are not reused here.
 */
class FinanceDashboardController extends Controller
{
    /**
     * GF-02: « Vue d'ensemble », the single Finance overview. Composition only (FinanceOverviewService): cash position, the
     * month's flows, customer and supplier positions, and the commercial activity are separate blocks; a block the user may not
     * read is not queried and not sent.
     */
    public function index(
        Request $request,
        ActiveTenantContext $context,
        FinanceAccessGuard $guard,
        FinanceOverviewService $overview,
        CustomerFinanceDashboard $customers,
    ): Response {
        $organization = $context->organizationOrFail();
        $user = $request->user();
        $guard->authorizeView($user, $organization);

        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));
        $data = $overview->build($organization, $user, $period, $store);

        return Inertia::render('Finance/Overview', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'storeId' => $store?->id,
            'stores' => $this->stores($organization),
            'overview' => $data,
            'trend' => $customers->monthlyTrend($organization, $period, $store),
            'can' => $data['can'] + [
                'export' => $user->hasPermission($organization, 'finance.export'),
                'expenses' => $user->hasPermission($organization, 'finance.monthly_situation.view'),
                'suppliers' => $user->hasPermission($organization, 'supplier_invoices.view'),
            ],
        ]);
    }

    public function ventes(
        Request $request,
        ActiveTenantContext $context,
        FinanceAccessGuard $guard,
        FinanceMonthlyReportService $report,
    ): Response {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        return Inertia::render('Finance/Ventes', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'periodLabel' => $period->label(),
            'storeId' => $store?->id,
            'stores' => $this->stores($organization),
            'orders' => $report->ventesBreakdown($organization, $period, $store),
        ]);
    }

    public function facturation(
        Request $request,
        ActiveTenantContext $context,
        FinanceAccessGuard $guard,
        FinanceInvoiceReadModel $invoices,
        FinanceInvoiceRegister $register,
        FinanceMonthlyReportService $report,
        UnbilledOrderPage $unbilled,
        FinanceBillingReconciliation $reconciliation,
        FinanceDocumentContext $documents,
    ): Response {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));
        // UX-21: the former « Synthèse » tab is gone; its legacy URL (and the report catalog entry « Facturation nette, HT et TVA ») opens the
        // invoice register with the HT / TVA / TTC reconciliation expanded.
        $reconciliationOpen = $request->query('section') === 'summary' || $request->boolean('recon');
        $section = in_array($request->query('section'), ['credit_notes', 'unbilled'], true) ? $request->query('section') : 'invoices';
        // An unusable filter value is ignored here (the page echoes what it really applied); the exports refuse it instead.
        [$filters] = InvoiceRegisterFilters::fromInput($period, $store, $request->query());
        [$unbilledFilters] = UnbilledOrderFilters::fromInput($period, $store, $request->query());
        $today = FinancePeriod::businessToday($organization);

        $creditNotes = $section === 'credit_notes' ? $invoices->creditNotesDuring($organization, $period, $store) : null;
        if ($creditNotes !== null) {
            $facts = $documents->refundFacts($organization, collect($creditNotes->items())->pluck('sales_order_id')->unique()->values()->all(), $today);
            $creditNotes->through(fn (array $row) => $row + $facts[$row['sales_order_id']]);
        }
        $queue = $section === 'unbilled' ? $unbilled->build($request->user(), $context, $organization, $unbilledFilters) : null;
        $blockers = $queue === null ? ['reasons' => [], 'policy' => []] : $documents->invoiceBlockerDetails($organization, collect($queue['orders']->items())->pluck('id')->all());

        return Inertia::render('Finance/Facturation', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'periodLabel' => $period->label(),
            'storeId' => $store?->id,
            'stores' => $this->stores($organization),
            // Section data is computed only for the requested tab (invoices stays the default and the original payload).
            'invoices' => $section === 'invoices' ? $register->paginate($organization, $filters) : ['data' => [], 'links' => [], 'total' => 0],
            'filters' => $filters->toQuery(),
            'can' => ['export' => $request->user()->hasPermission($organization, 'finance.export')],
            'pdfLayout' => InvoiceRegisterColumns::layout(),
            'creditNotes' => $creditNotes,
            'unbilled' => $queue,
            'invoiceBlockers' => (object) $blockers['reasons'],
            'invoicePolicyBlockers' => (object) $blockers['policy'],
            // Position of today: received returns awaiting their credit note (never part of the month's invoicing).
            'pendingCredit' => $documents->pendingCreditByCurrency($organization, $today, $store),
            'unbilledFilters' => $unbilledFilters->toQuery(),
            'unbilledPdfLayout' => UnbilledOrderColumns::layout(),
            // Additive, read-only (Finance clients "Synthèse"): the same two totals the monthly situation already uses.
            'summary' => $this->invoicingSummary($report, $organization, $period, $store),
            'reconciliation' => $reconciliation->forPage($organization, $period, $store),
            'reconciliationOpen' => $reconciliationOpen,
            // Global period counts, independent of the active tab (the tab only loads its own rows).
            'counts' => ['invoices' => $invoices->countIssuedDuring($organization, $period, $store), 'credit_notes' => $invoices->countCreditNotesDuring($organization, $period, $store)],
        ]);
    }

    public function encaissements(
        Request $request,
        ActiveTenantContext $context,
        FinanceAccessGuard $guard,
        FinanceMonthlyReportService $report,
        FinanceReceivablesService $receivables,
        FinanceCustomerMovementRegister $movements,
        FinanceRefundOrigins $origins,
    ): Response|RedirectResponse {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        // Phase 3: the advances register is its own page (ex "Acomptes" placeholder); old section links keep working.
        if ($request->query('section') === 'advances') {
            return redirect()->route('finance.clients.advances', array_filter($request->only(['month', 'store_id'])));
        }
        // Outstanding refund obligations are an OPERATIONAL position: today unless an explicit `as_of` is chosen (month-end accounting reports keep their own dates).
        $position = FinancePositionDate::fromRequest($request, $organization);
        $user = $request->user();
        $payments = $report->encaissementsBreakdown($organization, $period, $store);
        $gross = $report->encaissementsTotal($organization, $period, $store);
        $refunded = $report->refundsTotal($organization, $period, $store);
        $canSettle = $user->hasPermission($organization, 'finance.customers.settlements.manage') && $user->hasPermission($organization, 'payments.create')
            && $user->hasPermission($organization, 'customers.view') && $user->active_store_id !== null;

        // UX-20: the « Règlements » tab is the authoritative customer movement register (same service as the monthly analysis), receipts only.
        $isSettlements = ! in_array($request->query('section'), ['refunds'], true);
        $registerFilters = $movements->filters(['direction' => 'in'] + $request->only(['search', 'method', 'financial_account_id', 'type', 'status']));
        $registerFilters['direction'] = 'in';
        $registerTotals = $isSettlements ? $movements->totals($organization, $period, $store, $registerFilters) : null;
        $advanceTotals = $isSettlements ? $movements->totals($organization, $period, $store, ['direction' => 'in', 'type' => 'advance'] + $registerFilters) : null;
        $previous = FinancePeriod::fromMonth($period->start->copy()->subMonthNoOverflow()->format('Y-m'));
        $obligations = $request->query('section') === 'refunds' && $request->query('view') === 'obligations'
            ? $receivables->refundObligationsBreakdownAsOf($organization, $position->date, $store) : null;
        if ($obligations !== null) {
            $linked = $origins->forOrders((int) $organization->getKey(), collect($obligations->items())->pluck('sales_order_id')->all());
            $obligations->through(fn (array $row) => $row + ['origins' => $linked[$row['sales_order_id']] ?? []]);
        }

        return Inertia::render('Finance/Encaissements', [
            'register' => $isSettlements ? ($registerFilters['status'] === 'reversed' ? $movements->reversedPage($organization, $period, $store, $registerFilters) : $movements->page($organization, $period, $store, $registerFilters)) : null,
            'registerFilters' => array_filter($registerFilters, fn ($v, $k) => $v !== null && $k !== 'direction', ARRAY_FILTER_USE_BOTH),
            'registerTotals' => $registerTotals === null ? null : [
                'gross' => $registerTotals['gross'], 'count' => $registerTotals['in_count'],
                'gross_by_currency' => $registerTotals['gross_by_currency'],
                'advances' => $advanceTotals['gross'],
                'advances_by_currency' => $advanceTotals['gross_by_currency'],
                'reversed_count' => $movements->correctedCount($organization, $period, $store),
            ],
            'accounts' => DB::table('financial_accounts')->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name'])->map(fn ($a) => ['id' => (int) $a->id, 'name' => $a->name])->all(),
            'methods' => collect(PaymentMethod::cases())->map(fn ($m) => ['value' => $m->value, 'label' => $m->operationalLabel()])->all(),
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'periodLabel' => $period->label(),
            'storeId' => $store?->id,
            'stores' => $this->stores($organization),
            'payments' => $payments,
            'refunds' => $report->refundsBreakdown($organization, $period, $store),
            // Outstanding refund obligations (as of the period end, same service as the dashboard figure); loaded only for that view.
            'obligations' => $obligations,
            'obligationsByCurrency' => $request->query('section') === 'refunds' ? $receivables->refundObligationByCurrencyAsOf($organization, $position->date, $store) : null,
            // UAT-FIX-03 closure: the same obligation split into refundable now / rounding difference (ReturnRefundBoundary).
            'obligationsSplit' => $request->query('section') === 'refunds' ? $receivables->refundObligationSplitByCurrencyAsOf($organization, $position->date, $store) : null,
            // Month flows per currency (receipts and executed refunds) with the previous month on the same store scope. Not affected by the register filters.
            'flows' => $report->receiptFlowsByCurrency($organization, $period, $store),
            'previousFlows' => $report->receiptFlowsByCurrency($organization, $previous, $store),
            'previousPeriodLabel' => $previous->label(),
            'obligationsTotal' => $request->query('section') === 'refunds' ? CurrencyTotals::present($receivables->refundObligationByCurrencyAsOf($organization, $position->date, $store)) : null,
            'asOf' => $position->date->toDateString(),
            'position' => $position->toArray(),
            // Same period and store scope as the register below (one authoritative payment register + its summary).
            'summary' => ['gross' => $gross, 'refunds' => $refunded, 'net' => Decimal::subtract($gross, $refunded), 'count' => $payments->total()],
            'settlementCustomers' => $canSettle ? Customer::query()->where('organization_id', $organization->getKey())->orderBy('display_name')->limit(300)->get(['id', 'display_name']) : [],
            'can' => ['newSettlement' => $canSettle, 'accounts' => $user->hasPermission($organization, 'customers.view')],
        ]);
    }

    public function creances(
        Request $request,
        ActiveTenantContext $context,
        FinanceAccessGuard $guard,
        FinanceReceivablesService $receivables,
        CustomerAgingReport $aging,
        CustomerCollectionForecast $forecast,
        ReceivablesWorkQueue $workQueue,
    ): Response {
        $organization = $context->organizationOrFail();
        $guard->authorizeReceivables($request->user(), $organization);
        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));
        // Operational position: today by default or an explicit `as_of` cutoff — independent of the reporting month.
        $position = FinancePositionDate::fromRequest($request, $organization);
        $section = in_array($request->query('section'), ['dues', 'aging', 'reminders', 'forecasts'], true) ? $request->query('section') : 'receivables';
        // The authoritative total (one aggregate query); the register below is only a page of the same exposure.
        $total = $receivables->orderExposureByCurrencyAsOf($organization, $position->date, $store)['total'];
        $queue = $section === 'receivables' ? $workQueue->build($organization, $store, $position->date, $position->date, $request->only(['search', 'status', 'sort', 'dir', 'view', 'page'])) : null;
        $bucket = in_array($request->query('bucket'), CustomerCollectionForecast::BUCKETS, true) ? (string) $request->query('bucket') : null;
        $plan = in_array($section, ['dues', 'forecasts'], true) ? $forecast->build($organization, $store, $position->today, null, $section === 'forecasts' && $bucket !== null) : null;
        if ($plan !== null) {
            // UX-22: drill-down of ONE bucket (the rows recorded while the bucket total was built, so they always add up to it).
            $rows = $bucket === null ? [] : array_values(array_filter($plan['details'], fn (array $d) => $d['bucket'] === $bucket));
            $sums = [];
            foreach ($rows as $d) {
                $sums[$d['currency_code']] = Decimal::add($sums[$d['currency_code']] ?? '0.0000', $d['amount']);
            }
            usort($rows, fn (array $x, array $y) => [$x['date'] === '', $x['date'], $x['customer']] <=> [$y['date'] === '', $y['date'], $y['customer']]);
            $plan['details'] = ['bucket' => $bucket, 'total_rows' => count($rows), 'sums' => $sums, 'rows' => array_slice($rows, 0, 300)];
        }

        return Inertia::render('Finance/Creances', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'periodLabel' => $period->label(),
            'asOf' => $position->date->toDateString(),
            'position' => $position->toArray(),
            'storeId' => $store?->id,
            'stores' => $this->stores($organization),
            'total' => $total,
            'orders' => $queue !== null ? $queue['orders']->appends($request->query()) : new LengthAwarePaginator([], 0, 25, 1, ['path' => $request->url()]),
            'queue' => $queue === null ? null : ['view' => $queue['view'], 'filters' => $queue['filters'], 'counts' => $queue['counts'], 'kpis' => $queue['kpis'], 'truncated' => $queue['truncated'], 'cap' => ReceivablesWorkQueue::CAP,
                'customers' => $queue['customers']->appends($request->query())],
            'reminderCustomerId' => $section === 'reminders' && ctype_digit((string) $request->query('customer_id')) ? (int) $request->query('customer_id') : null,
            // Section data is computed only for the requested tab.
            // Opening-balance debt is outside the aging buckets (no due date, no store): stated beside them, never merged.
            'openingByCurrency' => $section === 'aging' ? app(CustomerFinancialPositionService::class)->openingDebtByCurrency($organization, $position->date) : [],
            'aging' => $section === 'aging' ? $aging->build($organization, $store, $position->date, max(1, (int) $request->query('page', 1))) : null,
            'forecast' => $plan,
            'reminders' => $section === 'reminders' ? $this->reminders($organization, $aging, Carbon::parse(BusinessTime::today($organization)), $request->user()->hasPermission($organization, 'finance.customers.schedules.manage'), $store) : null,
            'can' => ['export' => $request->user()->hasPermission($organization, 'finance.export'), 'monthEnd' => $request->user()->hasPermission($organization, 'finance.monthly_situation.view')],
        ]);
    }

    /**
     * "CA encaissé" — the accountant-facing breakdown of the Encaissements
     * headline number: one row per Posted payment allocation whose
     * payment_date falls in the selected month (never sale_date /
     * invoice_date — see FinanceCaEncaisseService).
     */
    public function caEncaisse(
        Request $request,
        ActiveTenantContext $context,
        FinanceAccessGuard $guard,
        FinanceCaEncaisseService $caEncaisse,
        FinanceCustomerMovementRegister $register,
    ): Response {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));
        $filters = $register->filters($request->query());

        return Inertia::render('Finance/CaEncaisse', [
            // FC-03.3-F: transaction-grain movement register (payments in, refunds out) + separate concepts.
            'movements' => $register->page($organization, $period, $store, $filters),
            'summary' => $register->totals($organization, $period, $store, $filters) + ['corrected_count' => $register->correctedCount($organization, $period, $store)],
            'filters' => $filters,
            'accounts' => DB::table('financial_accounts')->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name'])
                ->map(fn ($a) => ['id' => (int) $a->id, 'name' => $a->name])->all(),
            'methods' => collect(PaymentMethod::cases())->map(fn ($m) => ['value' => $m->value, 'label' => $m->operationalLabel()])->all(),
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'periodLabel' => $period->label(),
            'storeId' => $store?->id,
            'stores' => $this->stores($organization),
            'total' => CurrencyTotals::present($caEncaisse->totalsByCurrency($organization, $period, $store)),
            'rows' => $caEncaisse->rows($organization, $period, $store),
            'can' => ['export' => $request->user()->hasPermission($organization, 'finance.export')],
        ]);
    }

    /** @return array<string, mixed> gross / credit_notes / net, presented per currency (CurrencyTotals) */
    private function invoicingSummary(FinanceMonthlyReportService $report, Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $records = [];
        foreach (CurrencyTotals::of($organization, ['invoices', 'credit_notes']) as $currency) {
            $gross = $report->facturationTotal($organization, $period, $store, $currency);
            $credits = $report->creditNotesTotal($organization, $period, $store, $currency);
            $records[$currency] = ['gross' => $gross, 'credit_notes' => $credits, 'net' => Decimal::subtract($gross, $credits)];
        }

        return CurrencyTotals::collapse($records);
    }

    /**
     * Reminders = the EXISTING follow-up system (open follow-ups attached to a customer) and open payment promises. Read-only here:
     * follow-ups are created and completed in "Mon travail"; nothing is ever sent to a customer automatically.
     *
     * @return array{followUps: list<mixed>, promises: list<mixed>}
     */
    private function reminders(Organization $organization, ?CustomerAgingReport $aging = null, ?Carbon $asOf = null, bool $canManage = false, ?Store $store = null): array
    {
        // Customers with overdue balances (invoices + unbilled orders): the targets of a manual reminder. The whole report is evaluated.
        $overdue = $aging ? collect($aging->build($organization, null, $asOf ?? Carbon::now())['rows'])
            // A customer holding several currencies is not a manual-reminder target here (one reminder cannot carry two currencies): unchanged behaviour.
            ->filter(fn ($r) => ! ($r['multi_currency'] ?? false) && Decimal::compare((string) $r['overdue'], '0') > 0)->take(200)
            ->map(fn ($r) => ['customer_id' => $r['customer_id'], 'customer' => $r['customer'], 'overdue' => $r['overdue'], 'currency_code' => $r['currency_code']])->values()->all() : [];

        return [
            'businessDate' => ($asOf ?? Carbon::now())->toDateString(),
            'templates' => app(CustomerReminderTemplates::class)->forOrganization($organization),
            'overdueCustomers' => $overdue,
            'canManageTemplates' => $canManage,
            'followUps' => DB::table('follow_ups as f')->join('customers as c', 'c.id', '=', 'f.customer_id')->where('f.organization_id', $organization->getKey())
                ->where('f.status', 'open')->orderBy('f.due_date')->limit(100)->get(['f.id', 'f.title', 'f.due_date', 'f.priority', 'c.display_name as customer', 'f.customer_id'])->all(),
            'promises' => DB::table('customer_payment_promises as p')->join('customers as c', 'c.id', '=', 'p.customer_id')->where('p.organization_id', $organization->getKey())
                // Same store attribution as the Accueil count; a promise without an order has no store and stays listed.
                ->when($store, fn ($q) => $q->where(fn ($w) => $w->whereNull('p.sales_order_id')
                    ->orWhereIn('p.sales_order_id', DB::table('sales_orders')->select('id')->where('organization_id', $organization->getKey())->where('store_id', $store->getKey()))))
                ->where('p.status', 'open')->orderBy('p.promised_date')->limit(100)->get(['p.id', 'p.promised_date', 'p.amount', 'p.currency_code', 'p.note', 'c.display_name as customer', 'p.customer_id'])->all(),
        ];
    }

    private function period(Request $request): FinancePeriod
    {
        $month = $request->query('month');

        return $month ? FinancePeriod::fromMonth($month) : FinancePeriod::current(app(ActiveTenantContext::class)->organizationOrFail());
    }

    /** @return list<array<string, mixed>> */
    private function stores(Organization $organization): array
    {
        return Store::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->toArray();
    }
}
