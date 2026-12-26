<?php

namespace App\Services\Finance;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * PUR-08 P8-1: the single definition of a supplier advance's available amount = payment amount − Σ its allocations, for
 * posted advances only (a reversed payment has no advance left). Statements, aging, the advances tab and the allocation
 * action all use it.
 */
final class SupplierAdvanceBalance
{
    /**
     * @param  ?int  $paymentId  one advance only: an allocation locks its own advance, never the supplier's other advances
     *                           (two allocations from two advances of one supplier would otherwise deadlock)
     * @return array<int, string> available amount per advance (payment id), zero ones included
     */
    public static function available(int $organizationId, ?int $supplierId = null, ?string $asOf = null, bool $lock = false, ?int $paymentId = null): array
    {
        $payments = DB::table('finance_outgoing_payments')->where('organization_id', $organizationId)->where('is_advance', true)
            ->when($paymentId !== null, fn ($query) => $query->where('id', $paymentId))
            ->where('status', FinanceOutgoingPaymentStatus::Posted->value)
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->when($asOf !== null, fn ($query) => $query->where('payment_date', '<=', $asOf))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderBy('id')->get(['id', 'amount', 'payment_date']);
        if ($payments->isEmpty()) {
            return [];
        }
        $allocated = DB::table('finance_outgoing_payment_allocations as a')
            ->join('finance_outgoing_payments as p', fn ($join) => $join->on('p.id', '=', 'a.outgoing_payment_id')->on('p.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organizationId)->whereIn('a.outgoing_payment_id', $payments->pluck('id'))
            ->when($asOf !== null, fn ($query) => $query->whereRaw('COALESCE(a.effective_date, p.payment_date) <= ?', [$asOf]))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->groupBy('a.outgoing_payment_id')->selectRaw('a.outgoing_payment_id, SUM(a.amount) as total')->pluck('total', 'outgoing_payment_id');

        return $payments->mapWithKeys(fn ($payment) => [(int) $payment->id => Decimal::subtract(Decimal::normalize((string) $payment->amount),
            Decimal::normalize((string) ($allocated[$payment->id] ?? '0')))])->all();
    }
}
