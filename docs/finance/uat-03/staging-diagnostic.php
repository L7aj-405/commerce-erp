<?php

/**
 * UAT-FIX-03 — READ-ONLY staging diagnostic for FIX-01 (deposit threshold), FIX-02 (refund boundary), FIX-03
 * (anonymous receivables), FIX-04/05 (SO-000007 / SO-000054 counters, diagnostic-fix04-05.php) and FIX-07/10 (LCN
 * accounts, credit monitoring, diagnostic-fix07-10.php). Staging only, organization "10xScale QA Morocco" only.
 * The three files must sit in the same folder.
 *
 * Step 1 — verify the target (prints identity only, queries no business table):
 *   php staging-diagnostic.php <app path> --verify-target
 * Step 2 — run, restating what step 1 printed (each must match exactly, otherwise nothing runs):
 *   php staging-diagnostic.php <app path> --expect-host=<APP_URL host> --expect-db=<database name> --expect-org-id=<id> \
 *       --as-of=YYYY-MM-DD [--org-name="10xScale QA Morocco"] [--deposit-percent=30] > uat03-diagnostic.json
 *
 * Safety:
 *  - MySQL session set to READ ONLY, everything inside one transaction that is always rolled back: any write attempted by
 *    a service fails instead of persisting.
 *  - Every query is filtered on the ONE organization resolved by exact name (aborts if 0 or several match).
 *  - Contact columns (e-mail, phone, address, tax identifiers), credentials and request metadata are never printed.
 *  - APP_ENV is NOT proof of the environment: the run requires the operator to restate the application host, the
 *    database name and the QA organization id that step 1 printed; any mismatch aborts before the first business query.
 *  - Prints only the records named in the UAT findings and the anonymous orders of the receivables gap.
 */

use App\Actions\Returns\ProcessCustomerReturnFinancialsAction;
use App\Models\CustomerReturn;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Services\Documents\InvoiceCoverage;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\CustomerFinanceDashboard;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Policies\CommercialPolicyResolver;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\Money;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

$root = rtrim($argv[1] ?? '', '/\\');
if ($root === '' || ! is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: php staging-diagnostic.php <app path> --verify-target | --expect-host=... --expect-db=... --expect-org-id=... --as-of=YYYY-MM-DD\n");
    exit(2);
}
$options = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $options[$m[1]] = $m[2] ?? true;
    }
}
$asOfDay = (string) ($options['as-of'] ?? '');
if (! isset($options['verify-target']) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfDay)) {
    fwrite(STDERR, "--as-of=YYYY-MM-DD is required (use the date of the UAT comparison).\n");
    exit(2);
}
$orgName = (string) ($options['org-name'] ?? '10xScale QA Morocco');
$depositPercent = (string) ($options['deposit-percent'] ?? '30');

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$identity = [
    'app_env' => app()->environment(), 'app_url' => config('app.url'), 'app_host' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
    'db_driver' => DB::connection()->getDriverName(), 'db_host' => config('database.connections.'.DB::getDefaultConnection().'.host'),
    'db_name' => DB::connection()->getDatabaseName(), 'hostname' => gethostname(),
    'git_commit' => trim((string) @shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD 2>/dev/null')) ?: null,
    'organizations_named' => Organization::query()->where('name', $orgName)->get(['id', 'name'])->map(fn ($o) => ['id' => $o->id, 'name' => $o->name])->all(),
];
if (isset($options['verify-target'])) {
    echo json_encode($identity, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    fwrite(STDERR, "Check that this is the STAGING deployment (host, database, commit) and the QA organization, then run step 2.\n");
    exit(0);
}
$mismatch = array_filter([
    'expect-host' => ($options['expect-host'] ?? null) === $identity['app_host'] ? null : $identity['app_host'],
    'expect-db' => ($options['expect-db'] ?? null) === $identity['db_name'] ? null : $identity['db_name'],
    'expect-org-id' => count($identity['organizations_named']) === 1 && (string) ($options['expect-org-id'] ?? '') === (string) $identity['organizations_named'][0]['id'] ? null : 'mismatch',
]);
if ($mismatch !== []) {
    fwrite(STDERR, 'Target not verified ('.implode(', ', array_keys($mismatch))."): run --verify-target first and restate its values. Nothing was queried.\n");
    exit(3);
}

$hidden = '/(email|phone|mobile|address|tax_identifier|password|token|secret|iban|rib$|user_agent|ip_address|remember)/i';
$clean = function ($row) use ($hidden): array {
    $out = [];
    foreach ((array) $row as $key => $value) {
        if (! preg_match($hidden, (string) $key)) {
            $out[$key] = $value;
        }
    }

    return $out;
};
$rows = fn ($query) => $query->get()->map($clean)->values()->all();
$money = fn (string $v, ?string $c) => ['raw' => Decimal::normalize($v), 'currency_rounded' => Decimal::round($v, Money::scale($c))];
$attempt = function (callable $fn) {
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['error' => get_class($e).': '.$e->getMessage()];
    }
};

if (DB::connection()->getDriverName() === 'mysql') {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
DB::beginTransaction();
try {
    $orgs = Organization::query()->where('name', $orgName)->get(['id', 'name']);
    if ($orgs->count() !== 1) {
        throw new RuntimeException("Expected exactly one organization named \"{$orgName}\", found {$orgs->count()}.");
    }
    $org = Organization::query()->findOrFail($orgs->first()->id);
    $orgId = (int) $org->getKey();
    $asOf = Carbon::parse($asOfDay);
    $calculator = app(SalesOrderPaymentCalculator::class);
    $policies = app(CommercialPolicyResolver::class);
    $order = fn (string $number) => SalesOrder::query()->withoutGlobalScopes()->where('organization_id', $orgId)->where('order_number', $number)->first();
    $out = ['generated_at_utc' => now('UTC')->toDateTimeString(), 'app_env' => app()->environment(), 'app_url' => config('app.url'),
        'git_commit' => trim((string) @shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD 2>/dev/null')) ?: null,
        'organization' => ['id' => $orgId, 'name' => $org->name, 'timezone' => $org->timezone ?? null], 'as_of' => $asOfDay];

    // ------------------------------------------------------------------ FIX-01 deposit threshold (SO-000046, id 48)
    $out['fix01'] = $attempt(function () use ($order, $orgId, $rows, $calculator, $policies, $depositPercent) {
        $so = $order('SO-000046');
        if ($so === null || (int) $so->getKey() !== 48) {
            return ['error' => 'SO-000046 not found with id 48 in this organization', 'found_id' => $so?->getKey()];
        }
        $c = (string) $so->currency_code;
        $allocs = DB::table('payment_allocations as pa')->join('payments as p', fn ($j) => $j->on('p.id', '=', 'pa.payment_id')->on('p.organization_id', '=', 'pa.organization_id'))
            ->where('pa.organization_id', $orgId)->where('pa.sales_order_id', $so->id)
            ->orderBy('p.payment_date')->orderBy('pa.id')
            ->select('pa.*', 'p.payment_number', 'p.status as payment_status', 'p.amount as payment_amount', 'p.payment_date', 'p.method', 'p.customer_id as payment_customer_id', 'p.created_at as payment_created_at');
        $allocations = $rows($allocs);
        $retention = $calculator->retention($so);
        // Historical 30 % condition, recomputed WITHOUT touching the current customer settings, at each posted allocation.
        $running = '0.0000';
        $timeline = [];
        $rawThreshold = Decimal::divide(Decimal::multiply($retention['commercial_total'], $depositPercent), '100');
        $currencyThreshold = Decimal::divide(Decimal::multiply($retention['commercial_total'], $depositPercent), '100', Money::scale($c));
        foreach ($allocations as $a) {
            if (($a['payment_status'] ?? null) !== 'posted') {
                continue;
            }
            $running = Decimal::add($running, (string) $a['amount']);
            $timeline[] = ['payment' => $a['payment_number'], 'allocated' => Decimal::normalize((string) $a['amount']), 'cumulative_collected' => $running,
                'meets_raw_4dp_threshold (old code)' => Decimal::compare($running, $rawThreshold) >= 0,
                'meets_currency_threshold (proposed)' => Money::compare($running, $currencyThreshold, $c) >= 0];
        }

        return [
            'order' => $rows(DB::table('sales_orders')->where('organization_id', $orgId)->where('id', $so->id)),
            'lines' => $rows(DB::table('sales_order_lines')->where('sales_order_id', $so->id)->orderBy('id')),
            'draft_invoice_41' => $rows(DB::table('invoices')->where('organization_id', $orgId)->where('id', 41)),
            'invoice_41_lines' => $rows(DB::table('invoice_lines')->where('invoice_id', 41)->orderBy('id')),
            'invoices_of_order' => $rows(DB::table('invoices')->where('organization_id', $orgId)->where('sales_order_id', $so->id)->orderBy('id')
                ->select('id', 'invoice_number', 'status', 'scope', 'version', 'subtotal_excl_tax', 'tax_total', 'total_incl_tax', 'currency_code', 'due_date', 'issued_at', 'created_at')),
            'payments_PAY_000033_34' => $rows(DB::table('payments')->where('organization_id', $orgId)->whereIn('payment_number', ['PAY-000033', 'PAY-000034'])),
            'allocations_of_order' => $allocations,
            'allocations_of_PAY_000033_34_all_orders' => $rows(DB::table('payment_allocations as pa')->join('payments as p', 'p.id', '=', 'pa.payment_id')
                ->where('pa.organization_id', $orgId)->whereIn('p.payment_number', ['PAY-000033', 'PAY-000034'])->select('pa.*', 'p.payment_number')),
            'refunds_of_order' => $rows(DB::table('payment_refunds')->where('organization_id', $orgId)->where('sales_order_id', $so->id)),
            'received_returns_of_order' => $rows(DB::table('customer_returns')->where('organization_id', $orgId)->where('sales_order_id', $so->id)
                ->select('id', 'return_number', 'status', 'subtotal_excl_tax', 'tax_total', 'total_incl_tax', 'received_at')),
            'amounts' => [
                'collected' => $calculator->collectedAmount($so), 'refunded' => $calculator->refundedAmount($so),
                'retained_paid' => $retention['paid'], 'commercial_total' => $retention['commercial_total'],
                'remaining' => $calculator->remainingAmount($so), 'summary' => $calculator->summary($so),
                "threshold_{$depositPercent}pct_raw_4dp (old code)" => $rawThreshold,
                "threshold_{$depositPercent}pct_currency_half_up (proposed)" => $currencyThreshold,
                'displayed_threshold' => Decimal::round($rawThreshold, 2),
            ],
            'historical_condition_timeline' => $timeline,
            'current_effective_policy (may differ: customer policy was restored after UAT)' => $policies->invoicingForOrder($so),
            'current_refusal_detail' => $policies->invoiceRefusalDetail($so, issuing: true),
            'customer_financial_terms_now' => $so->customer_id ? $rows(DB::table('customer_financial_terms')->where('organization_id', $orgId)->where('customer_id', $so->customer_id)
                ->select('customer_id', 'invoicing_policy', 'min_deposit_percent', 'invoice_timing', 'updated_at')) : [],
            'policy_audit_history' => $rows(DB::table('audit_logs')->where('organization_id', $orgId)
                ->where(fn ($q) => $q->where('event', 'commercial_policy.updated')
                    ->orWhere(fn ($q) => $q->where('event', 'customer_financial_terms.saved')->where('auditable_id', $so->customer_id)))
                ->orderBy('created_at')->select('id', 'event', 'auditable_type', 'auditable_id', 'actor_id', 'old_values', 'new_values', 'created_at')),
            'invoice_audit_events_of_order' => $rows(DB::table('audit_logs')->where('organization_id', $orgId)->where('event', 'like', 'invoice%')
                ->where(fn ($q) => $q->where('new_values', 'like', '%SO-000046%')->orWhere(fn ($q) => $q->where('auditable_type', 'like', '%Invoice')->where('auditable_id', 41)))
                ->orderBy('created_at')->select('id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values', 'created_at')),
        ];
    });

    // ------------------------------------------------------------------ FIX-02 refund boundary (RET-00021, PAY-000043)
    $out['fix02'] = $attempt(function () use ($orgId, $rows, $money, $calculator) {
        $return = CustomerReturn::query()->withoutGlobalScopes()->where('organization_id', $orgId)->where('return_number', 'RET-00021')->first();
        if ($return === null) {
            return ['error' => 'RET-00021 not found in this organization'];
        }
        $so = SalesOrder::query()->withoutGlobalScopes()->where('organization_id', $orgId)->findOrFail($return->sales_order_id);
        $c = (string) $so->currency_code;
        $payment = DB::table('payments')->where('organization_id', $orgId)->where('payment_number', 'PAY-000043')->first();
        $allocation = $payment ? DB::table('payment_allocations')->where('organization_id', $orgId)->where('payment_id', $payment->id)->where('sales_order_id', $so->id)->first() : null;
        $returnRefunded = (string) DB::table('payment_refunds')->where('organization_id', $orgId)->where('customer_return_id', $return->id)->where('status', 'posted')->sum('amount');
        $paymentRefunded = $payment ? (string) DB::table('payment_refunds')->where('organization_id', $orgId)->where('payment_id', $payment->id)->where('sales_order_id', $so->id)->where('status', 'posted')->sum('amount') : '0';
        $returnBalance = Decimal::subtract((string) $return->total_incl_tax, $returnRefunded);
        $paymentBalance = $allocation ? Decimal::subtract((string) $allocation->amount, $paymentRefunded) : null;
        $owed = $calculator->owedBackAmount($so);
        $caps = array_filter(['return_balance' => $returnBalance, 'payment_balance' => $paymentBalance, 'owed_back' => $owed], fn ($v) => $v !== null);
        $max = array_reduce($caps, fn ($m, $v) => $m === null || Decimal::compare($v, $m) < 0 ? $v : $m);
        // What the UAT-FIX-03 boundary would offer (computed inline: the staging build may predate ReturnRefundBoundary).
        $scale = Money::scale($c);
        $minor = Decimal::normalize($scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1');
        $halfDown = function (string $owedRaw) use ($scale, $minor): string {
            if (Decimal::compare($owedRaw, '0') <= 0) {
                return '0.0000';
            }
            $rounded = Decimal::normalize(Decimal::round($owedRaw, $scale));

            return Decimal::compare(Decimal::subtract($rounded, $owedRaw), Decimal::divide($minor, '2', 4)) === 0 ? Decimal::subtract($rounded, $minor) : $rounded;
        };
        $refundableIfFixed = $halfDown((string) $max);

        return [
            'uat03_boundary' => ['currency_scale' => $scale, 'raw_executable_maximum' => $max, 'refundable_if_fixed' => $refundableIfFixed,
                'rounding_difference_if_fixed' => Decimal::subtract((string) $max, $refundableIfFixed)],
            'return' => $rows(DB::table('customer_returns')->where('organization_id', $orgId)->where('id', $return->id)),
            'return_lines' => $rows(DB::table('customer_return_lines')->where('customer_return_id', $return->id)->orderBy('id')),
            'order' => $rows(DB::table('sales_orders')->where('organization_id', $orgId)->where('id', $so->id)
                ->select('id', 'order_number', 'store_id', 'customer_id', 'status', 'payment_status', 'currency_code', 'subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax', 'sale_date')),
            'order_lines' => $rows(DB::table('sales_order_lines')->where('sales_order_id', $so->id)->orderBy('id')),
            'payment_PAY_000043' => $payment ? $clean($payment) : null,
            'allocations_of_order' => $rows(DB::table('payment_allocations as pa')->join('payments as p', 'p.id', '=', 'pa.payment_id')
                ->where('pa.organization_id', $orgId)->where('pa.sales_order_id', $so->id)->select('pa.*', 'p.payment_number', 'p.status as payment_status')),
            'refunds_of_order' => $rows(DB::table('payment_refunds')->where('organization_id', $orgId)->where('sales_order_id', $so->id)->orderBy('id')),
            'all_returns_of_order' => $rows(DB::table('customer_returns')->where('organization_id', $orgId)->where('sales_order_id', $so->id)
                ->select('id', 'return_number', 'status', 'subtotal_excl_tax', 'tax_total', 'total_incl_tax', 'received_at')),
            'credit_notes_of_order' => $rows(DB::table('credit_notes')->where('organization_id', $orgId)->where('sales_order_id', $so->id)->orderBy('id')),
            'credit_note_lines_of_return' => $rows(DB::table('credit_note_lines as l')->join('credit_notes as n', 'n.id', '=', 'l.credit_note_id')
                ->where('n.organization_id', $orgId)->where('n.customer_return_id', $return->id)->select('l.*', 'n.credit_note_number', 'n.status as credit_note_status')),
            'condition_stock_movements (quarantine/damaged)' => $rows(DB::table('inventory_condition_movements as m')->join('customer_return_lines as rl', 'rl.id', '=', 'm.customer_return_line_id')
                ->where('m.organization_id', $orgId)->where('rl.customer_return_id', $return->id)->select('m.*')),
            'refund_caps (RefundCustomerReturnAction, compared at raw 4 dp)' => [
                'return_total' => $money((string) $return->total_incl_tax, $c),
                'return_refunded_posted' => $money($returnRefunded, $c),
                'return_balance' => $money($returnBalance, $c),
                'payment_allocation' => $allocation ? $money((string) $allocation->amount, $c) : null,
                'payment_refunded_posted' => $money($paymentRefunded, $c),
                'payment_balance' => $paymentBalance !== null ? $money($paymentBalance, $c) : null,
                'owed_back' => $money($owed, $c),
                'retention' => $calculator->retention($so),
                'max_refund_accepted_by_server_raw' => $max,
                'max_refund_display_rounded' => $max !== null ? Decimal::round($max, Money::scale($c)) : null,
                'display_exceeds_server_cap' => $max !== null && Decimal::compare(Decimal::round($max, Money::scale($c)), $max) > 0,
            ],
            'awaits_credit_note (refund blocked)' => app(ProcessCustomerReturnFinancialsAction::class)->awaitsCreditNote($so, $return),
            'coverage_awaiting_lines' => app(InvoiceCoverage::class)->returns($so)['awaiting']->map(fn ($l) => ['id' => $l->id, 'customer_return_id' => $l->customer_return_id, 'quantity' => $l->quantity ?? null])->values()->all(),
            'refund_audit_events' => $rows(DB::table('audit_logs')->where('organization_id', $orgId)->where('event', 'like', 'payment.refund%')
                ->where('new_values', 'like', '%RET-00021%')->orderBy('created_at')->select('id', 'event', 'new_values', 'created_at')),
        ];
    });

    // ------------------------------------------------------------------ FIX-03 anonymous receivables
    $out['fix03'] = $attempt(function () use ($org, $orgId, $asOf, $rows) {
        $receivables = app(FinanceReceivablesService::class);
        $band = function (?string $due) use ($asOf): string {
            if ($due === null) {
                return 'undated';
            }
            $due = substr($due, 0, 10);
            if ($due >= $asOf->toDateString()) {
                return 'not_due';
            }
            $days = (int) Carbon::parse($due)->diffInDays($asOf->copy()->startOfDay());

            return match (true) {
                $days <= 30 => '1_30', $days <= 60 => '31_60', $days <= 90 => '61_90', default => '90_plus'
            };
        };
        $scopes = ['organization' => null];
        foreach (DB::table('stores')->where('organization_id', $orgId)->orderBy('id')->get(['id', 'name']) as $s) {
            $scopes['store_'.$s->id] = Store::query()->withoutGlobalScopes()->where('organization_id', $orgId)->find($s->id);
        }
        $comparison = [];
        foreach ($scopes as $label => $store) {
            $aging = app(CustomerAgingReport::class)->build($org, $store, $asOf);
            $exposure = [];
            foreach ($receivables->orderExposureQuery($org, $asOf, $store)->get() as $o) {
                $key = (string) $o->currency_code;
                $exposure[$key] ??= ['all' => '0.0000', 'customer_linked' => '0.0000', 'anonymous' => '0.0000', 'anonymous_orders' => 0];
                $exposure[$key]['all'] = Decimal::add($exposure[$key]['all'], Decimal::normalize((string) $o->outstanding_raw));
                if ($o->customer_id === null) {
                    $exposure[$key]['anonymous'] = Decimal::add($exposure[$key]['anonymous'], Decimal::normalize((string) $o->outstanding_raw));
                    $exposure[$key]['anonymous_orders']++;
                } else {
                    $exposure[$key]['customer_linked'] = Decimal::add($exposure[$key]['customer_linked'], Decimal::normalize((string) $o->outstanding_raw));
                }
            }
            $byCurrency = [];
            foreach (array_unique(array_merge(array_keys($exposure), array_keys($aging['totals']))) as $cur) {
                $agingTotal = $aging['totals'][$cur]['total'] ?? '0.0000';
                $all = $exposure[$cur]['all'] ?? '0.0000';
                $gap = Decimal::subtract($all, $agingTotal);
                $byCurrency[$cur] = ['order_exposure_total (Créances clients)' => $all, 'aging_total (customer-linked only)' => $agingTotal,
                    'gap' => $gap, 'anonymous_outstanding' => $exposure[$cur]['anonymous'] ?? '0.0000', 'anonymous_orders' => $exposure[$cur]['anonymous_orders'] ?? 0,
                    'customer_linked_exposure' => $exposure[$cur]['customer_linked'] ?? '0.0000',
                    'gap_minus_anonymous (other causes if not 0)' => Decimal::subtract($gap, $exposure[$cur]['anonymous'] ?? '0.0000')];
            }
            $comparison[$label] = ['store_id' => $store?->getKey(), 'by_currency' => $byCurrency];
        }
        $anonymous = [];
        foreach ($receivables->orderExposureQuery($org, $asOf, null)->whereNull('sales_orders.customer_id')->orderBy('sales_orders.id')->get() as $o) {
            $invoices = DB::table('invoices')->where('organization_id', $orgId)->where('sales_order_id', $o->id)->orderBy('id')
                ->get(['id', 'invoice_number', 'status', 'scope', 'customer_id', 'total_incl_tax', 'due_date', 'issued_at']);
            $effective = $invoices->first(fn ($i) => $i->status === 'issued');
            $due = $effective->due_date ?? $o->due_date;
            $anonymous[] = ['order_id' => $o->id, 'order_number' => $o->order_number, 'organization_id' => $o->organization_id, 'store_id' => $o->store_id,
                'customer_id' => $o->customer_id, 'customer_name_on_order' => $o->customer_name, 'currency_code' => $o->currency_code, 'status' => $o->status->value ?? $o->status,
                'sale_date' => (string) $o->sale_date, 'commercial_total_incl_tax' => Decimal::normalize((string) $o->total_incl_tax),
                'collected' => Decimal::normalize((string) $o->collected_amount), 'refunded' => Decimal::normalize((string) $o->refunded_amount), 'returned' => Decimal::normalize((string) $o->returned_amount),
                'outstanding' => Decimal::normalize((string) $o->outstanding_raw),
                'allocations' => $rows(DB::table('payment_allocations as pa')->join('payments as p', 'p.id', '=', 'pa.payment_id')->where('pa.organization_id', $orgId)
                    ->where('pa.sales_order_id', $o->id)->select('p.payment_number', 'p.status', 'p.payment_date', 'pa.amount')),
                'invoices' => $invoices->map(fn ($i) => (array) $i)->all(),
                'exposure_kind' => $effective ? 'invoiced (issued invoice)' : 'unbilled',
                'due_date_used' => $due ? substr((string) $due, 0, 10) : null, 'aging_band' => $band($due ? (string) $due : null)];
        }

        return ['comparison' => $comparison, 'anonymous_orders_with_outstanding' => $anonymous,
            'dashboard_balances (Finance clients)' => app(CustomerFinanceDashboard::class)->build($org, FinancePeriod::fromMonth($asOf->format('Y-m')), null)['balances'] ?? null];
    });

    // FIX-04/05 and FIX-07/10: read-only closures kept in their own files (same folder).
    foreach (['fix04_05' => 'diagnostic-fix04-05.php', 'fix07_10' => 'diagnostic-fix07-10.php'] as $section => $file) {
        $out[$section] = is_file(__DIR__.'/'.$file) ? $attempt(fn () => (require __DIR__.'/'.$file)($orgId)) : ['error' => $file.' not found next to this script'];
    }
    $out['target'] = $identity;

    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
} finally {
    DB::rollBack();
}
