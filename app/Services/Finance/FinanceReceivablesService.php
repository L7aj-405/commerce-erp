<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Créances (receivables), as-of a given date.
 *
 * Payments attach to a SalesOrder, never directly to an Invoice (see
 * PaymentAllocation — there is no invoice_id column at all). Because at most
 * one Invoice per order ever carries status=Issued (the "current effective"
 * invoice — see FinanceMonthlyReportService), every obligation here is
 * computed by matching an Issued invoice to ITS OWN sales_order_id's posted
 * allocations only — never by pooling all of an organization's payments
 * against all of its invoices. A payment can only ever reduce the receivable
 * of the specific order it was recorded against.
 */
class FinanceReceivablesService
{
    /** "No date bound" for customerPositionAsOf(): far enough to include any dated document, safe for +1 day maths. */
    private const OPEN_ENDED_AS_OF = '2999-12-31';

    /** Pseudo customer id of the orders and invoices with NO customer (customer_id IS NULL); real ids start at 1. */
    public const ANONYMOUS_CUSTOMER = 0;

    public function __construct(private readonly SalesOrderPaymentCalculator $payments, private readonly ObligationDueDates $dueDates) {}

    /*
    |--------------------------------------------------------------------------
    | Two receivable concepts — deliberately NOT merged
    |--------------------------------------------------------------------------
    |
    | 1. ORDER EXPOSURE ("Créances clients", executive dashboards, expected
    |    collection picker): what customers still owe on CONFIRMED sales
    |    orders, whether or not an invoice was issued.
    |
    |      commercial total = max(order TTC − received returns TTC, 0)
    |      net paid         = posted collections − posted refunds
    |      outstanding      = commercial total − net paid, counted only when
    |                         it is payable at the currency precision
    |                         (Money::outstanding: 0.0049 MAD is settled)
    |
    |    As of a date: collections by payment_date, refunds by refund_date,
    |    returns by received_at before the end of that LOCAL day, orders by
    |    sale_date. Per-order rule: SalesOrderPaymentCalculator::summaryFromAmounts.
    |
    | 2. ISSUED-INVOICE DEBT ("Situation" créances début / fin, Créances
    |    drill-down by invoice): the fiscal receivable carried by the currently
    |    effective ISSUED invoice of each order (see totalAsOf()):
    |
    |      issued invoice TTC − issued credit notes − net paid (as of)
    |
    |    floored at zero per invoice; the excess is a separate refund
    |    obligation (refundObligationAsOf()), never a negative receivable.
    |
    | They legitimately differ: an unpaid confirmed order without an invoice
    | is exposure but not invoice debt; payments recorded before the invoice
    | is issued are "unapplied" (unappliedPaymentsTotal()).
    |
    | 3. COVERAGE of an INVOICED order (FC033-D02): the part of the order its
    |    effective issued invoice does not cover (a POS complement added after
    |    it, or an upward commercial revision not yet re-invoiced) is still
    |    owed. uncoveredInvoicedQuery() is the ONE rule for it; customer
    |    positions state it as "unbilled", next to the invoice receivable.
    */

    /**
     * Order exposure as of a date: the paginated rows, the total and the
     * unpaid / partially paid split — computed in the database (one aggregate
     * query + one page query), never by loading every order in memory.
     *
     * @return array{total: string, orders: LengthAwarePaginator, status_counts: array{unpaid:int,partially_paid:int}, status_amounts: array{unpaid:string,partially_paid:string}}
     */
    public function salesOrderReceivablesAsOf(Organization $organization, Carbon $asOf, ?Store $store, int $perPage = 30, ?Carbon $overdueBasis = null): array
    {
        $summary = $this->orderExposureSummaryAsOf($organization, $asOf, $store);

        $page = $this->orderExposureQuery($organization, $asOf, $store)
            ->orderBy('sales_orders.sale_date')
            ->orderBy('sales_orders.id')
            ->paginate($perPage)
            ->withQueryString();
        $parts = $this->dueDates->parts((int) $organization->getKey(), $page->getCollection()->modelKeys());
        $page->setCollection($page->getCollection()->map(fn (SalesOrder $order) => $this->exposureRow($order, $parts[(int) $order->getKey()] ?? [], $overdueBasis)));

        return [
            'total' => $summary['total'],
            'orders' => $page,
            'status_counts' => $summary['status_counts'],
            'status_amounts' => $summary['status_amounts'],
        ];
    }

    /**
     * Order exposure totals only (dashboards): one aggregate query.
     *
     * @return array{total: string, status_counts: array{unpaid:int,partially_paid:int}, status_amounts: array{unpaid:string,partially_paid:string}}
     */
    public function orderExposureSummaryAsOf(Organization $organization, Carbon $asOf, ?Store $store, ?string $currency = null): array
    {
        $orders = $this->orderExposureQuery($organization, $asOf, $store)->when($currency, fn ($query) => $query->where('sales_orders.currency_code', $currency));
        $row = DB::query()->fromSub($orders->toBase(), 'exposure')
            ->selectRaw('COALESCE(SUM(outstanding_raw), 0) as total')
            ->selectRaw('SUM(CASE WHEN net_paid_raw = 0 THEN 1 ELSE 0 END) as unpaid_count')
            ->selectRaw('SUM(CASE WHEN net_paid_raw <> 0 THEN 1 ELSE 0 END) as partial_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN net_paid_raw = 0 THEN outstanding_raw ELSE 0 END), 0) as unpaid_amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN net_paid_raw <> 0 THEN outstanding_raw ELSE 0 END), 0) as partial_amount')
            ->first();

        return [
            'total' => Decimal::normalize((string) ($row->total ?? '0')),
            'status_counts' => ['unpaid' => (int) ($row->unpaid_count ?? 0), 'partially_paid' => (int) ($row->partial_count ?? 0)],
            'status_amounts' => [
                'unpaid' => Decimal::normalize((string) ($row->unpaid_amount ?? '0')),
                'partially_paid' => Decimal::normalize((string) ($row->partial_amount ?? '0')),
            ],
        ];
    }

    /** UX-R11: orderExposureSummaryAsOf() per currency (amounts presented by CurrencyTotals, counts added). */
    public function orderExposureByCurrencyAsOf(Organization $organization, Carbon $asOf, ?Store $store): array
    {
        $records = [];
        foreach (CurrencyTotals::of($organization) as $currency) {
            $records[$currency] = $this->orderExposureSummaryAsOf($organization, $asOf, $store, $currency);
        }

        return CurrencyTotals::collapse($records);
    }

    /**
     * Confirmed orders with a payable order exposure as of a date, with their
     * aggregated components (collected_amount, refunded_amount,
     * returned_amount, last_payment_date) and the derived outstanding_raw /
     * net_paid_raw columns. Callers order / paginate / limit it.
     *
     * @return Builder<SalesOrder>
     */
    public function orderExposureQuery(Organization $organization, Carbon $asOf, ?Store $store)
    {
        return $this->orderLedgerQuery($organization, $asOf, $store)
            ->whereDate('sales_orders.sale_date', '<=', $asOf->toDateString())
            ->whereRaw("({$this->outstandingSql()}) >= (".Money::payableThresholdSql('sales_orders.currency_code').')');
    }

    /**
     * Every confirmed Production order with the same aggregated components and derived columns as orderExposureQuery(),
     * WITHOUT its payable-balance condition (settled orders included) and without a sale-date bound. This is an
     * operational selection, never a receivable: a debt figure must come from orderExposureQuery().
     *
     * @return Builder<SalesOrder>
     */
    public function orderLedgerQuery(Organization $organization, Carbon $asOf, ?Store $store)
    {
        $organizationId = (int) $organization->getKey();
        $date = $asOf->toDateString();

        $collections = $this->allocationLedger($date)
            ->join('payments', function ($join) {
                $join->on('payments.id', '=', 'payment_allocations.payment_id')
                    ->on('payments.organization_id', '=', 'payment_allocations.organization_id');
            })
            ->where('payment_allocations.organization_id', $organizationId)
            ->where('payments.status', PaymentStatus::Posted->value)
            ->groupBy('payment_allocations.sales_order_id')
            ->select('payment_allocations.sales_order_id')
            ->selectRaw('SUM(payment_allocations.amount) as collected_amount')
            ->selectRaw('MAX(payment_allocations.effective_date) as last_payment_date');
        $refunds = DB::table('payment_refunds')
            ->where('organization_id', $organizationId)
            ->where('status', 'posted')
            ->whereDate('refund_date', '<=', $date)
            ->groupBy('sales_order_id')
            ->select('sales_order_id')
            ->selectRaw('SUM(amount) as refunded_amount');
        $returns = DB::table('customer_returns')
            ->where('organization_id', $organizationId)
            ->where('status', 'received')
            ->where('received_at', '<', SalesOrderPaymentCalculator::endOfLocalDayUtc($organizationId, $asOf))
            ->groupBy('sales_order_id')
            ->select('sales_order_id')
            ->selectRaw('SUM(total_incl_tax) as returned_amount');

        $outstanding = $this->outstandingSql();
        $netPaid = $this->netPaidSql();

        return SalesOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('sales_orders.sandbox_id')
            ->leftJoinSub($collections, 'exp_collections', 'exp_collections.sales_order_id', '=', 'sales_orders.id')
            ->leftJoinSub($refunds, 'exp_refunds', 'exp_refunds.sales_order_id', '=', 'sales_orders.id')
            ->leftJoinSub($returns, 'exp_returns', 'exp_returns.sales_order_id', '=', 'sales_orders.id')
            ->where('sales_orders.organization_id', $organizationId)
            ->where('sales_orders.status', SalesOrderStatus::Confirmed->value)
            ->when($store, fn ($query) => $query->where('sales_orders.store_id', $store->getKey()))
            ->select([
                'sales_orders.id', 'sales_orders.organization_id', 'sales_orders.store_id', 'sales_orders.order_number',
                'sales_orders.sale_date', 'sales_orders.customer_name', 'sales_orders.customer_company',
                'sales_orders.customer_id', 'sales_orders.total_incl_tax', 'sales_orders.currency_code', 'sales_orders.status', 'sales_orders.due_date',
                'sales_orders.current_revision_id',
            ])
            ->selectRaw('COALESCE(exp_collections.collected_amount, 0) as collected_amount')
            ->selectRaw('COALESCE(exp_refunds.refunded_amount, 0) as refunded_amount')
            ->selectRaw('COALESCE(exp_returns.returned_amount, 0) as returned_amount')
            ->selectRaw('exp_collections.last_payment_date as last_payment_date')
            ->selectRaw("({$outstanding}) as outstanding_raw")
            ->selectRaw("({$netPaid}) as net_paid_raw");
    }

    /**
     * FC033-D02 — confirmed orders whose effective ISSUED invoice does not cover everything they owe, one row per order.
     *
     *   billed     = issued invoice TTC − issued credit notes of the order
     *   commercial = max(order TTC − received returns, 0)
     *   gap        = max(commercial − billed, 0)
     *   uncovered  = the POS complement lines (net of their received returns) that no line of the effective invoice
     *                references, never more than `gap`; the whole `gap` when a commercial revision completed after
     *                that invoice replaced its lines.
     *
     * Coverage is read from persisted relations (invoice line -> order line, order line -> addendum, invoice ->
     * revision). An invoice whose total differs from the order for any other reason stays authoritative: no amount is
     * inferred from a bare "order total − invoice total". Money kept on the order pays the invoice first, then the
     * uncovered part:
     *
     *   unbilled_raw = max(billed + uncovered − paid, 0) − max(billed − paid, 0)   still to collect, not invoiced
     *   absorbed_raw = min(max(paid − billed, 0), uncovered)                        paid for the uncovered part, so NOT
     *                                                                               money owed back to the customer
     */
    public function uncoveredInvoicedQuery(Organization $organization, Carbon $asOf, ?Store $store): \Illuminate\Database\Query\Builder
    {
        $organizationId = (int) $organization->getKey();
        $date = $asOf->toDateString();

        $returnedLines = DB::table('customer_return_lines as rl')
            ->join('customer_returns as r', fn ($join) => $join->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $organizationId)->whereNull('r.sandbox_id')->where('r.status', 'received')
            ->where('r.received_at', '<', SalesOrderPaymentCalculator::endOfLocalDayUtc($organizationId, $asOf))
            ->groupBy('rl.sales_order_line_id')
            ->select('rl.sales_order_line_id')->selectRaw('SUM(rl.total_incl_tax) as returned_amount');
        $complements = DB::table('sales_order_lines as l')
            ->leftJoinSub($returnedLines, 'lr', 'lr.sales_order_line_id', '=', 'l.id')
            ->where('l.organization_id', $organizationId)->whereNotNull('l.sales_order_addendum_id')
            ->whereNotExists(fn ($covered) => $covered->selectRaw('1')->from('invoice_lines as il')
                ->join('invoices as ci', fn ($join) => $join->on('ci.id', '=', 'il.invoice_id')->on('ci.organization_id', '=', 'il.organization_id'))
                ->whereColumn('il.sales_order_line_id', 'l.id')->whereColumn('il.organization_id', 'l.organization_id')
                ->whereNull('ci.sandbox_id')->where('ci.status', InvoiceStatus::Issued->value)->whereDate('ci.invoice_date', '<=', $date))
            ->groupBy('l.sales_order_id')
            ->select('l.sales_order_id')->selectRaw('SUM(l.total_incl_tax - COALESCE(lr.returned_amount, 0)) as complement_amount');

        $commercial = 'CASE WHEN led.total_incl_tax - led.returned_amount > 0 THEN led.total_incl_tax - led.returned_amount ELSE 0 END';
        $orders = DB::query()->fromSub($this->orderLedgerQuery($organization, $asOf, null)->toBase(), 'led')
            ->join('invoices as eff', fn ($join) => $join->on('eff.sales_order_id', '=', 'led.id')->on('eff.organization_id', '=', 'led.organization_id'))
            ->leftJoinSub($this->creditedQuery($organization, $asOf), 'credits', 'credits.sales_order_id', '=', 'led.id')
            ->leftJoinSub($complements, 'complements', 'complements.sales_order_id', '=', 'led.id')
            ->leftJoinSub($this->pendingCreditQuery($organization, $asOf), 'pending', 'pending.sales_order_id', '=', 'led.id')
            ->whereNull('eff.sandbox_id')->where('eff.scope', Invoice::SCOPE_FULL)->where('eff.status', InvoiceStatus::Issued->value)->whereDate('eff.invoice_date', '<=', $date)
            // Only an order with a complement or a commercial revision can have an uncovered part.
            ->where(fn ($candidate) => $candidate->whereNotNull('led.current_revision_id')
                ->orWhereExists(fn ($line) => $line->selectRaw('1')->from('sales_order_lines as al')
                    ->whereColumn('al.sales_order_id', 'led.id')->whereColumn('al.organization_id', 'led.organization_id')
                    ->whereNotNull('al.sales_order_addendum_id')))
            ->when($store, fn ($query) => $query->where('eff.store_id', $store->getKey()))
            ->select(['led.id as sales_order_id', 'led.order_number', 'led.due_date', 'eff.customer_id', 'eff.store_id', 'eff.currency_code', 'eff.id as invoice_id', 'eff.invoice_number'])
            ->selectRaw('led.net_paid_raw as paid_raw')
            ->selectRaw('eff.total_incl_tax - COALESCE(credits.credited_amount, 0) - COALESCE(pending.pending_amount, 0) as billed_raw')
            ->selectRaw("ROUND(({$commercial}) - (eff.total_incl_tax - COALESCE(credits.credited_amount, 0) - COALESCE(pending.pending_amount, 0)), 4) as gap_raw")
            ->selectRaw('ROUND(COALESCE(complements.complement_amount, 0), 4) as complement_raw')
            ->selectRaw('CASE WHEN led.current_revision_id IS NOT NULL AND (eff.sales_order_revision_id IS NULL OR eff.sales_order_revision_id <> led.current_revision_id) THEN 1 ELSE 0 END as stale_revision');

        $uncovered = DB::query()->fromSub($orders, 'o')->select('o.*')
            ->selectRaw('CASE WHEN o.gap_raw <= 0 THEN 0 WHEN o.stale_revision = 1 THEN o.gap_raw WHEN o.complement_raw < o.gap_raw THEN o.complement_raw ELSE o.gap_raw END as uncovered_raw');
        $over = 'ROUND(c.paid_raw - c.billed_raw, 4)';
        $due = 'ROUND(c.billed_raw + c.uncovered_raw - c.paid_raw, 4)';
        $invoiceDue = 'ROUND(c.billed_raw - c.paid_raw, 4)';
        $amounts = DB::query()->fromSub($uncovered, 'c')->where('c.uncovered_raw', '>', 0)
            ->select(['c.sales_order_id', 'c.order_number', 'c.due_date', 'c.customer_id', 'c.store_id', 'c.currency_code', 'c.invoice_id', 'c.invoice_number', 'c.stale_revision'])
            ->selectRaw('ROUND(c.uncovered_raw, 4) as uncovered_raw')
            ->selectRaw("ROUND((CASE WHEN {$due} > 0 THEN {$due} ELSE 0 END) - (CASE WHEN {$invoiceDue} > 0 THEN {$invoiceDue} ELSE 0 END), 4) as unbilled_raw")
            ->selectRaw("ROUND(CASE WHEN {$over} <= 0 THEN 0 WHEN {$over} < c.uncovered_raw THEN {$over} ELSE c.uncovered_raw END, 4) as absorbed_raw");

        return DB::query()->fromSub($amounts, 'coverage');
    }

    /**
     * O3 — confirmed orders WITHOUT any issued/superseded invoice on which more money is retained than the order is
     * worth after received returns (or a downward revision): owed back to the customer before any invoice exists.
     * `excess_raw` = (collections − refunds) − max(order TTC − received returns, 0). Only money allocated to the order
     * counts: an unallocated advance is not a refund obligation. Invoiced orders are covered by their documents
     * (over-collection above the invoice), so an order is never in both sources.
     */
    public function uninvoicedExcessQuery(Organization $organization, Carbon $asOf, ?Store $store): \Illuminate\Database\Query\Builder
    {
        $organizationId = (int) $organization->getKey();
        $orders = $this->orderLedgerQuery($organization, $asOf, $store)
            ->whereDate('sales_orders.sale_date', '<=', $asOf->toDateString())
            ->whereNotExists(fn ($bill) => $bill->selectRaw('1')->from('invoices as bill')
                ->whereColumn('bill.sales_order_id', 'sales_orders.id')->where('bill.organization_id', $organizationId)->where('bill.scope', Invoice::SCOPE_FULL)
                ->whereIn('bill.status', [InvoiceStatus::Issued->value, InvoiceStatus::Superseded->value]));
        $rows = DB::query()->fromSub($orders->toBase(), 'u')
            ->select(['u.id as sales_order_id', 'u.order_number', 'u.customer_id', 'u.customer_name', 'u.customer_company', 'u.store_id', 'u.currency_code'])
            ->selectRaw('ROUND(0 - u.outstanding_raw, 4) as excess_raw');

        return DB::query()->fromSub($rows, 'excess')->where('excess.excess_raw', '>', 0);
    }

    /**
     * @param  list<int>  $customerIds
     * @param  list<int>  $storeIds
     */
    private function uninvoicedExcessRows(Organization $organization, Carbon $asOf, array $customerIds, array $storeIds): Collection
    {
        return $this->uninvoicedExcessQuery($organization, $asOf, null)
            ->tap(fn ($query) => $this->whereCustomers($query, 'excess.customer_id', $customerIds))->whereIn('excess.store_id', $storeIds)
            ->whereRaw('excess.excess_raw >= ('.Money::payableThresholdSql('excess.currency_code').')')
            ->groupBy('excess.customer_id', 'excess.currency_code')->select('excess.customer_id', 'excess.currency_code')
            ->selectRaw('ROUND(COALESCE(SUM(excess.excess_raw), 0), 4) as owed')->get();
    }

    /** Remaining amount of the uncovered part of invoiced orders as of a date (payable at the currency precision). */
    public function uncoveredUnbilledAsOf(Organization $organization, Carbon $asOf, ?Store $store): string
    {
        $total = $this->uncoveredInvoicedQuery($organization, $asOf, $store)
            ->whereRaw('coverage.unbilled_raw >= ('.Money::payableThresholdSql('coverage.currency_code').')')
            ->selectRaw('ROUND(COALESCE(SUM(coverage.unbilled_raw), 0), 4) as total')->value('total');

        return Decimal::normalize((string) ($total ?? '0'));
    }

    /** What one order's payments cover beyond its issued invoice (FC033-D02), for the invoice page. */
    public function absorbedByUncoveredPart(SalesOrder $order): string
    {
        $amount = $this->uncoveredInvoicedQuery($order->organization, Carbon::parse(self::OPEN_ENDED_AS_OF), null)
            ->where('coverage.sales_order_id', $order->getKey())->value('absorbed_raw');

        return Decimal::normalize((string) ($amount ?? '0'));
    }

    /**
     * Confirmed orders that are not invoiced, as rows (customer, currency, due date, outstanding), plus the uncovered part
     * of invoiced orders: the two disjoint sources of the "unbilled" figure.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>  $storeIds
     */
    private function unbilledRows(Organization $organization, Carbon $asOf, array $customerIds, array $storeIds): \Illuminate\Database\Query\Builder
    {
        $organizationId = (int) $organization->getKey();
        $exposure = $this->orderExposureQuery($organization, $asOf, null)
            ->tap(fn ($query) => $this->whereCustomers($query, 'sales_orders.customer_id', $customerIds))->whereIn('sales_orders.store_id', $storeIds)
            ->whereNotExists(fn ($bill) => $bill->selectRaw('1')->from('invoices as bill')
                ->whereColumn('bill.sales_order_id', 'sales_orders.id')->where('bill.organization_id', $organizationId)->where('bill.scope', Invoice::SCOPE_FULL)
                ->whereIn('bill.status', [InvoiceStatus::Issued->value, InvoiceStatus::Superseded->value]));
        // CP-05: an order billed by partial invoices keeps here only what those invoices do not claim.
        $remainder = 'ROUND(e.outstanding_raw - COALESCE(sd.due_amount, 0), 4)';
        $uninvoiced = DB::query()->fromSub($exposure->toBase(), 'e')->leftJoinSub($this->sourcedDueByOrderQuery($organization, $asOf), 'sd', 'sd.sales_order_id', '=', 'e.id')
            ->whereRaw("{$remainder} >= (".Money::payableThresholdSql('e.currency_code').')')
            ->select(['e.customer_id', 'e.currency_code', 'e.due_date'])->selectRaw("{$remainder} as outstanding_raw")->addSelect('e.id as sales_order_id')
            ->selectRaw('0 as billed_part');
        $complements = $this->uncoveredInvoicedQuery($organization, $asOf, null)
            ->tap(fn ($query) => $this->whereCustomers($query, 'coverage.customer_id', $customerIds))->whereIn('coverage.store_id', $storeIds)
            ->whereRaw('coverage.unbilled_raw >= ('.Money::payableThresholdSql('coverage.currency_code').')')
            ->select(['coverage.customer_id', 'coverage.currency_code', 'coverage.due_date'])->selectRaw('coverage.unbilled_raw as outstanding_raw')
            ->addSelect('coverage.sales_order_id')->selectRaw('1 as billed_part');

        return DB::query()->fromSub($uninvoiced->unionAll($complements), 'exposure');
    }

    /**
     * Money received above an invoice that actually pays the uncovered part of the same order, per customer and currency.
     * It is deducted from the invoice-level over-collection so it is never reported as owed back.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>  $storeIds
     */
    private function absorbedRows(Organization $organization, Carbon $asOf, array $customerIds, array $storeIds): Collection
    {
        return $this->uncoveredInvoicedQuery($organization, $asOf, null)
            ->tap(fn ($query) => $this->whereCustomers($query, 'coverage.customer_id', $customerIds))->whereIn('coverage.store_id', $storeIds)
            ->whereRaw('coverage.absorbed_raw >= ('.Money::payableThresholdSql('coverage.currency_code').')')
            ->groupBy('coverage.customer_id', 'coverage.currency_code')->select('coverage.customer_id', 'coverage.currency_code')
            ->selectRaw('ROUND(COALESCE(SUM(coverage.absorbed_raw), 0), 4) as absorbed')->get();
    }

    private function creditedQuery(Organization $organization, Carbon $asOf): \Illuminate\Database\Query\Builder
    {
        return DB::table('credit_notes')->whereNull('credit_notes.sandbox_id')
            ->where('credit_notes.organization_id', $organization->getKey())
            ->where('credit_notes.status', 'issued')
            ->whereDate('credit_notes.credit_note_date', '<=', $asOf->toDateString())
            ->groupBy('credit_notes.sales_order_id')
            ->select('credit_notes.sales_order_id', DB::raw('SUM(credit_notes.total_incl_tax) as credited_amount'));
    }

    /** max(order TTC − returned, 0) − (collected − refunded), on the joined aggregates. */
    private function outstandingSql(): string
    {
        $returned = 'COALESCE(exp_returns.returned_amount, 0)';
        $commercial = "CASE WHEN sales_orders.total_incl_tax - {$returned} > 0 THEN sales_orders.total_incl_tax - {$returned} ELSE 0 END";

        return "{$commercial} - ({$this->netPaidSql()})";
    }

    private function netPaidSql(): string
    {
        return 'COALESCE(exp_collections.collected_amount, 0) - COALESCE(exp_refunds.refunded_amount, 0)';
    }

    /**
     * One page row, recomputed from the aggregated components with the
     * canonical per-order rule (exact 4-decimal arithmetic in PHP).
     *
     * @return array<string,mixed>
     */
    private function exposureRow(SalesOrder $order, array $parts, ?Carbon $overdueBasis = null): array
    {
        $summary = $this->payments->summaryFromAmounts(
            $order,
            (string) $order->getAttribute('collected_amount'),
            (string) $order->getAttribute('refunded_amount'),
            (string) $order->getAttribute('returned_amount'),
            $order->getAttribute('last_payment_date') !== null
                ? Carbon::parse((string) $order->getAttribute('last_payment_date'))->toDateString()
                : null,
        );

        // R06: overdue when any open portion is past ITS due date (a recent complement is not overdue with the order).
        $today = ($overdueBasis ?? Carbon::now())->toDateString();
        $overdue = collect($this->dueDates->split($summary['remaining'], $order->due_date?->toDateString(), $parts))
            ->contains(fn (array $portion) => $portion['due'] !== null && $portion['due'] < $today);

        return [
            'id' => $order->getKey(),
            'order_number' => $order->order_number,
            'sale_date' => $order->sale_date->toDateString(),
            'customer' => trim($order->customer_company ?: $order->customer_name ?: '') ?: '—',
            'store_id' => $order->store_id,
            'total_incl_tax' => $summary['commercial_total'],
            'paid_amount' => $summary['paid'],
            'outstanding' => $summary['remaining'],
            'payment_status' => $summary['status'],
            'last_payment_date' => $summary['last_payment_date'],
            // Additive (Finance clients): the order due date stamped at confirmation (null when none) and overdue flag.
            'due_date' => $order->due_date?->toDateString(),
            'is_overdue' => $overdue,
            'customer_id' => $order->customer_id,
        ];
    }

    /**
     * UX-22 — exposure rows (exactly the rows of the receivables register) enriched with the dated portions of each open balance
     * (R06 split of the order due date and its complements' own dates), so a work queue can age, bucket and sort them without any
     * second calculation. Batched: one parts query per 500 orders. `$orders` come from orderExposureQuery().
     *
     * @param  Collection<int, SalesOrder>  $orders
     * @return Collection<int, array<string, mixed>>
     */
    public function exposureRowsWithPortions(Organization $organization, Collection $orders, ?Carbon $overdueBasis = null): Collection
    {
        $parts = $this->dueDates->parts((int) $organization->getKey(), $orders->modelKeys());

        return $orders->map(function (SalesOrder $order) use ($parts, $overdueBasis) {
            $orderParts = $parts[(int) $order->getKey()] ?? [];
            $row = $this->exposureRow($order, $orderParts, $overdueBasis);

            return $row + ['currency_code' => (string) $order->currency_code, 'portions' => $this->dueDates->split($row['outstanding'], $row['due_date'], $orderParts)];
        })->values();
    }

    /** The organization-wide (or one-store) outstanding total as of a date — a single aggregate query. */
    public function totalAsOf(Organization $organization, Carbon $asOf, ?Store $store, bool $includePendingCredits = false, ?string $currency = null): string
    {
        // The CASE expression floors EACH invoice's own outstanding at zero
        // before it is summed — never after. An overpaid invoice (e.g. its
        // total was later reduced by a correction below what the order had
        // already collected) must never leave a negative contribution that
        // offsets other, unrelated invoices' positive balances in the total.
        // CASE is deliberately used instead of MySQL's GREATEST() so the
        // authoritative query behaves identically on MySQL and SQLite.
        $netOutstanding = $this->netBilledSql($includePendingCredits).' - COALESCE(paid.paid_amount, 0)';
        $result = $this->obligationsQuery($organization, $asOf, $store)
            ->when($currency, fn ($query) => $query->where('invoices.currency_code', $currency))
            ->selectRaw("COALESCE(SUM(CASE WHEN {$netOutstanding} > 0 THEN {$netOutstanding} ELSE 0 END), 0) as outstanding")
            ->value('outstanding');

        return Decimal::normalize((string) $result);
    }

    /**
     * One customer's position, computed ORDER BY ORDER and summed in two bounded SQL aggregates.
     *
     *  - `receivable`    : Σ over the customer's ISSUED invoices of max(invoice − its order's credit notes − its
     *                      order's net collections, 0). Same operands and same obligationsQuery() as
     *                      totalAsOf()/breakdownAsOf(), merely restricted to one customer and a set of stores — with
     *                      ONE deliberate difference: SETTLEMENT precision. A difference that rounds to zero at the
     *                      currency precision (0.0001 MAD) is not a payable amount (Money::outstanding(), the rule
     *                      that lets such an order be invoiced and that orderExposureQuery()/salesOrderReceivablesAsOf()
     *                      already apply), so it is not a receivable here. totalAsOf() stays LEDGER-exact because the
     *                      monthly situation proves "début + facturation − encaissements = fin" to the 0.0001.
     *  - `overcollected` : Σ of what customers paid ABOVE the net invoice of the same order (a distinct refund
     *                      obligation — see refundObligationAsOf(), same settlement threshold as `receivable`).
     *                      It is reported, never clamped away.
     *  - `unbilled`      : Σ of the remaining balance of the customer's confirmed orders that have NO issued or
     *                      superseded invoice (orderExposureQuery). Disjoint from `receivable` by construction:
     *                      an order is in exactly one of the two buckets, so a debt is never counted twice.
     *
     * Collections of one order can never reduce another order's balance: every payment/refund/credit-note
     * aggregate is grouped by sales_order_id and joined only to that order's own row. Test Mode rows are excluded
     * (sandbox_id IS NULL), every table is filtered by organization_id, and `$storeIds` is the caller's visible
     * stores (an empty list yields zeros — never "everything").
     *
     * `$asOf = null` means "every document, whatever its date": a customer profile is a current position, not a
     * period report, and a future-dated order/invoice (backdating permission allows any date) is still owed.
     *
     * @param  list<int>  $storeIds
     * @return array{receivable: string, overcollected: string, unbilled: string}
     */
    public function customerPositionAsOf(Organization $organization, int $customerId, array $storeIds, ?Carbon $asOf = null): array
    {
        $asOf ??= Carbon::parse(self::OPEN_ENDED_AS_OF);
        $zero = ['receivable' => '0.0000', 'overcollected' => '0.0000', 'unbilled' => '0.0000'];
        $storeIds = array_values(array_unique(array_map('intval', $storeIds)));
        if ($storeIds === []) {
            return $zero;
        }

        // Same operands as totalAsOf() / refundObligationAsOf(); parenthesized so SQL evaluates a − (b − c).
        // A difference that rounds to zero at the currency precision (0.0001 MAD) is not a payable amount: it is
        // neither a receivable nor a refund obligation (the same rule as Money::outstanding(), via its SQL twin).
        // ROUND(…, 4) keeps the internal 4-decimal scale exact — SQLite subtracts DECIMALs as binary floats
        // (13306.0001 − 13306.0000 = 9.99999999e-05), MySQL is exact.
        $netBilled = $this->netBilledSql(true);
        $netCollected = '(COALESCE(paid.paid_amount, 0))';
        $threshold = Money::payableThresholdSql('invoices.currency_code');
        $due = "ROUND({$netBilled} - {$netCollected}, 4)";
        $over = "ROUND({$netCollected} - {$netBilled}, 4)";
        $invoices = $this->obligationsQuery($organization, $asOf, null)
            ->where('invoices.customer_id', $customerId)
            ->whereIn('invoices.store_id', $storeIds)
            ->selectRaw("ROUND(COALESCE(SUM(CASE WHEN {$due} >= ({$threshold}) THEN {$due} ELSE 0 END), 0), 4) as receivable")
            ->selectRaw("ROUND(COALESCE(SUM(CASE WHEN {$over} >= ({$threshold}) THEN {$over} ELSE 0 END), 0), 4) as overcollected")
            ->first();

        $unbilled = $this->unbilledRows($organization, $asOf, [$customerId], $storeIds)
            ->selectRaw('ROUND(COALESCE(SUM(ROUND(outstanding_raw, 4)), 0), 4) as total')
            ->value('total');
        $absorbed = $this->absorbedRows($organization, $asOf, [$customerId], $storeIds)
            ->reduce(fn (string $sum, object $row) => Decimal::add($sum, (string) $row->absorbed), '0.0000');

        $beforeInvoice = $this->uninvoicedExcessRows($organization, $asOf, [$customerId], $storeIds)
            ->reduce(fn (string $sum, object $row) => Decimal::add($sum, (string) $row->owed), '0.0000');

        return [
            'receivable' => Decimal::normalize((string) ($invoices->receivable ?? '0')),
            'overcollected' => Decimal::add($this->nonNegative(Decimal::subtract((string) ($invoices->overcollected ?? '0'), $absorbed)), $beforeInvoice),
            'unbilled' => Decimal::normalize((string) ($unbilled ?? '0')),
        ];
    }

    /**
     * BULK customer positions (Finance clients accounts index / aging): the same operands as customerPositionAsOf()
     * (order-specific credits and net collections, settlement-precision threshold, Test Mode excluded) but grouped by
     * customer and currency in TWO bounded aggregate queries, whatever the number of customers. Never one query per
     * customer and never pooled across orders.
     *
     * Per (customer, currency): invoiced_gross, credited, net_invoiced, paid (net collections of the invoiced orders),
     * receivable (sum per invoice of max(net - paid, 0)), overdue (receivable whose due_date < $today), undated (receivable
     * with NO due date - never silently dated), not_due, bands 1-30 / 31-60 / 61-90 / 90+ (days past due as of $today),
     * overcollected (refund obligation) and unbilled (confirmed orders without an issued/superseded invoice).
     * `$asOf = null` means every document whatever its date (current position); `$today` is the overdue basis date.
     * ANONYMOUS_CUSTOMER in `$customerIds` also selects the documents without a customer, returned under that key.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>  $storeIds
     * @return array<int, array<string, mixed>> keyed by customer id; `mixed_currency` is true when several currencies exist (figures then null)
     */
    public function customerPositionsAsOf(Organization $organization, array $customerIds, array $storeIds, ?Carbon $asOf = null, ?Carbon $today = null): array
    {
        $customerIds = array_values(array_unique(array_map('intval', $customerIds)));
        $storeIds = array_values(array_unique(array_map('intval', $storeIds)));
        if ($customerIds === [] || $storeIds === []) {
            return [];
        }
        $asOf ??= Carbon::parse(self::OPEN_ENDED_AS_OF);
        $today ??= $asOf->copy();
        if ($today->year >= 2999) {
            $today = Carbon::now();
        }
        $day = $today->toDateString();
        $b1a = $today->copy()->subDays(30)->toDateString();
        $b1b = $today->toDateString(); // exclusive upper bounds: exact on MySQL DATE and on SQLite datetime text
        $b2a = $today->copy()->subDays(60)->toDateString();
        $b2b = $today->copy()->subDays(30)->toDateString();
        $b3a = $today->copy()->subDays(90)->toDateString();
        $b3b = $today->copy()->subDays(60)->toDateString();
        // 90+ = more than 90 days past due (day 91 onward): due strictly before today - 90, so no day falls between bands.
        $b4 = $today->copy()->subDays(90)->toDateString();

        $netBilled = $this->netBilledSql(true);
        $netCollected = '(COALESCE(paid.paid_amount, 0))';
        $threshold = Money::payableThresholdSql('invoices.currency_code');
        $due = "ROUND({$netBilled} - {$netCollected}, 4)";
        $over = "ROUND({$netCollected} - {$netBilled}, 4)";
        $open = "{$due} >= ({$threshold})";
        $sum = fn (string $condition) => "ROUND(COALESCE(SUM(CASE WHEN {$condition} THEN {$due} ELSE 0 END), 0), 4)";

        $invoiceRows = $this->obligationsQuery($organization, $asOf, null)
            ->tap(fn ($query) => $this->whereCustomers($query, 'invoices.customer_id', $customerIds))->whereIn('invoices.store_id', $storeIds)
            ->groupBy('invoices.customer_id', 'invoices.currency_code')
            ->select('invoices.customer_id', 'invoices.currency_code')
            ->selectRaw('ROUND(COALESCE(SUM(invoices.total_incl_tax), 0), 4) as invoiced_gross')
            ->selectRaw('ROUND(COALESCE(SUM(COALESCE(credits.credited_amount, 0)), 0), 4) as credited')
            ->selectRaw('ROUND(COALESCE(SUM(COALESCE(pending.pending_amount, 0)), 0), 4) as pending_credit')
            ->selectRaw('ROUND(COALESCE(SUM(COALESCE(paid.paid_amount, 0)), 0), 4) as paid')
            ->selectRaw($sum($open).' as receivable')
            ->selectRaw($sum("{$open} AND invoices.due_date IS NOT NULL AND invoices.due_date < ?").' as overdue', [$day])
            ->selectRaw($sum("{$open} AND invoices.due_date IS NULL").' as undated')
            ->selectRaw($sum("{$open} AND invoices.due_date >= ?").' as not_due', [$day])
            ->selectRaw($sum("{$open} AND invoices.due_date >= ? AND invoices.due_date < ?").' as band_1_30', [$b1a, $b1b])
            ->selectRaw($sum("{$open} AND invoices.due_date >= ? AND invoices.due_date < ?").' as band_31_60', [$b2a, $b2b])
            ->selectRaw($sum("{$open} AND invoices.due_date >= ? AND invoices.due_date < ?").' as band_61_90', [$b3a, $b3b])
            ->selectRaw($sum("{$open} AND invoices.due_date < ?").' as band_90_plus', [$b4])
            ->selectRaw("ROUND(COALESCE(SUM(CASE WHEN {$over} >= ({$threshold}) THEN {$over} ELSE 0 END), 0), 4) as overcollected")
            ->get();

        $unbilledRows = $this->unbilledRows($organization, $asOf, $customerIds, $storeIds)
            ->groupBy('customer_id', 'currency_code')->select('customer_id', 'currency_code')
            ->selectRaw('ROUND(COALESCE(SUM(ROUND(outstanding_raw, 4)), 0), 4) as unbilled')
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_overdue', [$day])
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date IS NULL THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_undated')
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date >= ? THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_not_due', [$day])
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date >= ? AND due_date < ? THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_band_1_30', [$b1a, $b1b])
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date >= ? AND due_date < ? THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_band_31_60', [$b2a, $b2b])
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date >= ? AND due_date < ? THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_band_61_90', [$b3a, $b3b])
            ->selectRaw('ROUND(COALESCE(SUM(CASE WHEN due_date < ? THEN ROUND(outstanding_raw, 4) ELSE 0 END), 0), 4) as unbilled_band_90_plus', [$b4])
            ->get();

        $zero = ['invoiced_gross', 'credited', 'pending_credit', 'paid', 'receivable', 'overdue', 'undated', 'not_due', 'band_1_30', 'band_31_60', 'band_61_90', 'band_90_plus', 'overcollected', 'unbilled',
            'unbilled_overdue', 'unbilled_undated', 'unbilled_not_due', 'unbilled_band_1_30', 'unbilled_band_31_60', 'unbilled_band_61_90', 'unbilled_band_90_plus'];
        $out = [];
        $merge = function (object $row) use (&$out, $zero) {
            $id = (int) $row->customer_id;
            $out[$id]['by_currency'][(string) $row->currency_code] ??= array_fill_keys($zero, '0.0000');
            foreach ($zero as $column) {
                if (property_exists($row, $column)) {
                    $out[$id]['by_currency'][(string) $row->currency_code][$column] = Decimal::normalize((string) $row->{$column});
                }
            }
        };
        foreach ($invoiceRows as $row) {
            $merge($row);
        }
        foreach ($unbilledRows as $row) {
            $merge($row);
        }
        foreach ($this->absorbedRows($organization, $asOf, $customerIds, $storeIds) as $row) {
            $id = (int) $row->customer_id;
            $currency = (string) $row->currency_code;
            if (isset($out[$id]['by_currency'][$currency])) {
                $out[$id]['by_currency'][$currency]['overcollected'] = $this->nonNegative(
                    Decimal::subtract($out[$id]['by_currency'][$currency]['overcollected'], (string) $row->absorbed));
            }
        }
        $this->applyComplementDueDates($out, $organization, $asOf, $today, $customerIds, $storeIds);
        // O3: money owed back on orders that are not invoiced, added to the invoice-level over-collection.
        foreach ($this->uninvoicedExcessRows($organization, $asOf, $customerIds, $storeIds) as $row) {
            $id = (int) $row->customer_id;
            $currency = (string) $row->currency_code;
            $out[$id]['by_currency'][$currency] ??= array_fill_keys($zero, '0.0000');
            $out[$id]['by_currency'][$currency]['overcollected'] = Decimal::add($out[$id]['by_currency'][$currency]['overcollected'], (string) $row->owed);
        }
        $result = [];
        foreach ($out as $id => $data) {
            $currencies = array_keys($data['by_currency']);
            $mixed = count($currencies) > 1;
            $figures = $mixed ? array_fill_keys($zero, null) : $data['by_currency'][$currencies[0]];
            $figures['net_invoiced'] = $mixed ? null : Decimal::subtract($figures['invoiced_gross'], $figures['credited']);
            // `by_currency` is additive: the scalar figures stay null for a multi-currency customer (never summed), the per-currency ones are reliable.
            $result[$id] = $figures + ['currency_code' => $mixed ? null : $currencies[0], 'mixed_currency' => $mixed, 'by_currency' => $data['by_currency']];
        }

        return $result;
    }

    /**
     * The customer filter of the bulk position queries. Real ids are a plain whereIn; ANONYMOUS_CUSTOMER adds `column IS NULL`.
     *
     * @param  Builder<SalesOrder>|\Illuminate\Database\Query\Builder  $query
     * @param  list<int>  $customerIds
     */
    private function whereCustomers($query, string $column, array $customerIds): void
    {
        $ids = array_values(array_filter($customerIds, fn (int $id) => $id !== self::ANONYMOUS_CUSTOMER));
        if (count($ids) === count($customerIds)) {
            $query->whereIn($column, $ids);

            return;
        }
        $query->where(fn ($customers) => $customers->whereIn($column, $ids)->orWhereNull($column));
    }

    /**
     * R06: moves the open amounts that belong to a later-dated complement from the order / invoice due-date bucket to
     * the bucket of the complement's own due date. Totals are unchanged.
     *
     * @param  array<int, array<string, mixed>>  $out  positions by customer and currency, adjusted in place
     * @param  list<int>  $customerIds
     * @param  list<int>  $storeIds
     */
    private function applyComplementDueDates(array &$out, Organization $organization, Carbon $asOf, Carbon $today, array $customerIds, array $storeIds): void
    {
        $organizationId = (int) $organization->getKey();
        $orderIds = DB::table('sales_order_addenda as a')
            ->join('sales_orders as s', fn ($join) => $join->on('s.id', '=', 'a.sales_order_id')->on('s.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organizationId)->whereNotNull('a.due_date')->whereNull('s.sandbox_id')
            ->tap(fn ($query) => $this->whereCustomers($query, 's.customer_id', $customerIds))->whereIn('s.store_id', $storeIds)->distinct()->pluck('s.id')->map(fn ($id) => (int) $id)->all();
        if ($orderIds === []) {
            return;
        }
        $parts = $this->dueDates->parts($organizationId, $orderIds);
        $netBilled = $this->netBilledSql(true);
        $invoiced = $this->obligationsQuery($organization, $asOf, null)
            ->whereIn('invoices.sales_order_id', $orderIds)->tap(fn ($query) => $this->whereCustomers($query, 'invoices.customer_id', $customerIds))->whereIn('invoices.store_id', $storeIds)
            ->whereRaw("ROUND({$netBilled} - COALESCE(paid.paid_amount, 0), 4) >= (".Money::payableThresholdSql('invoices.currency_code').')')
            ->select(['invoices.customer_id', 'invoices.currency_code', 'invoices.sales_order_id', 'invoices.due_date'])
            ->selectRaw("ROUND({$netBilled} - COALESCE(paid.paid_amount, 0), 4) as open_amount")->get();
        $unbilled = $this->unbilledRows($organization, $asOf, $customerIds, $storeIds)->whereIn('exposure.sales_order_id', $orderIds)
            ->select(['exposure.customer_id', 'exposure.currency_code', 'exposure.sales_order_id', 'exposure.due_date', 'exposure.billed_part'])
            ->selectRaw('ROUND(exposure.outstanding_raw, 4) as open_amount')->get();

        $fields = function (?string $due) use ($today): array {
            if ($due === null) {
                return ['undated'];
            }
            if ($due >= $today->toDateString()) {
                return ['not_due'];
            }
            $days = (int) Carbon::parse($due)->diffInDays($today->copy()->startOfDay());
            // Mirrors the bucket conditions of the position query exactly: every overdue day is in exactly one band.
            $band = match (true) {
                $days <= 30 => 'band_1_30',
                $days <= 60 => 'band_31_60',
                $days <= 90 => 'band_61_90',
                default => 'band_90_plus',
            };

            return ['overdue', $band];
        };
        $move = function (object $row, string $prefix, array $orderParts) use (&$out, $fields): void {
            $base = $row->due_date === null ? null : substr((string) $row->due_date, 0, 10);
            $id = (int) $row->customer_id;
            $currency = (string) $row->currency_code;
            foreach ($this->dueDates->split(Decimal::normalize((string) $row->open_amount), $base, $orderParts) as $portion) {
                if ($portion['due'] === $base || ! isset($out[$id]['by_currency'][$currency])) {
                    continue;
                }
                foreach ([[$base, false], [$portion['due'], true]] as [$due, $add]) {
                    foreach ($fields($due) as $field) {
                        // The invoice side has no "unbilled_" prefix; its overdue bands share the same names.
                        $key = $prefix.$field;
                        $current = $out[$id]['by_currency'][$currency][$key];
                        $out[$id]['by_currency'][$currency][$key] = $add ? Decimal::add($current, $portion['amount']) : Decimal::subtract($current, $portion['amount']);
                    }
                }
            }
        };
        foreach ($invoiced as $row) {
            $move($row, '', array_values(array_filter($parts[(int) $row->sales_order_id] ?? [], fn (array $part) => $part['billed'])));
        }
        foreach ($unbilled as $row) {
            // The uncovered part of an invoiced order holds only the complements that are not on its invoice.
            $move($row, 'unbilled_', array_values(array_filter($parts[(int) $row->sales_order_id] ?? [],
                fn (array $part) => (int) $row->billed_part === 0 || ! $part['billed'])));
        }
    }

    /** Issued invoice total minus issued credit notes, and (when asked) minus the returns still awaiting theirs. */
    private function netBilledSql(bool $includePendingCredits): string
    {
        return '(invoices.total_incl_tax - COALESCE(credits.credited_amount, 0)'.($includePendingCredits ? ' - COALESCE(pending.pending_amount, 0)' : '').')';
    }

    /**
     * R04 - received returns billed on the effective invoice with no issued credit note yet, per order. Customer
     * positions deduct them at once (the obligation exists from the physical reception); ledger figures made of issued
     * documents do not. A return leaves this set the moment its credit note is issued, so it is never counted twice.
     */
    public function pendingCreditQuery(Organization $organization, Carbon $asOf): \Illuminate\Database\Query\Builder
    {
        $organizationId = (int) $organization->getKey();
        $date = $asOf->toDateString();

        return DB::table('customer_return_lines as rl')
            ->join('customer_returns as r', fn ($join) => $join->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $organizationId)->whereNull('r.sandbox_id')->where('r.status', 'received')->whereNull('rl.invoice_line_id')
            ->where('r.received_at', '<', SalesOrderPaymentCalculator::endOfLocalDayUtc($organizationId, $asOf))
            ->whereExists(fn ($billed) => $billed->selectRaw('1')->from('invoice_lines as il')
                ->join('invoices as bi', fn ($join) => $join->on('bi.id', '=', 'il.invoice_id')->on('bi.organization_id', '=', 'il.organization_id'))
                ->whereColumn('il.sales_order_line_id', 'rl.sales_order_line_id')->whereColumn('il.organization_id', 'rl.organization_id')
                ->whereNull('bi.sandbox_id')->where('bi.status', InvoiceStatus::Issued->value)->whereDate('bi.invoice_date', '<=', $date)
                ->where(fn ($netted) => $netted->whereNull('rl.netted_invoice_id')->orWhereColumn('rl.netted_invoice_id', '!=', 'bi.id')))
            ->whereNotExists(fn ($credit) => $credit->selectRaw('1')->from('credit_note_lines as cl')
                ->join('credit_notes as c', 'c.id', '=', 'cl.credit_note_id')
                ->whereColumn('cl.customer_return_line_id', 'rl.id')->where('c.status', 'issued')->whereDate('c.credit_note_date', '<=', $date))
            ->groupBy('r.sales_order_id')
            ->select('r.sales_order_id')->selectRaw('SUM(rl.total_incl_tax) as pending_amount');
    }

    /** Amount of one order's received returns still awaiting a credit note. */
    public function pendingCreditFor(SalesOrder $order): string
    {
        $amount = DB::query()->fromSub($this->pendingCreditQuery($order->organization, Carbon::parse(self::OPEN_ENDED_AS_OF)), 'p')
            ->where('p.sales_order_id', $order->getKey())->value('pending_amount');

        return Decimal::normalize((string) ($amount ?? '0'));
    }

    /**
     * Customer money retained above the net issued-document obligation.
     * This is not a negative receivable: it is a distinct refund obligation.
     */
    public function refundObligationAsOf(Organization $organization, Carbon $asOf, ?Store $store, ?string $currency = null): string
    {
        $absorbed = $this->uncoveredInvoicedQuery($organization, $asOf, $store)
            ->when($currency, fn ($query) => $query->where('currency_code', $currency))
            ->selectRaw('ROUND(COALESCE(SUM(coverage.absorbed_raw), 0), 4) as total')->value('total');
        $beforeInvoice = $this->uninvoicedExcessQuery($organization, $asOf, $store)
            ->when($currency, fn ($query) => $query->where('currency_code', $currency))
            ->selectRaw('ROUND(COALESCE(SUM(excess.excess_raw), 0), 4) as total')->value('total');

        return Decimal::add(
            $this->nonNegative(Decimal::subtract($this->invoiceOverpaymentAsOf($organization, $asOf, $store, true, $currency), (string) ($absorbed ?? '0'))),
            (string) ($beforeInvoice ?? '0'),
        );
    }

    /**
     * Ledger figure only: net collections above the net ISSUED documents. The monthly situation's customer-position
     * identity (début + facturation − encaissements = fin) uses it; what is actually owed back is refundObligationAsOf().
     */
    public function invoiceOverpaymentAsOf(Organization $organization, Carbon $asOf, ?Store $store, bool $includePendingCredits = false, ?string $currency = null): string
    {
        // Keep each economic operand parenthesized. Without the parentheses,
        // SQL evaluates `net collected - invoice total - credits` from left
        // to right instead of `net collected - (invoice total - credits)`.
        $netBilled = $this->netBilledSql($includePendingCredits);
        $netCollected = '(COALESCE(paid.paid_amount, 0))';
        $result = $this->obligationsQuery($organization, $asOf, $store)
            ->when($currency, fn ($query) => $query->where('invoices.currency_code', $currency))
            // ROUND(…, 4) like every other obligation figure: SQLite subtracts DECIMALs as binary floats (913.57 - 456.785 came
            // back as 456.78499999999997), which the exact 4-decimal Decimal API rightly refuses. Exact no-op on MySQL DECIMAL(19,4).
            ->selectRaw("ROUND(COALESCE(SUM(CASE WHEN ROUND({$netCollected} - {$netBilled}, 4) > 0 THEN ROUND({$netCollected} - {$netBilled}, 4) ELSE 0 END), 0), 4) as obligation")
            ->value('obligation');

        return $this->nonNegative(Decimal::normalize((string) $result));
    }

    /**
     * Per-invoice detail of refundObligationAsOf(): the SAME query and the SAME operands, one row per invoice whose net collected
     * amount exceeds its net billed amount. Strictly per source document: an obligation is never offset against another order's
     * receivable. The page total always equals refundObligationAsOf() for the same date and store.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function refundObligationsBreakdownAsOf(Organization $organization, Carbon $asOf, ?Store $store, int $perPage = 30): LengthAwarePaginator
    {
        return $this->refundObligationRows($organization, $asOf, $store)
            ->orderByDesc('obligation')->orderBy('sales_order_id')
            ->paginate($perPage)->withQueryString()
            ->through(fn ($row) => [
                'invoice_id' => $row->id !== null ? (int) $row->id : null, 'invoice_number' => $row->invoice_number, 'sales_order_id' => (int) $row->sales_order_id, 'order_number' => $row->order_number,
                'customer_id' => $row->customer_id !== null ? (int) $row->customer_id : null, 'customer' => trim((string) ($row->customer_company ?: $row->customer_name)) ?: '—',
                'currency_code' => $row->currency_code, 'amount' => Decimal::normalize((string) $row->obligation), 'store_id' => (int) $row->store_id,
            ] + array_diff_key(ReturnRefundBoundary::split((string) $row->obligation, $row->currency_code), ['owed' => true]));
    }

    /**
     * UAT-FIX-03 closure — refundObligationByCurrencyAsOf() split, per source document, into what can actually be paid out
     * (ReturnRefundBoundary::refundable(), the rule the refund itself enforces) and the explicit rounding difference below the
     * currency's minor unit. Same rows as the breakdown; per currency owed = refundable + rounding_difference = the existing
     * obligation figure, so every reconciliation identity is unchanged. Nothing is written off or posted.
     *
     * @return array<string, array{owed: string, refundable: string, rounding_difference: string, rounding_documents: int}>
     */
    public function refundObligationSplitByCurrencyAsOf(Organization $organization, Carbon $asOf, ?Store $store): array
    {
        $out = [];
        $rows = DB::query()->fromSub($this->refundObligationRows($organization, $asOf, $store), 'split')
            ->orderBy('currency_code')->orderBy('sales_order_id')->get(['currency_code', 'obligation']);
        foreach ($rows as $row) {
            $currency = (string) $row->currency_code;
            $split = ReturnRefundBoundary::split((string) $row->obligation, $currency);
            $out[$currency] ??= ['owed' => '0.0000', 'refundable' => '0.0000', 'rounding_difference' => '0.0000', 'rounding_documents' => 0];
            foreach (['owed', 'refundable', 'rounding_difference'] as $key) {
                $out[$currency][$key] = Decimal::add($out[$currency][$key], $split[$key]);
            }
            $out[$currency]['rounding_documents'] += Decimal::compare($split['rounding_difference'], '0') !== 0 ? 1 : 0;
        }

        return $out;
    }

    /**
     * UX-R05 — refundObligationAsOf() split BY CURRENCY, from the very rows of the per-document breakdown (same query, same operands):
     * the scalar adds every currency together, which is only a meaningful figure in a single-currency organization. Per currency the
     * amounts are never added; for one currency the figure equals refundObligationAsOf().
     *
     * @return array<string, string> currency code => amount owed back (only currencies with an obligation)
     */
    public function refundObligationByCurrencyAsOf(Organization $organization, Carbon $asOf, ?Store $store): array
    {
        $out = [];
        $rows = DB::query()->fromSub($this->refundObligationRows($organization, $asOf, $store), 'by_currency')
            ->groupBy('currency_code')->select('currency_code')->selectRaw('ROUND(COALESCE(SUM(obligation), 0), 4) as total')->orderBy('currency_code')->get();
        foreach ($rows as $row) {
            $out[(string) $row->currency_code] = Decimal::normalize((string) $row->total);
        }

        return $out;
    }

    /**
     * The same rows grouped by order, for a bounded set of orders (document context only).
     *
     * @param  list<int>  $orderIds
     * @return array<int, string> sales order id => amount owed back
     */
    public function refundObligationByOrderAsOf(Organization $organization, array $orderIds, Carbon $asOf): array
    {
        return DB::query()->fromSub($this->refundObligationRows($organization, $asOf, null), 'by_order')->whereIn('sales_order_id', $orderIds)
            ->groupBy('sales_order_id')->select('sales_order_id')->selectRaw('ROUND(COALESCE(SUM(obligation), 0), 4) as total')->get()
            ->mapWithKeys(fn ($row) => [(int) $row->sales_order_id => Decimal::normalize((string) $row->total)])->all();
    }

    /** One row per source document owing money back (invoiced, or paid before any invoice). Shared by the breakdown and the per-currency total. */
    private function refundObligationRows(Organization $organization, Carbon $asOf, ?Store $store): \Illuminate\Database\Query\Builder
    {
        $netBilled = $this->netBilledSql(true);
        $netCollected = '(COALESCE(paid.paid_amount, 0))';

        $absorbed = $this->uncoveredInvoicedQuery($organization, $asOf, $store)->select(['coverage.sales_order_id', 'coverage.absorbed_raw']);
        $owed = "ROUND({$netCollected} - {$netBilled} - COALESCE(absorbed.absorbed_raw, 0), 4)";
        $invoiced = $this->obligationsQuery($organization, $asOf, $store)
            ->join('sales_orders', fn ($j) => $j->on('sales_orders.id', '=', 'invoices.sales_order_id')->on('sales_orders.organization_id', '=', 'invoices.organization_id'))
            ->leftJoinSub($absorbed, 'absorbed', 'absorbed.sales_order_id', '=', 'invoices.sales_order_id')
            ->whereRaw("{$owed} > 0")
            ->select([
                'invoices.id', 'invoices.invoice_number', 'invoices.customer_name', 'invoices.customer_company', 'invoices.sales_order_id', 'invoices.store_id',
                'sales_orders.order_number', 'sales_orders.customer_id', 'sales_orders.currency_code',
                DB::raw("{$owed} as obligation"),
            ]);

        $beforeInvoice = $this->uninvoicedExcessQuery($organization, $asOf, $store)
            ->selectRaw('NULL as id, NULL as invoice_number')
            ->addSelect(['excess.customer_name', 'excess.customer_company', 'excess.sales_order_id', 'excess.store_id', 'excess.order_number', 'excess.customer_id', 'excess.currency_code'])
            ->selectRaw('excess.excess_raw as obligation');

        return DB::query()->fromSub($invoiced->unionAll($beforeInvoice), 'owed');
    }

    /**
     * Paginated per-invoice breakdown as of a date, for the "Créances"
     * drill-down. Two DB round trips total regardless of page size — the
     * aggregate join for amounts, plus the page's own row fetch.
     */
    public function breakdownAsOf(Organization $organization, Carbon $asOf, ?Store $store, int $perPage = 30): LengthAwarePaginator
    {
        return $this->obligationsQuery($organization, $asOf, $store)
            ->select([
                'invoices.id',
                'invoices.invoice_number',
                'invoices.invoice_date',
                'invoices.customer_name',
                'invoices.customer_company',
                'invoices.sales_order_id',
                'invoices.store_id',
                DB::raw('invoices.total_incl_tax - COALESCE(credits.credited_amount, 0) as total_incl_tax'),
                DB::raw('COALESCE(paid.paid_amount, 0) as paid_amount'),
            ])
            ->orderBy('invoices.invoice_date')
            ->orderBy('invoices.id')
            ->paginate($perPage)
            ->through(fn ($row) => $this->toOutstandingRow($row));
    }

    /**
     * Payments posted within the period whose SalesOrder has no currently
     * Issued invoice at all ("payment before invoice" — an explicitly
     * legitimate state). These count fully in the global Encaissements total
     * but have no invoice obligation to net against yet, so they are the
     * reason the "début + facturation - encaissements = fin" identity can
     * legitimately not balance in a given month. Exposed for traceability,
     * never hidden.
     */
    public function unappliedPaymentsTotal(Organization $organization, FinancePeriod $period, ?Store $store, ?string $currency = null): string
    {
        $collections = DB::table('payments')
            ->where('payments.organization_id', $organization->getKey())
            ->where('payments.status', PaymentStatus::Posted->value)
            ->whereDate('payments.payment_date', '>=', $period->start->toDateString())
            ->whereDate('payments.payment_date', '<=', $period->end->toDateString())
            ->when($store, fn ($query) => $query->where('payments.store_id', $store->getKey()))
            ->whereExists(function ($query) use ($organization) {
                $query->select(DB::raw(1))
                    ->from('payment_allocations')
                    ->whereColumn('payment_allocations.payment_id', 'payments.id')
                    ->whereNotExists(function ($query) use ($organization) {
                        $query->select(DB::raw(1))
                            ->from('invoices')->whereNull('invoices.sandbox_id')->where('invoices.scope', Invoice::SCOPE_FULL)
                            ->whereColumn('invoices.sales_order_id', 'payment_allocations.sales_order_id')
                            ->where('invoices.organization_id', $organization->getKey())
                            ->where('invoices.status', InvoiceStatus::Issued->value);
                    });
            })
            ->when($currency, fn ($query) => $query->where('payments.currency_code', $currency))
            ->sum('payments.amount');

        $refunds = DB::table('payment_refunds')
            ->where('payment_refunds.organization_id', $organization->getKey())
            ->where('payment_refunds.status', 'posted')
            ->whereDate('payment_refunds.refund_date', '>=', $period->start->toDateString())
            ->whereDate('payment_refunds.refund_date', '<=', $period->end->toDateString())
            ->when($store, fn ($query) => $query->where('payment_refunds.store_id', $store->getKey()))
            ->whereNotExists(function ($query) use ($organization) {
                $query->select(DB::raw(1))
                    ->from('invoices')->whereNull('invoices.sandbox_id')->where('invoices.scope', Invoice::SCOPE_FULL)
                    ->whereColumn('invoices.sales_order_id', 'payment_refunds.sales_order_id')
                    ->where('invoices.organization_id', $organization->getKey())
                    ->where('invoices.status', InvoiceStatus::Issued->value);
            })
            ->when($currency, fn ($query) => $query->where('payment_refunds.currency_code', $currency))
            ->sum('payment_refunds.amount');

        // CP-05: money of those orders that settled a partial / consolidated invoice in the period did reduce the receivables.
        $settled = $this->settledQuery($organization, $period->end->toDateString())
            ->whereDate('st.effective_date', '>=', $period->start->toDateString())
            ->join('invoices as si', fn ($j) => $j->on('si.id', '=', 'st.invoice_id')->on('si.organization_id', '=', 'st.organization_id'))
            ->when($store, fn ($query) => $query->where('si.store_id', $store->getKey()))
            ->when($currency, fn ($query) => $query->where('si.currency_code', $currency))
            ->sum('st.amount');

        return Decimal::subtract(Decimal::subtract((string) $collections, (string) $refunds), Decimal::normalize((string) $settled));
    }

    /**
     * Batch-enrich an already-fetched set of sales_order_ids with their
     * posted-and-applicable-as-of-date paid amount, in exactly one query
     * regardless of how many orders are passed in. Used by
     * FinanceInvoiceReadModel so per-invoice paid/outstanding/fully_paid_at
     * never triggers N+1 — never call this inside a loop.
     *
     * @param  list<int>  $salesOrderIds
     * @return array<int, string> sales_order_id => paid amount as of $asOf
     */
    public function paidAmountsBySalesOrder(array $salesOrderIds, Carbon $asOf): array
    {
        if ($salesOrderIds === []) {
            return [];
        }

        // `pluck()` strips a raw expression down to whatever follows its last
        // "." — for an unaliased `SUM(payment_allocations.amount)` that means
        // it looks up a property that was never returned by the DB driver
        // (the driver names the column after the raw expression itself), so
        // every row plucks as null/undefined. An explicit `as amount` alias
        // makes the plucked key match the column PDO actually returns.
        $refunds = DB::table('payment_refunds')
            ->whereIn('sales_order_id', $salesOrderIds)
            ->where('status', 'posted')
            ->whereDate('refund_date', '<=', $asOf->toDateString())
            ->groupBy('sales_order_id')
            ->select('sales_order_id', DB::raw('SUM(amount) as refunded_amount'));

        return $this->allocationLedger($asOf->toDateString())
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->leftJoinSub($refunds, 'refunds', 'refunds.sales_order_id', '=', 'payment_allocations.sales_order_id')
            ->whereIn('payment_allocations.sales_order_id', $salesOrderIds)
            ->where('payments.status', PaymentStatus::Posted->value)
            ->groupBy('payment_allocations.sales_order_id')
            ->select('payment_allocations.sales_order_id', DB::raw('SUM(payment_allocations.amount) - COALESCE(MAX(refunds.refunded_amount), 0) as amount'))
            ->pluck('amount', 'payment_allocations.sales_order_id')
            ->map(fn ($amount) => Decimal::normalize((string) $amount))
            ->all();
    }

    /**
     * Every posted allocation for the given sales orders, ordered by payment
     * date, for deriving fully_paid_at by walking a running sum in PHP over
     * an already-fetched (bounded) batch — one query total, never per-order.
     * `payment_id` is included so a caller (e.g. the CA encaissé display
     * classification — "Paiement comptant" / "partiel" / "Solde") can locate
     * exactly which allocation in the order's payment history one specific
     * row corresponds to, without a second lookup.
     *
     * @param  list<int>  $salesOrderIds
     * @return array<int, list<array{payment_id: int, payment_date: string, amount: string}>> sales_order_id => ordered allocations
     */
    public function orderedAllocationsBySalesOrder(array $salesOrderIds, ?Carbon $asOf = null): array
    {
        if ($salesOrderIds === []) {
            return [];
        }

        return $this->allocationLedger($asOf?->toDateString() ?? '9999-12-31')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->whereIn('payment_allocations.sales_order_id', $salesOrderIds)
            ->where('payments.status', PaymentStatus::Posted->value)
            ->orderBy('payment_allocations.effective_date')
            ->orderBy('payments.id')
            ->get(['payment_allocations.sales_order_id', 'payments.id as payment_id', 'payment_allocations.effective_date as payment_date', 'payment_allocations.amount'])
            ->groupBy('sales_order_id')
            ->map(fn ($rows) => $rows->map(fn ($row) => [
                'payment_id' => (int) $row->payment_id,
                'payment_date' => Carbon::parse((string) $row->payment_date)->toDateString(),
                'amount' => Decimal::normalize((string) $row->amount),
            ])->all())
            ->all();
    }

    /**
     * Every outstanding-as-of-date invoice row, memory-safely streamed for
     * export (never materialized as one giant array/collection).
     *
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function cursorAsOf(Organization $organization, Carbon $asOf, ?Store $store): LazyCollection
    {
        return $this->obligationsQuery($organization, $asOf, $store)
            ->select([
                'invoices.id', 'invoices.invoice_number', 'invoices.invoice_date',
                'invoices.customer_name', 'invoices.customer_company', 'invoices.sales_order_id', 'invoices.store_id', 'invoices.currency_code',
                'invoices.subtotal_excl_tax', 'invoices.tax_total', DB::raw('invoices.total_incl_tax - COALESCE(credits.credited_amount, 0) as total_incl_tax'),
                DB::raw('COALESCE(paid.paid_amount, 0) as paid_amount'),
            ])
            ->orderBy('invoices.invoice_date')
            ->orderBy('invoices.id')
            ->cursor()
            ->map(fn ($row) => $this->toOutstandingRow($row));
    }

    /**
     * Allocation ledger as of a date, exposed under the alias `payment_allocations` so existing joins keep working.
     * An allocation counts from its effective date (NULL = the payment's own date: legacy rows and allocations made at receipt),
     * and a de-allocated one (payment_allocation_releases) still counts until the day it was released. Treasury (payment_date)
     * is never read here: a late allocation of an old advance moves the receivable, not the cash.
     */
    public function allocationLedger(string $date): \Illuminate\Database\Query\Builder
    {
        $live = DB::table('payment_allocations as pa')
            ->join('payments as pay', function ($join) {
                $join->on('pay.id', '=', 'pa.payment_id')->on('pay.organization_id', '=', 'pa.organization_id');
            })
            ->whereRaw('DATE(COALESCE(pa.effective_date, pay.payment_date)) <= ?', [$date])
            ->select('pa.organization_id', 'pa.payment_id', 'pa.sales_order_id', 'pa.amount')
            ->selectRaw('DATE(COALESCE(pa.effective_date, pay.payment_date)) as effective_date');
        $released = DB::table('payment_allocation_releases as rel')
            ->whereRaw('DATE(rel.effective_date) <= ?', [$date])->whereRaw('DATE(rel.released_date) > ?', [$date])
            ->select('rel.organization_id', 'rel.payment_id', 'rel.sales_order_id', 'rel.amount')
            ->selectRaw('DATE(rel.effective_date) as effective_date');

        return DB::query()->fromSub($live->unionAll($released), 'payment_allocations');
    }

    private function obligationsQuery(Organization $organization, Carbon $asOf, ?Store $store)
    {
        $collectionsSubquery = $this->allocationLedger($asOf->toDateString())
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.organization_id', $organization->getKey())
            ->where('payments.status', PaymentStatus::Posted->value)
            ->groupBy('payment_allocations.sales_order_id')
            ->select('payment_allocations.sales_order_id', DB::raw('SUM(payment_allocations.amount) as collected_amount'));

        $refundsSubquery = DB::table('payment_refunds')
            ->where('payment_refunds.organization_id', $organization->getKey())
            ->where('payment_refunds.status', 'posted')
            ->whereDate('payment_refunds.refund_date', '<=', $asOf->toDateString())
            ->groupBy('payment_refunds.sales_order_id')
            ->select('payment_refunds.sales_order_id', DB::raw('SUM(payment_refunds.amount) as refunded_amount'));

        $paidSubquery = DB::query()
            ->fromSub($collectionsSubquery, 'collections')
            ->leftJoinSub($refundsSubquery, 'refunds', 'refunds.sales_order_id', '=', 'collections.sales_order_id')
            ->select(
                'collections.sales_order_id',
                DB::raw('collections.collected_amount - COALESCE(refunds.refunded_amount, 0) as paid_amount'),
            );

        $creditsSubquery = $this->creditedQuery($organization, $asOf);
        $date = $asOf->toDateString();
        // CP-04/05: a partial / consolidated invoice is paid by the settlements attributed to IT and reduced by ITS credit notes;
        // a full invoice keeps the order-level rule. Each invoice row joins exactly one of the two keys ('o' order, 'i' invoice).
        $paidByKey = DB::query()->fromSub($paidSubquery, 'po')->selectRaw("'o' as kind, po.sales_order_id as ref, po.paid_amount")
            ->unionAll($this->settledQuery($organization, $date)->selectRaw("'i' as kind, st.invoice_id as ref, SUM(st.amount) as paid_amount")->groupBy('st.invoice_id'));
        $creditsByKey = DB::query()->fromSub($creditsSubquery, 'co')->selectRaw("'o' as kind, co.sales_order_id as ref, co.credited_amount")
            ->unionAll(DB::table('credit_notes as cn')->join('invoices as ci', fn ($j) => $j->on('ci.id', '=', 'cn.invoice_id')->on('ci.organization_id', '=', 'cn.organization_id'))
                ->whereNull('cn.sandbox_id')->where('cn.organization_id', $organization->getKey())->where('cn.status', 'issued')
                ->whereDate('cn.credit_note_date', '<=', $date)->where('ci.scope', '!=', Invoice::SCOPE_FULL)
                ->groupBy('cn.invoice_id')->selectRaw("'i' as kind, cn.invoice_id as ref, SUM(cn.total_incl_tax) as credited_amount"));
        $kind = "CASE WHEN invoices.scope = 'full' THEN 'o' ELSE 'i' END";
        $ref = "CASE WHEN invoices.scope = 'full' THEN invoices.sales_order_id ELSE invoices.id END";

        return DB::table('invoices')->whereNull('invoices.sandbox_id')
            ->leftJoinSub($paidByKey, 'paid', fn ($j) => $j->whereRaw("paid.kind = {$kind}")->whereRaw("paid.ref = {$ref}"))
            // Credit Notes remain linked to the exact historical Invoice they
            // credited, while the current effective Invoice may be a later
            // version after a POS addendum/exchange. Aggregate the economic
            // effect at the stable SalesOrder boundary (full invoices).
            ->leftJoinSub($creditsByKey, 'credits', fn ($j) => $j->whereRaw("credits.kind = {$kind}")->whereRaw("credits.ref = {$ref}"))
            ->leftJoinSub(DB::query()->fromSub($this->pendingCreditQuery($organization, $asOf), 'pf')->selectRaw("'o' as kind, pf.sales_order_id as ref, pf.pending_amount")
                ->unionAll($this->sourcedPendingQuery($organization, $asOf)->groupBy('il.invoice_id')->selectRaw("'i' as kind, il.invoice_id as ref, SUM(rl.total_incl_tax) as pending_amount")),
                'pending', fn ($j) => $j->whereRaw("pending.kind = {$kind}")->whereRaw("pending.ref = {$ref}"))
            ->where('invoices.organization_id', $organization->getKey())
            ->where('invoices.status', InvoiceStatus::Issued->value)
            ->whereDate('invoices.invoice_date', '<=', $asOf->toDateString())
            ->when($store, fn ($query) => $query->where('invoices.store_id', $store->getKey()));
    }

    /** CP-06: received return lines attributed to a partial / consolidated invoice line, with no issued credit note yet (aliases rl, il). */
    private function sourcedPendingQuery(Organization $organization, Carbon $asOf): \Illuminate\Database\Query\Builder
    {
        $organizationId = (int) $organization->getKey();
        $date = $asOf->toDateString();

        return DB::table('customer_return_lines as rl')
            ->join('customer_returns as r', fn ($join) => $join->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->join('invoice_lines as il', fn ($join) => $join->on('il.id', '=', 'rl.invoice_line_id')->on('il.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $organizationId)->whereNull('r.sandbox_id')->where('r.status', 'received')
            ->where('r.received_at', '<', SalesOrderPaymentCalculator::endOfLocalDayUtc($organizationId, $asOf))
            ->whereNotExists(fn ($credit) => $credit->selectRaw('1')->from('credit_note_lines as cl')
                ->join('credit_notes as c', 'c.id', '=', 'cl.credit_note_id')
                ->whereColumn('cl.customer_return_line_id', 'rl.id')->where('c.status', 'issued')->whereDate('c.credit_note_date', '<=', $date));
    }

    /** CP-05: settlement rows of posted payments effective on or before a date (alias st). */
    private function settledQuery(Organization $organization, string $date): \Illuminate\Database\Query\Builder
    {
        return DB::table('invoice_settlements as st')
            ->join('payments as sp', fn ($j) => $j->on('sp.id', '=', 'st.payment_id')->on('sp.organization_id', '=', 'st.organization_id'))
            ->where('st.organization_id', $organization->getKey())->where('sp.status', PaymentStatus::Posted->value)
            ->whereDate('st.effective_date', '<=', $date);
    }

    /**
     * CP-05: per order, what its parts of issued partial / consolidated invoices still claim (net billed - settled) as of a date.
     * The order's unbilled remainder is its outstanding balance minus this, so a debt is never counted twice.
     */
    public function sourcedDueByOrderQuery(Organization $organization, Carbon $asOf): \Illuminate\Database\Query\Builder
    {
        $organizationId = (int) $organization->getKey();
        $date = $asOf->toDateString();
        $billed = DB::table('invoice_line_sources as s')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $organizationId)->whereNull('i.sandbox_id')->where('i.scope', '!=', Invoice::SCOPE_FULL)
            ->where('i.status', InvoiceStatus::Issued->value)->whereDate('i.invoice_date', '<=', $date)
            ->groupBy('s.sales_order_id')->selectRaw('s.sales_order_id, SUM(s.total_incl_tax) as amount');
        $credited = DB::table('credit_notes as cn')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 'cn.invoice_id')->on('i.organization_id', '=', 'cn.organization_id'))
            ->where('cn.organization_id', $organizationId)->whereNull('cn.sandbox_id')->where('cn.status', 'issued')->where('i.scope', '!=', Invoice::SCOPE_FULL)
            ->whereDate('cn.credit_note_date', '<=', $date)
            ->groupBy('cn.sales_order_id')->selectRaw('cn.sales_order_id, SUM(cn.total_incl_tax) as amount');
        $settled = $this->settledQuery($organization, $date)->groupBy('st.sales_order_id')->selectRaw('st.sales_order_id, SUM(st.amount) as amount');
        $pending = $this->sourcedPendingQuery($organization, $asOf)->groupBy('r.sales_order_id')->selectRaw('r.sales_order_id, SUM(rl.total_incl_tax) as amount');

        return DB::query()->fromSub($billed, 'sb')
            ->leftJoinSub($credited, 'sc', 'sc.sales_order_id', '=', 'sb.sales_order_id')
            ->leftJoinSub($settled, 'ss', 'ss.sales_order_id', '=', 'sb.sales_order_id')
            ->leftJoinSub($pending, 'sp', 'sp.sales_order_id', '=', 'sb.sales_order_id')
            ->select('sb.sales_order_id')
            ->selectRaw('ROUND(sb.amount - COALESCE(sc.amount, 0) - COALESCE(sp.amount, 0) - COALESCE(ss.amount, 0), 4) as due_amount');
    }

    private function toOutstandingRow(object $row): array
    {
        $total = Decimal::normalize((string) $row->total_incl_tax);
        $paid = Decimal::normalize((string) $row->paid_amount);
        $outstanding = $this->nonNegative(Decimal::subtract($total, $paid));
        $status = $this->status($total, $paid);

        return [
            'id' => $row->id,
            'invoice_number' => $row->invoice_number,
            'invoice_date' => $row->invoice_date,
            'customer_name' => $row->customer_name,
            'customer_company' => $row->customer_company,
            'currency_code' => $row->currency_code ?? null,
            'sales_order_id' => $row->sales_order_id,
            'store_id' => $row->store_id,
            'subtotal_excl_tax' => isset($row->subtotal_excl_tax) ? Decimal::normalize((string) $row->subtotal_excl_tax) : null,
            'tax_total' => isset($row->tax_total) ? Decimal::normalize((string) $row->tax_total) : null,
            'total_incl_tax' => $total,
            'paid_amount' => $paid,
            'outstanding' => $outstanding,
            'status' => $status,
        ];
    }

    private function status(string $total, string $paid): string
    {
        if (Decimal::compare($paid, '0.0000') <= 0) {
            return 'unpaid';
        }

        return Decimal::compare($paid, $total) >= 0 ? 'paid' : 'partial';
    }

    /** A receivable can never be negative — an overpayment (e.g. a correction reduced the total below what was already collected) floors at zero, it never offsets another invoice's balance. */
    private function nonNegative(string $amount): string
    {
        return Decimal::compare($amount, '0.0000') < 0 ? '0.0000' : $amount;
    }
}
