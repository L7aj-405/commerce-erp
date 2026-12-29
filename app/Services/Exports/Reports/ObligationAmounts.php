<?php

namespace App\Services\Exports\Reports;

use App\Services\Finance\FinanceObligationCalculator;
use App\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Set-based paid / credited / remaining of obligations: the rules of FinanceObligationCalculator::values() without one
 * query per obligation. PAID_SQL is cash only (posted payments), as in FinanceMonthlySituationService.
 */
final class ObligationAmounts
{
    private const PAID_SQL = "COALESCE((SELECT SUM(foa.amount) FROM finance_outgoing_payment_allocations foa INNER JOIN finance_outgoing_payments fop ON fop.id = foa.outgoing_payment_id AND fop.organization_id = foa.organization_id WHERE foa.organization_id = finance_obligations.organization_id AND foa.obligation_id = finance_obligations.id AND fop.status = 'posted'), 0)";

    /** Obligations of the organization with their planned amount, cancellation, paid_amount and credited_amount. */
    public static function query(int $organizationId): Builder
    {
        return DB::table('finance_obligations')->where('finance_obligations.organization_id', $organizationId)
            ->select('finance_obligations.id', 'finance_obligations.planned_amount', 'finance_obligations.cancelled_at')
            ->selectRaw(self::PAID_SQL.' as paid_amount')
            ->selectRaw(FinanceObligationCalculator::CREDITED_SQL.' as credited_amount');
    }

    /** @return array{planned: string, paid: string, credited: string, remaining: string} */
    public static function of(object $row): array
    {
        $planned = Decimal::normalize((string) $row->planned_amount);
        $paid = Decimal::normalize((string) $row->paid_amount);
        $credited = Decimal::normalize((string) $row->credited_amount);
        $remaining = Decimal::subtract(Decimal::subtract($planned, $paid), $credited);
        // A cancelled obligation owes nothing (P-27).
        if ($row->cancelled_at !== null || Decimal::compare($remaining, '0') < 0) {
            $remaining = '0.0000';
        }

        return compact('planned', 'paid', 'credited', 'remaining');
    }
}
