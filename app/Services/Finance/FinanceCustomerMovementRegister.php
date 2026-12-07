<?php

namespace App\Services\Finance;

use App\Enums\PaymentMethod;
use App\Models\Organization;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Customer movement register (FC-03.3-F): every REAL customer money movement of a period, at TRANSACTION grain.
 *
 *   - one row per posted Payment (money in, on payment_date) — never per allocation, order, invoice or product line;
 *   - one row per posted PaymentRefund (money out, on refund_date) — a separate outgoing transaction, the original
 *     payment is never rewritten, even when it belongs to another (closed) period.
 *
 * It is a UNION of the two authoritative tables (the same inclusion rules as FinanceMonthlyReportService::encaissementsTotal()
 * and refundsTotal(), so the totals reconcile exactly with the Situation mensuelle). Reversed payments (erroneous records
 * corrected through the payment-correction workflow) are not money received and are excluded; they are counted in
 * summary()['corrected_count'] for transparency. Unconfirmed customer instruments are NOT payments (no row exists until the
 * instrument is cleared) — see instruments().
 *
 * Distinct concepts, never mixed: gross collections (in), executed refunds (out), net customer cash flow (in - out).
 * Issued-document turnover and receivables are other concepts, reported elsewhere and by the accountant package.
 *
 * Read-only. Production tables only (raw table queries, explicit organization_id).
 */
class FinanceCustomerMovementRegister
{
    public const TYPES = ['collection', 'advance', 'refund'];

    public const DIRECTIONS = ['in', 'out'];

    public const EXPORT_MAX_ROWS = 50000;

    /**
     * @param  array<string, mixed>  $input
     * @return array{financial_account_id: ?int, method: ?string, direction: ?string, type: ?string, search: ?string, status: ?string}
     */
    public function filters(array $input): array
    {
        $method = (string) ($input['method'] ?? '');
        $direction = (string) ($input['direction'] ?? '');
        $type = (string) ($input['type'] ?? '');

        return [
            'financial_account_id' => ! empty($input['financial_account_id']) ? (int) $input['financial_account_id'] : null,
            'method' => PaymentMethod::tryFrom($method)?->value,
            'direction' => in_array($direction, self::DIRECTIONS, true) ? $direction : null,
            'type' => in_array($type, self::TYPES, true) ? $type : null,
            // UX-20: free-text search (reference, external reference, customer, allocated order) and the informational « annulés » view.
            'search' => ($search = trim((string) ($input['search'] ?? ''))) !== '' ? mb_substr($search, 0, 100) : null,
            'status' => ($input['status'] ?? null) === 'reversed' ? 'reversed' : null,
        ];
    }

    /**
     * Gross / refunds / net plus the breakdown by financial account and by method, in one aggregate pass.
     *
     * @param  array<string, mixed>  $filters
     * @return array{gross: string, refunds: string, net: string, in_count: int, out_count: int, by_account: list<array<string, mixed>>, by_method: list<array<string, mixed>>, by_account_method: list<array<string, mixed>>}
     */
    public function totals(Organization $organization, FinancePeriod $period, ?Store $store, array $filters = []): array
    {
        $rows = DB::query()->fromSub($this->filtered($this->union($organization, $period, $store), $filters, $organization), 'u')
            ->selectRaw('u.financial_account_id, u.method, u.direction, u.currency_code, COUNT(*) as n, SUM(u.amount) as total')
            ->groupBy('u.financial_account_id', 'u.method', 'u.direction', 'u.currency_code')
            ->get();

        $accounts = $this->accountNames($organization, $rows->pluck('financial_account_id')->unique()->all());
        $inCount = $outCount = 0;
        $buckets = ['by_account' => [], 'by_method' => [], 'by_account_method' => []];
        $byCurrency = [];
        foreach ($rows as $row) {
            $amount = Decimal::normalize((string) $row->total);
            $currency = (string) $row->currency_code;
            $in = $row->direction === 'in';
            $in ? $inCount += (int) $row->n : $outCount += (int) $row->n;
            $side = $in ? 'incoming' : 'outgoing';
            $byCurrency[$currency] ??= ['incoming' => '0.0000', 'outgoing' => '0.0000'];
            $byCurrency[$currency][$side] = Decimal::add($byCurrency[$currency][$side], $amount);

            $accountName = $accounts[(int) $row->financial_account_id] ?? '—';
            $methodLabel = PaymentMethod::from($row->method)->operationalLabel();
            $slots = [
                'by_account' => [(string) $row->financial_account_id, ['financial_account_id' => (int) $row->financial_account_id, 'account' => $accountName]],
                'by_method' => [(string) $row->method, ['method' => $row->method, 'method_label' => $methodLabel]],
                'by_account_method' => [$row->financial_account_id.'|'.$row->method, ['financial_account_id' => (int) $row->financial_account_id, 'account' => $accountName, 'method' => $row->method, 'method_label' => $methodLabel]],
            ];
            // UX-R11: one bucket per (key, currency) — a payment method used in two currencies is two lines.
            foreach ($slots as $name => [$key, $identity]) {
                $key .= '|'.$currency;
                $bucket = $buckets[$name][$key] ?? $identity + ['currency_code' => $currency, 'incoming' => '0.0000', 'outgoing' => '0.0000', 'net' => '0.0000'];
                $bucket[$side] = Decimal::add($bucket[$side], $amount);
                $bucket['net'] = Decimal::subtract($bucket['incoming'], $bucket['outgoing']);
                $buckets[$name][$key] = $bucket;
            }
        }
        ksort($byCurrency);
        $gross = array_map(fn (array $c) => $c['incoming'], $byCurrency);
        $refunds = array_map(fn (array $c) => $c['outgoing'], $byCurrency);
        $net = array_map(fn (array $c) => Decimal::subtract($c['incoming'], $c['outgoing']), $byCurrency);
        $received = array_filter($gross, fn (string $amount) => Decimal::compare($amount, '0') !== 0);

        return [
            // A string for a platform-currency-only selection, otherwise {currency: amount} (CurrencyTotals).
            'gross' => CurrencyTotals::present($gross),
            'refunds' => CurrencyTotals::present($refunds),
            'net' => CurrencyTotals::present($net),
            'gross_by_currency' => $received,
            'refunds_by_currency' => $refunds,
            'net_by_currency' => $net,
            'in_count' => $inCount,
            'out_count' => $outCount,
            'by_account' => array_values($buckets['by_account']),
            'by_method' => array_values($buckets['by_method']),
            'by_account_method' => array_values($buckets['by_account_method']),
        ];
    }

    /**
     * UX-20 — payments of the period that were reversed / corrected (status `reversed`). INFORMATIONAL ONLY: a reversed payment is not
     * money (it is in no total of this register); this list lets a user find it and see why it was removed.
     *
     * @param  array<string, mixed>  $filters
     */
    public function reversedPage(Organization $organization, FinancePeriod $period, ?Store $store, array $filters, int $perPage = 30): LengthAwarePaginator
    {
        $f = $this->filters($filters);
        $like = $f['search'] === null ? null : '%'.addcslashes($f['search'], '\\%_').'%';
        $query = DB::table('payments as p')->where('p.organization_id', $organization->getKey())->where('p.status', 'reversed')
            ->when($store, fn ($q) => $q->where('p.store_id', $store->getKey()))
            ->whereDate('p.payment_date', '>=', $period->start->toDateString())->whereDate('p.payment_date', '<=', $period->end->toDateString())
            ->when($f['method'], fn ($q, $m) => $q->where('p.method', $m))->when($f['financial_account_id'], fn ($q, $a) => $q->where('p.financial_account_id', $a))
            // Same classification as the posted register: a payment without customer is an order collection, with a customer a customer settlement (« avance »).
            ->when($f['type'] === 'collection', fn ($q) => $q->whereNull('p.customer_id'))->when($f['type'] === 'advance', fn ($q) => $q->whereNotNull('p.customer_id'))
            ->when($f['type'] === 'refund', fn ($q) => $q->whereRaw('1 = 0'))
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('p.payment_number', 'like', $like)->orWhere('p.external_reference', 'like', $like)
                ->orWhereIn('p.customer_id', DB::table('customers')->where('organization_id', $organization->getKey())->where('display_name', 'like', $like)->select('id'))
                ->orWhereIn('p.id', DB::table('payment_allocations as pa')->join('sales_orders as so', 'so.id', '=', 'pa.sales_order_id')->where('pa.organization_id', $organization->getKey())
                    ->where(fn ($o) => $o->where('so.order_number', 'like', $like)->orWhere('so.customer_name', 'like', $like)->orWhere('so.customer_company', 'like', $like))->select('pa.payment_id'))));
        $total = (clone $query)->count();
        $page = max(1, (int) request()->query('page', 1));
        $found = $query->leftJoin('financial_accounts as fa', 'fa.id', '=', 'p.financial_account_id')->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->orderByDesc('p.payment_date')->orderByDesc('p.id')->forPage($page, $perPage)
            ->get(['p.id', 'p.payment_number', 'p.payment_date', 'p.method', 'p.amount', 'p.currency_code', 'p.reversed_at', 'p.reversal_reason', 'fa.name as account', 'c.display_name as customer', 'c.id as customer_id']);
        // A payment recorded on an order has no customer of its own: its customer is the one of the (first) allocated order.
        $viaOrder = $found->whereNull('customer_id')->isEmpty() ? collect() : DB::table('payment_allocations as pa')->join('sales_orders as so', 'so.id', '=', 'pa.sales_order_id')
            ->where('pa.organization_id', $organization->getKey())->whereIn('pa.payment_id', $found->whereNull('customer_id')->pluck('id')->all())->orderBy('pa.id')
            ->get(['pa.payment_id', 'so.customer_id', 'so.customer_name', 'so.customer_company'])->groupBy('payment_id')->map->first();
        $rows = $found->map(function ($r) use ($viaOrder) {
            $o = $viaOrder->get($r->id);
            if ($r->customer_id === null && $o !== null) {
                $r->customer_id = $o->customer_id;
                $r->customer = trim(($o->customer_company ?: $o->customer_name) ?: '') ?: null;
            }

            return $r;
        })
            ->map(fn ($r) => ['id' => (int) $r->id, 'reference' => $r->payment_number, 'date' => substr((string) $r->payment_date, 0, 10), 'method_label' => PaymentMethod::from($r->method)->operationalLabel(),
                'amount' => Decimal::normalize((string) $r->amount), 'currency_code' => $r->currency_code, 'account' => $r->account ?? '—', 'customer' => $r->customer ?? '—', 'customer_id' => $r->customer_id ? (int) $r->customer_id : null,
                'reversed_at' => $r->reversed_at ? substr((string) $r->reversed_at, 0, 10) : null, 'reason' => $r->reversal_reason ?: null])->all();

        return new LengthAwarePaginator($rows, $total, $perPage, $page, ['path' => request()->url(), 'query' => request()->query()]);
    }

    /** Number of payments of the period removed as erroneous records (status reversed) — informational, not money. */
    public function correctedCount(Organization $organization, FinancePeriod $period, ?Store $store): int
    {
        return DB::table('payments')->where('organization_id', $organization->getKey())->where('status', 'reversed')
            ->when($store, fn ($q) => $q->where('store_id', $store->getKey()))
            ->whereDate('payment_date', '>=', $period->start->toDateString())->whereDate('payment_date', '<=', $period->end->toDateString())
            ->count();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function page(Organization $organization, FinancePeriod $period, ?Store $store, array $filters, int $perPage = 30): LengthAwarePaginator
    {
        $query = $this->filtered($this->union($organization, $period, $store), $filters, $organization);
        $total = DB::query()->fromSub($query, 'u')->count();
        $page = max(1, (int) request()->query('page', 1));
        $rows = $this->ordered(DB::query()->fromSub($query, 'u')->select('u.*'))->forPage($page, $perPage)->get();

        return new LengthAwarePaginator($this->enrich($organization, $rows)->all(), $total, $perPage, $page, ['path' => request()->url(), 'query' => request()->query()]);
    }

    /**
     * Every row in display order, in bounded batches (memory-safe export).
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function cursor(Organization $organization, FinancePeriod $period, ?Store $store, array $filters = [], int $chunk = 500): LazyCollection
    {
        return LazyCollection::make(function () use ($organization, $period, $store, $filters, $chunk) {
            $query = $this->filtered($this->union($organization, $period, $store), $filters, $organization);
            $page = 1;
            $emitted = 0;
            while ($emitted < self::EXPORT_MAX_ROWS) {
                $rows = $this->ordered(DB::query()->fromSub($query, 'u')->select('u.*'))->forPage($page, $chunk)->get();
                if ($rows->isEmpty()) {
                    return;
                }
                foreach ($this->enrich($organization, $rows) as $row) {
                    yield $row;
                    $emitted++;
                }
                $page++;
            }
        });
    }

    /**
     * Customer instruments (cheques / effets) NOT yet cleared at period end: received, in portfolio or submitted.
     * They are commitments, never bank money; only clearing creates a Payment (and therefore a movement row).
     *
     * @return list<array<string, mixed>>
     */
    public function pendingInstruments(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $end = $period->end->toDateString();

        return DB::table('customer_payment_instruments as i')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->join('financial_accounts as fa', 'fa.id', '=', 'i.financial_account_id')
            ->leftJoin('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('i.organization_id', $organization->getKey())
            ->when($store, fn ($q) => $q->where('i.store_id', $store->getKey()))
            ->whereDate('i.received_date', '<=', $end)
            ->whereIn('i.state', ['received', 'in_portfolio', 'submitted'])
            ->orderBy('i.received_date')->orderBy('i.id')
            ->get(['i.id', 'i.type', 'i.instrument_number', 'i.state', 'i.amount', 'i.received_date', 'i.maturity_date', 'i.issuing_bank', 'c.display_name as customer', 'fa.name as account', 'fa.currency_code', 'o.order_number'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'currency_code' => $r->currency_code,
                'type' => $r->type === 'cheque' ? 'Chèque' : 'Effet',
                'number' => $r->instrument_number,
                'state' => $r->state,
                'state_label' => ['received' => 'Reçu', 'in_portfolio' => 'En portefeuille', 'submitted' => 'Remis en banque'][$r->state] ?? $r->state,
                'amount' => Decimal::normalize((string) $r->amount),
                'received_date' => substr((string) $r->received_date, 0, 10),
                'maturity_date' => $r->maturity_date ? substr((string) $r->maturity_date, 0, 10) : null,
                'bank' => $r->issuing_bank,
                'customer' => $r->customer,
                'account' => $r->account,
                'order_number' => $r->order_number,
            ])->all();
    }

    // ------------------------------------------------------------------ query

    private function union(Organization $organization, FinancePeriod $period, ?Store $store): Builder
    {
        $org = $organization->getKey();
        $from = $period->start->toDateString();
        $to = $period->end->toDateString();

        $payments = DB::table('payments as p')
            ->where('p.organization_id', $org)->where('p.status', 'posted')
            ->when($store, fn ($q) => $q->where('p.store_id', $store->getKey()))
            ->whereDate('p.payment_date', '>=', $from)->whereDate('p.payment_date', '<=', $to)
            ->selectRaw("'payment' as source_type, p.id as source_id, p.payment_date as movement_date, 0 as rank0, p.payment_number as reference, 'in' as direction,"
                .' p.amount as amount, p.method as method, p.financial_account_id as financial_account_id, p.store_id as store_id, p.customer_id as customer_id,'
                .' p.id as payment_id, NULL as sales_order_id, NULL as customer_return_id,'
                ." CASE WHEN p.customer_id IS NULL THEN 'collection' ELSE 'advance' END as movement_type,"
                .' p.notes as reason, p.external_reference as external_reference, p.currency_code as currency_code');

        $refunds = DB::table('payment_refunds as r')
            ->where('r.organization_id', $org)->where('r.status', 'posted')
            ->when($store, fn ($q) => $q->where('r.store_id', $store->getKey()))
            ->whereDate('r.refund_date', '>=', $from)->whereDate('r.refund_date', '<=', $to)
            ->selectRaw("'refund' as source_type, r.id as source_id, r.refund_date as movement_date, 1 as rank0, r.refund_number as reference, 'out' as direction,"
                .' r.amount as amount, r.method as method, r.financial_account_id as financial_account_id, r.store_id as store_id, NULL as customer_id,'
                ." r.payment_id as payment_id, r.sales_order_id as sales_order_id, r.customer_return_id as customer_return_id, 'refund' as movement_type,"
                .' r.reason as reason, NULL as external_reference, r.currency_code as currency_code');

        return $payments->unionAll($refunds);
    }

    /** @param array<string, mixed> $filters */
    private function filtered(Builder $union, array $filters, Organization $organization): Builder
    {
        $filters = $this->filters($filters);
        $query = DB::query()->fromSub($union, 'u')->select('u.*');
        if ($filters['search'] !== null) {
            $like = '%'.addcslashes($filters['search'], '\\%_').'%';
            $org = $organization->getKey();
            $orders = fn () => DB::table('sales_orders')->where('organization_id', $org)
                ->where(fn ($o) => $o->where('order_number', 'like', $like)->orWhere('customer_name', 'like', $like)->orWhere('customer_company', 'like', $like))->select('id');
            $query->where(fn ($q) => $q->where('u.reference', 'like', $like)->orWhere('u.external_reference', 'like', $like)
                ->orWhereIn('u.customer_id', DB::table('customers')->where('organization_id', $org)->where(fn ($c) => $c->where('display_name', 'like', $like)->orWhere('company_name', 'like', $like))->select('id'))
                ->orWhereIn('u.sales_order_id', $orders())
                ->orWhereIn('u.payment_id', DB::table('payment_allocations')->where('organization_id', $org)->whereIn('sales_order_id', $orders())->select('payment_id')));
        }
        if ($filters['financial_account_id']) {
            $query->where('u.financial_account_id', $filters['financial_account_id']);
        }
        if ($filters['method']) {
            $query->where('u.method', $filters['method']);
        }
        if ($filters['direction']) {
            $query->where('u.direction', $filters['direction']);
        }
        if ($filters['type']) {
            $query->where('u.movement_type', $filters['type']);
        }

        return $query;
    }

    private function ordered(Builder $query): Builder
    {
        return $query->orderBy('u.movement_date')->orderBy('u.rank0')->orderBy('u.source_id');
    }

    // ------------------------------------------------------------- enrichment

    /**
     * Batched enrichment (a fixed number of queries per page, never per row). Document references are informational
     * lookups keyed by order / return; they never multiply a row.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function enrich(Organization $organization, Collection $rows): Collection
    {
        $org = $organization->getKey();
        $paymentIds = $rows->where('source_type', 'payment')->pluck('source_id')->map(fn ($v) => (int) $v)->all();
        $refundPaymentIds = $rows->where('source_type', 'refund')->pluck('payment_id')->map(fn ($v) => (int) $v)->all();

        $allocations = $paymentIds === [] ? collect() : DB::table('payment_allocations as a')
            ->join('sales_orders as o', 'o.id', '=', 'a.sales_order_id')
            ->where('a.organization_id', $org)->whereIn('a.payment_id', $paymentIds)->where('a.amount', '>', 0)
            ->orderBy('a.id')
            ->get(['a.payment_id', 'a.sales_order_id', 'a.amount', 'o.order_number', 'o.customer_name', 'o.customer_company', 'o.customer_id as order_customer_id'])
            ->groupBy('payment_id');

        $refundOrderIds = $rows->where('source_type', 'refund')->pluck('sales_order_id')->map(fn ($v) => (int) $v)->unique()->all();
        $refundOrders = $refundOrderIds === [] ? collect() : DB::table('sales_orders')->where('organization_id', $org)->whereIn('id', $refundOrderIds)
            ->get(['id', 'order_number', 'customer_name', 'customer_company', 'customer_id'])->keyBy('id');

        $orderIds = $allocations->flatten(1)->pluck('sales_order_id')->merge($refundOrderIds)->unique()->values()->all();
        $invoices = $orderIds === [] ? collect() : DB::table('invoices')->whereNull('sandbox_id')->where('organization_id', $org)->where('status', 'issued')
            ->whereIn('sales_order_id', $orderIds)->orderBy('id')->get(['id', 'sales_order_id', 'invoice_number'])->groupBy('sales_order_id');

        $returnIds = $rows->where('source_type', 'refund')->pluck('customer_return_id')->filter()->map(fn ($v) => (int) $v)->unique()->all();
        $creditNotes = $returnIds === [] ? collect() : DB::table('credit_notes')->whereNull('sandbox_id')->where('organization_id', $org)->where('status', 'issued')
            ->whereIn('customer_return_id', $returnIds)->orderBy('id')->get(['customer_return_id', 'credit_note_number'])->groupBy('customer_return_id');

        $originals = collect();
        $allPaymentIds = array_values(array_unique(array_merge($paymentIds, $refundPaymentIds)));
        if ($allPaymentIds !== []) {
            $originals = DB::table('payments')->where('organization_id', $org)->whereIn('id', $allPaymentIds)->get(['id', 'payment_number', 'amount', 'payment_date', 'method'])->keyBy('id');
        }

        $customerIds = $rows->pluck('customer_id')->filter()->unique()->values()->all();
        $customers = $customerIds === [] ? collect() : DB::table('customers')->where('organization_id', $org)->whereIn('id', $customerIds)->pluck('display_name', 'id');
        $accounts = $this->accountNames($organization, $rows->pluck('financial_account_id')->unique()->all());
        $stores = DB::table('stores')->where('organization_id', $org)->whereIn('id', $rows->pluck('store_id')->unique()->all())->pluck('name', 'id');
        $clearedViaInstrument = $paymentIds === [] ? [] : DB::table('customer_payment_instruments')->where('organization_id', $org)
            ->whereIn('cleared_payment_id', $paymentIds)->pluck('instrument_number', 'cleared_payment_id')->all();

        return $rows->map(function ($row) use ($allocations, $refundOrders, $invoices, $creditNotes, $originals, $customers, $accounts, $stores, $clearedViaInstrument) {
            $isPayment = $row->source_type === 'payment';
            $alloc = $isPayment ? $allocations->get((int) $row->source_id, collect()) : collect();
            $order = ! $isPayment ? $refundOrders->get((int) $row->sales_order_id) : null;
            $orderIds = $isPayment ? $alloc->pluck('sales_order_id')->unique()->all() : [(int) $row->sales_order_id];
            $customer = $isPayment
                ? ($alloc->isNotEmpty() ? trim(($alloc->first()->customer_company ?: $alloc->first()->customer_name) ?: '') : ($customers[(int) $row->customer_id] ?? ''))
                : trim(($order?->customer_company ?: $order?->customer_name) ?: '');
            $allocated = $alloc->reduce(fn (string $sum, $a) => Decimal::add($sum, (string) $a->amount), '0.0000');
            $amount = Decimal::normalize((string) $row->amount);
            $original = $originals->get((int) $row->payment_id);
            $method = PaymentMethod::from($row->method);
            $in = $row->direction === 'in';

            return [
                'id' => $row->source_type.'-'.$row->source_id,
                'source_type' => $row->source_type,
                'source_id' => (int) $row->source_id,
                'payment_id' => (int) $row->payment_id,
                'reference' => $row->reference,
                'date' => substr((string) $row->movement_date, 0, 10),
                'type' => $row->movement_type,
                'type_label' => ['collection' => 'Encaissement', 'advance' => 'Avance client', 'refund' => $row->customer_return_id ? 'Remboursement retour' : 'Remboursement'][$row->movement_type],
                'direction' => $row->direction,
                'customer' => $customer !== '' ? $customer : '—',
                'store_id' => (int) $row->store_id,
                'store' => $stores[(int) $row->store_id] ?? '—',
                // UX-20 drill-down targets (additive): the customer account, the allocated orders and the issued invoices behind this movement.
                'customer_id' => ($row->customer_id ?: ($isPayment ? $alloc->first()?->order_customer_id : $order?->customer_id)) ?: null,
                'orders' => $isPayment ? $alloc->unique('sales_order_id')->map(fn ($a) => ['id' => (int) $a->sales_order_id, 'number' => $a->order_number])->values()->all() : array_values(array_filter([$order ? ['id' => (int) $order->id, 'number' => $order->order_number] : null])),
                'invoices' => collect($orderIds)->flatMap(fn ($id) => ($invoices->get((int) $id) ?? collect())->map(fn ($i) => ['id' => (int) $i->id, 'number' => $i->invoice_number]))->unique('id')->values()->all(),
                'order_numbers' => $isPayment ? $alloc->pluck('order_number')->unique()->values()->all() : array_filter([$order?->order_number]),
                'invoice_numbers' => collect($orderIds)->flatMap(fn ($id) => ($invoices->get((int) $id) ?? collect())->pluck('invoice_number'))->unique()->values()->all(),
                'credit_note_numbers' => $row->customer_return_id ? ($creditNotes->get((int) $row->customer_return_id) ?? collect())->pluck('credit_note_number')->unique()->values()->all() : [],
                'original_payment_reference' => $isPayment ? null : $original?->payment_number,
                'original_payment_date' => $isPayment ? null : ($original ? substr((string) $original->payment_date, 0, 10) : null),
                'method' => $row->method,
                'method_label' => $method->operationalLabel(),
                'financial_account_id' => (int) $row->financial_account_id,
                'account' => $accounts[(int) $row->financial_account_id] ?? '—',
                'incoming' => $in ? $amount : '0.0000',
                'outgoing' => $in ? '0.0000' : $amount,
                'currency_code' => $row->currency_code,
                'status' => 'posted',
                'status_label' => 'Comptabilisé',
                'reason' => $row->reason ?: null,
                'external_reference' => $row->external_reference ?: null,
                // UX-20 acceptance: ORIGINAL NATURE (how it was received) is kept apart from the CURRENT ALLOCATION STATE (what it settles today).
                // `type` / `type_label` keep their historical meaning (accounting exports); these keys are additive and display-only.
                'nature' => $isPayment ? ($row->movement_type === 'advance' ? 'customer_settlement' : 'order_payment') : null,
                'allocation_state' => $isPayment ? (Decimal::compare($allocated, '0.0000') <= 0 ? 'unallocated' : (Decimal::compare($allocated, $amount) >= 0 ? 'allocated' : 'partial')) : null,
                'allocated' => $isPayment ? $allocated : null,
                // Received before any issued invoice exists on the settled order(s): still an order receipt, not an advance.
                'pre_invoice' => $isPayment && $alloc->isNotEmpty() && collect($orderIds)->every(fn ($id) => ($invoices->get((int) $id) ?? collect())->isEmpty()),
                'unallocated' => $row->movement_type === 'advance' ? Decimal::subtract($amount, $allocated) : null,
                // A cheque booked straight as a Payment skips the cheque lifecycle (see docs): flagged, never reclassified.
                'instrument_note' => $isPayment && $row->method === 'cheque'
                    ? (isset($clearedViaInstrument[(int) $row->source_id]) ? 'Chèque compensé · '.$clearedViaInstrument[(int) $row->source_id] : 'Chèque saisi directement (hors cycle de compensation)')
                    : null,
            ];
        });
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function accountNames(Organization $organization, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('financial_accounts')->where('organization_id', $organization->getKey())->whereIn('id', $ids)
            ->get(['id', 'name', 'code'])->mapWithKeys(fn ($a) => [(int) $a->id => $a->name])->all();
    }
}
