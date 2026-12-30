<?php

/**
 * UAT-FIX-03 FIX-07 / FIX-10 — READ-ONLY dump: financial account compatibility, incoming instruments (LCN / cheques) and
 * customer credit monitoring. No write, no lock; every query is filtered on the given organization; no contact columns.
 * Run inside a booted application (e.g. tinker) on the verified staging target:
 *
 *   echo json_encode((require 'docs/finance/uat-03/diagnostic-fix07-10.php')($orgId), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
 *
 * How to read it:
 *  - an open instrument with `account_accepts_method` false cannot be cleared until that method is ticked on its account.
 *  - `credit.enforcement` off = limits are recorded but never applied; warn = sale allowed with a warning.
 */

use App\Enums\PaymentMethod;
use App\Models\Organization;
use App\Services\Finance\CustomerCreditGuard;
use Illuminate\Support\Facades\DB;

return function (int $orgId): array {
    $table = fn (string $name) => DB::table($name)->where($name.'.organization_id', $orgId);
    $organization = Organization::query()->findOrFail($orgId);

    $accounts = $table('financial_accounts')->orderBy('id')->get(['id', 'name', 'code', 'type', 'status', 'currency_code', 'accepted_methods']);
    $accepted = $accounts->mapWithKeys(fn ($a) => [$a->id => json_decode((string) $a->accepted_methods, true) ?: []]);

    $instruments = $table('customer_payment_instruments')->orderBy('id')
        ->get(['id', 'type', 'instrument_number', 'amount', 'currency_code', 'state', 'financial_account_id', 'customer_id', 'sales_order_id', 'store_id', 'received_date', 'maturity_date', 'cleared_payment_id'])
        ->map(function ($i) use ($accepted) {
            $method = $i->type === 'cheque' ? PaymentMethod::Cheque->value : PaymentMethod::BankTransfer->value;

            return (array) $i + ['settlement_method' => $method, 'account_accepts_method' => in_array($method, $accepted[$i->financial_account_id] ?? [], true)];
        });

    $terms = $table('customer_financial_terms')->where('credit_enabled', true)->orderBy('customer_id')
        ->get(['customer_id', 'credit_limit', 'policy', 'financial_status', 'payment_term_days', 'overdue_tolerance_days']);

    return [
        'financial_accounts' => $accounts,
        'instruments' => $instruments,
        'instrument_events' => $table('customer_instrument_events')->orderBy('id')->get(['instrument_id', 'from_state', 'to_state', 'event_date', 'created_at']),
        'credit' => [
            'enforcement' => CustomerCreditGuard::enforcement($organization),
            'deduct_advances' => CustomerCreditGuard::deductsAdvances($organization),
            'terms' => $terms,
            'exposures' => app(CustomerCreditGuard::class)->exposures($organization, $terms->pluck('customer_id')->map(fn ($id) => (int) $id)->all()),
            'exceptions' => $table('customer_credit_exceptions')->orderBy('id')->get(['id', 'customer_id', 'sales_order_id', 'authorized_amount', 'expires_on', 'consumed_at']),
            'audit_events' => $table('audit_logs')->where(fn ($q) => $q->where('event', 'like', 'customer_credit.%')->orWhere('event', 'like', 'customer_instrument.%'))
                ->orderByDesc('id')->limit(200)->get(['id', 'event', 'auditable_id', 'new_values', 'created_at']),
        ],
    ];
};
