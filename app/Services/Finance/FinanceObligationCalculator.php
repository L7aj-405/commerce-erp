<?php

namespace App\Services\Finance;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Models\FinanceObligation;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class FinanceObligationCalculator
{
    /**
     * PUR-07 P7-5: active supplier credit of one obligation row, as a correlated subquery for the set-based reports (the
     * outer table or alias is `finance_obligations`). Same rule as credited().
     */
    public const CREDITED_SQL = 'COALESCE((SELECT SUM(sca.amount) FROM supplier_credit_allocations sca WHERE sca.organization_id = finance_obligations.organization_id AND sca.obligation_id = finance_obligations.id AND sca.reversed_at IS NULL), 0)';

    /** CREDITED_SQL for a query that aliases finance_obligations. */
    public static function creditedSql(string $alias): string
    {
        return str_replace('finance_obligations.', $alias.'.', self::CREDITED_SQL);
    }

    public function paid(FinanceObligation $obligation, bool $lock = false): string
    {
        if ($lock) {
            // Locking read for money decisions (overpayment, cancellation). Under InnoDB REPEATABLE READ the outer table of
            // a `SELECT ... FOR UPDATE` is read at the latest committed state, but a table reached through a subquery
            // (whereHas => EXISTS) is a NON-locking read from the transaction snapshot: a payment committed by a
            // concurrent session after that snapshot would show its allocation but not its "posted" payment row, so it
            // would not be counted as paid. A locking JOIN reads and locks both tables at the latest committed state.
            return Decimal::normalize((string) DB::table('finance_outgoing_payment_allocations as a')
                ->join('finance_outgoing_payments as p', fn ($join) => $join->on('p.id', '=', 'a.outgoing_payment_id')->on('p.organization_id', '=', 'a.organization_id'))
                ->where('a.organization_id', $obligation->organization_id)
                ->where('a.obligation_id', $obligation->getKey())
                ->where('p.status', FinanceOutgoingPaymentStatus::Posted->value)
                ->lockForUpdate()
                ->sum('a.amount'));
        }

        return Decimal::normalize((string) $obligation->allocations()
            ->whereHas('outgoingPayment', fn ($query) => $query->where('status', FinanceOutgoingPaymentStatus::Posted->value))
            ->sum('amount'));
    }

    /**
     * PUR-07 P7-5: supplier credit (approved credit notes) allocated to the obligation and not reversed. A credit is not cash:
     * it reduces what is still owed, never the disbursements. Locking read with $lock (same rule as paid()).
     */
    public function credited(FinanceObligation $obligation, bool $lock = false): string
    {
        return Decimal::normalize((string) DB::table('supplier_credit_allocations')
            ->where('organization_id', $obligation->organization_id)
            ->where('obligation_id', $obligation->getKey())
            ->whereNull('reversed_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->sum('amount'));
    }

    /** @return array{planned:string,paid:string,credited:string,remaining:string,status:string,status_label:string} */
    public function values(FinanceObligation $obligation, Carbon $cutoff, bool $lock = false): array
    {
        $planned = Decimal::normalize((string) $obligation->planned_amount);
        $paid = $this->paid($obligation, $lock);
        $credited = $this->credited($obligation, $lock);
        $remaining = Decimal::subtract(Decimal::subtract($planned, $paid), $credited);
        // P-27: a cancelled obligation owes nothing. Presentation only: the stored amounts are untouched.
        if ($obligation->cancelled_at || Decimal::compare($remaining, '0.0000') < 0) {
            $remaining = '0.0000';
        }

        if ($obligation->cancelled_at) {
            [$status, $label] = ['cancelled', 'Annulée'];
        } elseif (Decimal::compare($remaining, '0.0000') === 0) {
            [$status, $label] = ['paid', 'Payée'];
        } elseif ($obligation->due_date->lt($cutoff->copy()->startOfDay())) {
            // Overdue takes display precedence over "partial" so a partially
            // paid September obligation remains visibly overdue in October.
            [$status, $label] = ['overdue', 'En retard'];
        } elseif (Decimal::compare(Decimal::add($paid, $credited), '0.0000') > 0) {
            [$status, $label] = ['partial', 'Partiellement payée'];
        } else {
            [$status, $label] = ['upcoming', 'À venir'];
        }

        return compact('planned', 'paid', 'credited', 'remaining', 'status') + ['status_label' => $label];
    }
}
