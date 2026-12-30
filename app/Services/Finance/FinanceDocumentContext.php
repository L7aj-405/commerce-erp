<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Services\Documents\InvoiceEligibility;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * UX-R08 — read-only context shown beside invoicing documents. It owns no rule: refund obligations and pending credits come from
 * FinanceReceivablesService, invoice refusals from InvoiceEligibility. Obligations and refunds are ORDER-level facts.
 */
class FinanceDocumentContext
{
    public function __construct(
        private readonly FinanceReceivablesService $receivables,
        private readonly InvoiceEligibility $eligibility,
        private readonly CommercialPolicyResolver $policies,
    ) {}

    /**
     * What is owed back and what was refunded, per order.
     *
     * @param  list<int>  $orderIds
     * @return array<int, array{refund_due:string, refunded:string}>
     */
    public function refundFacts(Organization $organization, array $orderIds, Carbon $asOf): array
    {
        if ($orderIds === []) {
            return [];
        }
        $due = $this->receivables->refundObligationByOrderAsOf($organization, $orderIds, $asOf);
        $refunded = DB::table('payment_refunds')->where('organization_id', $organization->getKey())->whereIn('sales_order_id', $orderIds)
            ->where('status', 'posted')->whereDate('refund_date', '<=', $asOf->toDateString())
            ->groupBy('sales_order_id')->select('sales_order_id')->selectRaw('ROUND(SUM(amount), 4) as total')->pluck('total', 'sales_order_id');

        $out = [];
        foreach ($orderIds as $id) {
            $out[$id] = ['refund_due' => $due[$id] ?? '0.0000', 'refunded' => Decimal::normalize((string) ($refunded[$id] ?? '0'))];
        }

        return $out;
    }

    /**
     * Received returns still awaiting their credit note, per currency. They are NOT issued credit notes and are in no invoicing total.
     *
     * @return array<string, string>
     */
    public function pendingCreditByCurrency(Organization $organization, Carbon $asOf, ?Store $store): array
    {
        $rows = DB::query()->fromSub($this->receivables->pendingCreditQuery($organization, $asOf), 'p')
            ->join('sales_orders as o', 'o.id', '=', 'p.sales_order_id')->where('o.organization_id', $organization->getKey())
            ->when($store, fn ($q) => $q->where('o.store_id', $store->getKey()))
            ->groupBy('o.currency_code')->select('o.currency_code')->selectRaw('ROUND(SUM(p.pending_amount), 4) as total')->orderBy('o.currency_code')->get();

        $out = [];
        foreach ($rows as $row) {
            if (Decimal::compare((string) $row->total, '0') > 0) {
                $out[(string) $row->currency_code] = Decimal::normalize((string) $row->total);
            }
        }

        return $out;
    }

    /**
     * Why an order of the displayed page cannot be invoiced right now: open exchange, return awaiting its credit note
     * (InvoiceEligibility, evaluated only for orders that carry a return or an exchange), then the customer's commercial
     * policy for ISSUING (full payment, minimum deposit, timing - CommercialPolicyResolver, the rule IssueInvoiceAction
     * enforces). UAT-FIX-01 T05-T07: the register never derives "must be fully paid" from the balance itself.
     *
     * @param  list<int>  $orderIds  one displayed page (bounded)
     * @return array<int, string>
     */
    public function invoiceBlockers(Organization $organization, array $orderIds): array
    {
        return $this->invoiceBlockerDetails($organization, $orderIds)['reasons'];
    }

    /**
     * The same blockers, plus the commercial-policy ones as data (UAT-FIX-01 T35) so the register words them in the
     * user's language; return / exchange reasons stay text.
     *
     * @param  list<int>  $orderIds  one displayed page (bounded)
     * @return array{reasons: array<int, string>, policy: array<int, array<string, string>>}
     */
    public function invoiceBlockerDetails(Organization $organization, array $orderIds): array
    {
        if ($orderIds === []) {
            return ['reasons' => [], 'policy' => []];
        }
        $candidates = DB::table('customer_returns')->where('organization_id', $organization->getKey())->whereIn('sales_order_id', $orderIds)->select('sales_order_id')
            ->union(DB::table('customer_exchanges')->where('organization_id', $organization->getKey())->whereIn('sales_order_id', $orderIds)->select('sales_order_id'))
            ->pluck('sales_order_id')->map(fn ($id) => (int) $id)->flip();
        $out = [];
        $policy = [];
        foreach (SalesOrder::query()->where('organization_id', $organization->getKey())->whereIn('id', $orderIds)->with('customer')->get() as $order) {
            $reason = $candidates->has((int) $order->getKey()) ? $this->eligibility->refusalReason($order) : null;
            if ($reason === null && $order->sandbox_id === null && ($refusal = $this->policies->invoiceRefusalDetail($order, issuing: true)) !== null) {
                $reason = CommercialPolicyResolver::refusalMessage($refusal);
                $policy[(int) $order->getKey()] = $refusal;
            }
            if ($reason !== null) {
                $out[(int) $order->getKey()] = $reason;
            }
        }

        return ['reasons' => $out, 'policy' => $policy];
    }
}
