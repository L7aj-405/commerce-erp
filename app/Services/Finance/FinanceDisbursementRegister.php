<?php

namespace App\Services\Finance;

use App\Enums\FinanceObligationCategory;
use App\Models\Organization;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Posted outgoing payments of a month, at their payment date, with the obligations each one settles. Reversed payments
 * are not listed. One query for the accountant package and the Export Studio.
 */
class FinanceDisbursementRegister
{
    /** @return Collection<int, object> each with `settled`, the obligations it pays */
    public function posted(Organization $organization, FinancePeriod $period, ?Store $store): Collection
    {
        $payments = DB::table('finance_outgoing_payments as p')
            ->leftJoin('financial_accounts as fa', fn ($join) => $join->on('fa.id', '=', 'p.financial_account_id')->on('fa.organization_id', '=', 'p.organization_id'))
            ->leftJoin('suppliers as s', fn ($join) => $join->on('s.id', '=', 'p.supplier_id')->on('s.organization_id', '=', 'p.organization_id'))
            ->where('p.organization_id', $organization->getKey())->where('p.status', 'posted')
            ->when($store, fn ($query) => $query->where('p.store_id', $store->getKey()))
            ->whereDate('p.payment_date', '>=', $period->start->toDateString())->whereDate('p.payment_date', '<=', $period->end->toDateString())
            ->orderBy('p.payment_date')->orderBy('p.id')
            ->get(['p.id', 'p.payment_number', 'p.payment_date', 'p.payment_method', 'p.amount', 'p.currency_code', 'p.reference', 'p.beneficiary_name', 's.name as supplier', 'fa.name as account']);
        $labels = $payments->isEmpty() ? collect() : DB::table('finance_outgoing_payment_allocations as a')
            ->join('finance_obligations as o', fn ($join) => $join->on('o.id', '=', 'a.obligation_id')->on('o.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organization->getKey())->whereIn('a.outgoing_payment_id', $payments->pluck('id')->all())
            ->orderBy('o.due_date')->get(['a.outgoing_payment_id', 'o.category', 'o.label', 'o.obligation_number'])->groupBy('outgoing_payment_id');

        return $payments->each(function (object $payment) use ($labels): void {
            $payment->settled = collect($labels[$payment->id] ?? [])
                ->map(fn ($row) => FinanceObligationCategory::tryFrom((string) $row->category)?->label().' — '.$row->label.' ('.$row->obligation_number.')')
                ->implode(' ; ');
        });
    }
}
