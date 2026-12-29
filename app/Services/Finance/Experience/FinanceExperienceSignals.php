<?php

namespace App\Services\Finance\Experience;

use App\Models\CommissionEntry;
use App\Models\FinanceExpectedCollection;
use App\Models\Organization;
use App\Services\Finance\FinanceObligationCalculator;
use Illuminate\Support\Facades\DB;

/**
 * UX-R12: which optional features have records that still need action, so their entry point stays reachable.
 *
 * One organization-scoped EXISTS each, run only for the features asked about. Presence only: no amount, no customer.
 */
final class FinanceExperienceSignals
{
    private const PAID_OBLIGATION = "COALESCE((SELECT SUM(a.amount) FROM finance_outgoing_payment_allocations a INNER JOIN finance_outgoing_payments p ON p.id = a.outgoing_payment_id AND p.organization_id = a.organization_id WHERE a.obligation_id = o.id AND a.organization_id = o.organization_id AND p.status = 'posted'), 0)";

    public function __construct(private readonly FinanceExperienceResolver $resolver) {}

    /**
     * Hidden features that records bring back, with what those features require.
     *
     * @param  list<string>  $enabled
     * @return list<string>
     */
    public function live(Organization $organization, array $enabled): array
    {
        $hidden = array_values(array_diff(FinanceFeatureRegistry::ids(), $enabled));
        $live = array_values(array_filter(
            $hidden,
            fn (string $id) => FinanceFeatureRegistry::hasSignal($id) && $this->exists($organization, $id),
        ));
        if ($live === []) {
            return [];
        }

        return array_values(array_diff($this->resolver->withRequirements($live), $enabled));
    }

    /** @return list<string> every feature that has such records, whatever the current profile (settings preview). */
    public function inUse(Organization $organization): array
    {
        return array_values(array_filter(
            FinanceFeatureRegistry::ids(),
            fn (string $id) => FinanceFeatureRegistry::hasSignal($id) && $this->exists($organization, $id),
        ));
    }

    private function exists(Organization $organization, string $id): bool
    {
        $org = $organization->getKey();
        $table = fn (string $name) => DB::table($name)->where('organization_id', $org);

        return match ($id) {
            'fin.customers.terms' => $table('customer_financial_terms')
                ->where(fn ($q) => $q->where('credit_enabled', true)->orWhere('financial_status', 'blocked'))->exists(),
            'fin.risk.credit' => $table('customer_financial_terms')
                ->where(fn ($q) => $q->where('financial_status', 'blocked')
                    ->orWhere(fn ($q) => $q->where('credit_enabled', true)->whereNotNull('credit_limit')))->exists(),
            'fin.collection.schedules' => DB::table('customer_payment_installments as i')
                ->join('sales_orders as s', 's.id', '=', 'i.sales_order_id')
                ->where('i.organization_id', $org)->whereNull('i.cancelled_at')
                ->where('s.status', 'confirmed')->where('s.payment_status', '!=', 'paid')->exists(),
            'fin.collection.promises' => $table('customer_payment_promises')->where('status', 'open')->exists(),
            'fin.payments.instruments' => $table('customer_payment_instruments')->whereIn('state', ['received', 'in_portfolio', 'submitted'])->exists(),
            'fin.suppliers.installments' => DB::table('finance_obligations as o')->where('o.organization_id', $org)
                ->whereNotNull('o.supplier_installment_plan_id')->whereNull('o.cancelled_at')
                ->whereRaw('o.planned_amount > '.self::PAID_OBLIGATION.' + '.FinanceObligationCalculator::creditedSql('o'))->exists(),
            'fin.closing.supplier_instruments' => $table('finance_payment_instruments')->whereIn('state', ['issued', 'presented'])->exists(),
            'fin.closing.expected_collections' => FinanceExpectedCollection::query()->where('organization_id', $org)->where('state', 'planned')->exists(),
            'fin.closing.month_review' => $table('finance_month_reviews')->where('status', 'closed')->exists(),
            'fin.commissions' => CommissionEntry::query()->where('organization_id', $org)
                ->whereIn('status', [CommissionEntry::STATUS_PENDING, CommissionEntry::STATUS_APPROVED])->exists(),
            default => false,
        };
    }
}
