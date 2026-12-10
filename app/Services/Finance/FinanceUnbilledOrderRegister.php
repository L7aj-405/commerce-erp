<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The register of confirmed sales orders that have NO issued invoice, whatever their payment and delivery state (Finance
 * clients, Commandes non facturées). One selection feeds the page rows, their count, the category counts, the indicators
 * and both exports.
 *
 * It is an operational register, not a receivable: settled orders belong to it and add nothing to any debt. Amounts come
 * from FinanceReceivablesService::orderLedgerQuery() and SalesOrderPaymentCalculator, as of the organization's today (the
 * register is the current situation, never a month-end reconstruction). Test Mode orders are excluded.
 *
 * "Invoiced" means an invoice of the order is issued or superseded — the rule the commercial exposure already applies. A
 * draft or cancelled invoice leaves the order in the register. An invoiced order comes back for the part its effective
 * invoice does not cover (a later POS complement, an unissued revision): its row states that part only, dated by the
 * complement, with the amounts of FinanceReceivablesService::uncoveredInvoicedQuery() (R05).
 */
class FinanceUnbilledOrderRegister
{
    private const BATCH = 500;

    public function __construct(
        private readonly FinanceReceivablesService $receivables,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly UnbilledOrderDelivery $delivery,
        private readonly UnbilledOrderSettlement $settlement,
        private readonly ObligationDueDates $dueDates,
    ) {}

    /**
     * `rows`: every order of the chosen category, across all pages, oldest sale first. `counts`: per category, under the
     * other filters. `indicators`: totals of `rows`, one set per currency.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, counts: array<string, int>, indicators: list<array<string, mixed>>, as_of: string}
     */
    public function selection(Organization $organization, UnbilledOrderFilters $filters): array
    {
        $asOf = BusinessTime::today($organization);

        $matching = $this->query($organization, $filters, $asOf)->get()->chunk(self::BATCH)
            ->flatMap(fn (Collection $batch) => $this->describe($organization, $batch->values(), $asOf))
            ->concat($this->uncoveredRows($organization, $filters, $asOf))
            ->filter(fn (array $row) => $this->matches($row, $filters))
            ->sortBy([['sale_date', 'asc'], ['id', 'asc']])
            ->values();

        $counts = ['all' => $matching->count()];
        foreach (['finalized', 'to_collect', 'to_finalize'] as $category) {
            $counts[$category] = $matching->where('category', $category)->count();
        }
        $rows = $filters->category === 'all' ? $matching : $matching->where('category', $filters->category)->values();

        return ['rows' => $rows, 'counts' => $counts, 'indicators' => $this->indicators($rows), 'as_of' => $asOf];
    }

    /**
     * UX-21 — counts and totals of the FULL register (every period, every category, no other filter), accumulated batch by
     * batch so that the whole register is never held in memory at once (the page already holds the filtered selection).
     * Equals `selection()` with the no-filter `all` category, row for row; only the memory profile differs.
     *
     * @return array{counts: array<string, int>, indicators: list<array<string, mixed>>}
     */
    public function register(Organization $organization, ?Store $store, int $batchSize = self::BATCH): array
    {
        $asOf = BusinessTime::today($organization);
        $filters = new UnbilledOrderFilters(null, $store, 'all');
        $fields = ['total_incl_tax', 'returned', 'net', 'collections', 'refunds', 'collected', 'outstanding'];
        $counts = ['all' => 0, 'finalized' => 0, 'to_collect' => 0, 'to_finalize' => 0];
        $totals = [];
        $accumulate = function (Collection $rows) use (&$counts, &$totals, $fields): void {
            foreach ($rows as $row) {
                $counts['all']++;
                $counts[$row['category']] = ($counts[$row['category']] ?? 0) + 1;
                $currency = (string) $row['currency_code'];
                $totals[$currency] ??= ['currency_code' => $currency, 'count' => 0] + array_fill_keys($fields, '0.0000');
                $totals[$currency]['count']++;
                foreach ($fields as $field) {
                    $totals[$currency][$field] = Decimal::add($totals[$currency][$field], $row[$field]);
                }
            }
        };

        $query = $this->query($organization, $filters, $asOf);
        for ($page = 1; ; $page++) {
            $batch = (clone $query)->forPage($page, $batchSize)->get();
            if ($batch->isEmpty()) {
                break;
            }
            $accumulate($this->describe($organization, $batch->values(), $asOf));
            if ($batch->count() < $batchSize) {
                break;
            }
        }
        $accumulate($this->uncoveredRows($organization, $filters, $asOf));
        ksort($totals);

        return ['counts' => $counts, 'indicators' => array_values($totals)];
    }

    /**
     * Totals per currency, in exact decimals. Each order's balance is floored at zero on its own before it is summed: one
     * order's excess never reduces another's debt.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function indicators(Collection $rows): array
    {
        $fields = ['total_incl_tax', 'returned', 'net', 'collections', 'refunds', 'collected', 'outstanding'];

        return $rows->groupBy('currency_code')->sortKeys()->map(function (Collection $group, string $currency) use ($fields) {
            $totals = ['currency_code' => $currency, 'count' => $group->count()];
            foreach ($fields as $field) {
                $totals[$field] = $group->reduce(fn (string $sum, array $row) => Decimal::add($sum, $row[$field]), '0.0000');
            }

            return $totals;
        })->values()->all();
    }

    /** @return Builder<SalesOrder> the unbilled confirmed orders, narrowed by what the database can decide */
    private function query(Organization $organization, UnbilledOrderFilters $filters, string $asOf): Builder
    {
        $organizationId = (int) $organization->getKey();

        return $this->search($this->receivables->orderLedgerQuery($organization, Carbon::parse($asOf), $filters->store), $filters)
            ->addSelect(['sales_orders.source', 'sales_orders.fulfillment_status', 'sales_orders.subtotal_excl_tax',
                'sales_orders.discount_total', 'sales_orders.tax_total'])
            ->whereNotExists(fn ($bill) => $bill->selectRaw('1')->from('invoices as bill')
                ->whereColumn('bill.sales_order_id', 'sales_orders.id')->where('bill.organization_id', $organizationId)
                ->whereIn('bill.status', [InvoiceStatus::Issued->value, InvoiceStatus::Superseded->value]))
            ->when($filters->period !== null, fn (Builder $query) => $query
                ->whereDate('sales_orders.sale_date', '>=', $filters->period->start->toDateString())
                ->whereDate('sales_orders.sale_date', '<=', $filters->period->end->toDateString()))
            ->when($filters->dateType === 'sale' && $filters->dateFrom !== null, fn (Builder $query) => $query->whereDate('sales_orders.sale_date', '>=', $filters->dateFrom))
            ->when($filters->dateType === 'sale' && $filters->dateTo !== null, fn (Builder $query) => $query->whereDate('sales_orders.sale_date', '<=', $filters->dateTo))
            ->orderBy('sales_orders.sale_date')->orderBy('sales_orders.id');
    }

    /**
     * A bounded number of queries per batch, whatever its size.
     *
     * @param  Collection<int, SalesOrder>  $orders
     * @return Collection<int, array<string, mixed>>
     */
    private function describe(Organization $organization, Collection $orders, string $asOf): Collection
    {
        $organizationId = (int) $organization->getKey();
        $ids = $orders->map(fn (SalesOrder $order) => (int) $order->getKey())->all();
        $stores = DB::table('stores')->where('organization_id', $organizationId)->pluck('name', 'id');
        $drafts = DB::table('invoices')->where('organization_id', $organizationId)->whereNull('sandbox_id')->whereIn('sales_order_id', $ids)
            ->where('status', InvoiceStatus::Draft->value)->orderBy('id')->pluck('id', 'sales_order_id');
        $deliveries = $this->delivery->forOrders($organization, $orders->mapWithKeys(fn (SalesOrder $order) => [(int) $order->getKey() => $order->fulfillment_status->value]));

        $summaries = [];
        $settled = [];
        foreach ($orders as $order) {
            $summary = $this->payments->summaryFromAmounts($order, (string) $order->getAttribute('collected_amount'),
                (string) $order->getAttribute('refunded_amount'), (string) $order->getAttribute('returned_amount'));
            $id = (int) $order->getKey();
            $summaries[$id] = $summary + ['payment_status' => $this->paymentStatus($order, $summary)];
            if ($summaries[$id]['payment_status'] === 'paid') {
                $settled[$id] = ['total' => (string) $order->total_incl_tax, 'currency' => $order->currency_code, 'paid' => $summary['paid']];
            }
        }
        $settlements = $this->settlement->dates($organization, $settled, $asOf);
        $today = Carbon::parse($asOf);
        $parts = $this->dueDates->parts($organizationId, $ids);

        return $orders->map(function (SalesOrder $order) use ($summaries, $deliveries, $settlements, $stores, $drafts, $today, $asOf, $parts) {
            $id = (int) $order->getKey();
            $summary = $summaries[$id];
            $delivery = $deliveries[$id];
            $settledOn = $settlements[$id] ?? null;
            $category = $this->category($summary, $delivery['status']);
            $finalizedOn = $category === 'finalized' && $delivery['date'] !== null && $settledOn !== null ? max($delivery['date'], $settledOn) : null;
            $dueDate = $order->due_date?->toDateString();

            return [
                'id' => $id,
                'order_number' => $order->order_number,
                'sale_date' => $order->sale_date->toDateString(),
                'customer' => trim($order->customer_company ?: $order->customer_name ?: '') ?: '—',
                'customer_id' => $order->customer_id,
                'store_id' => (int) $order->store_id,
                'store' => (string) ($stores[$order->store_id] ?? ''),
                'source' => $order->source->value,
                'currency_code' => $order->currency_code,
                'net_excl_tax' => Decimal::subtract((string) $order->subtotal_excl_tax, (string) $order->discount_total),
                'tax_total' => Decimal::normalize((string) $order->tax_total),
                'total_incl_tax' => Decimal::normalize((string) $order->total_incl_tax),
                'returned' => $summary['returned'],
                'net' => $summary['commercial_total'],
                'collections' => $summary['collected'],
                'refunds' => $summary['refunded'],
                'collected' => $summary['paid'],
                'outstanding' => $summary['remaining'],
                'delivery_status' => $delivery['status'],
                'delivery_date' => $delivery['date'],
                'payment_status' => $summary['payment_status'],
                'settlement_date' => $settledOn,
                'invoice_status' => $drafts->has($id) ? 'draft' : 'none',
                'draft_invoice_id' => $drafts->has($id) ? (int) $drafts[$id] : null,
                'category' => $category,
                'finalized_on' => $finalizedOn,
                'age_days' => $finalizedOn === null ? null : max(0, (int) Carbon::parse($finalizedOn)->diffInDays($today, false)),
                'due_date' => $dueDate,
                // R06: overdue when any open portion is past its own due date.
                'is_overdue' => $this->isOverdue($summary['remaining'], $dueDate, $parts[$id] ?? [], $asOf),
            ];
        });
    }

    /** @param  list<array{due: string, amount: string}>  $parts */
    private function isOverdue(string $outstanding, ?string $dueDate, array $parts, string $asOf): bool
    {
        return collect($this->dueDates->split($outstanding, $dueDate, $parts))
            ->contains(fn (array $portion) => $portion['due'] !== null && $portion['due'] < $asOf);
    }

    /**
     * R05: invoiced orders with an uncovered part, as register rows stating that part only.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function uncoveredRows(Organization $organization, UnbilledOrderFilters $filters, string $asOf): Collection
    {
        $organizationId = (int) $organization->getKey();
        $coverage = $this->receivables->uncoveredInvoicedQuery($organization, Carbon::parse($asOf), $filters->store)->get()->keyBy('sales_order_id');
        if ($coverage->isEmpty()) {
            return collect();
        }
        $ids = $coverage->keys()->map(fn ($id) => (int) $id)->all();
        $orders = $this->search($this->receivables->orderLedgerQuery($organization, Carbon::parse($asOf), $filters->store), $filters)
            ->addSelect(['sales_orders.source', 'sales_orders.fulfillment_status', 'sales_orders.subtotal_excl_tax', 'sales_orders.discount_total', 'sales_orders.tax_total'])
            ->whereIn('sales_orders.id', $ids)->get();
        $complements = DB::table('sales_order_lines as l')
            ->join('sales_order_addenda as a', fn ($join) => $join->on('a.id', '=', 'l.sales_order_addendum_id')->on('a.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $organizationId)->whereIn('l.sales_order_id', $ids)
            ->whereNotExists(fn ($covered) => $covered->selectRaw('1')->from('invoice_lines as il')
                ->join('invoices as i', fn ($join) => $join->on('i.id', '=', 'il.invoice_id')->on('i.organization_id', '=', 'il.organization_id'))
                ->whereColumn('il.sales_order_line_id', 'l.id')->whereColumn('il.organization_id', 'l.organization_id')
                ->whereNull('i.sandbox_id')->where('i.status', InvoiceStatus::Issued->value))
            ->select(['l.sales_order_id', 'a.created_at', 'l.subtotal_excl_tax', 'l.discount_amount', 'l.tax_amount', 'l.total_incl_tax'])
            ->selectRaw($this->returnedOnLine('total_incl_tax').' as returned_total')
            ->selectRaw($this->returnedOnLine('subtotal_excl_tax - rl.discount_amount').' as returned_net')
            ->selectRaw($this->returnedOnLine('tax_amount').' as returned_tax')
            ->get()->groupBy('sales_order_id');
        $invoices = DB::table('invoices')->where('organization_id', $organizationId)->whereIn('id', $coverage->pluck('invoice_id'))
            ->get(['id', 'subtotal_excl_tax', 'discount_total', 'tax_total'])->keyBy('id');
        $parts = $this->dueDates->parts($organizationId, $ids);

        return $orders->chunk(self::BATCH)->flatMap(fn (Collection $batch) => $this->describe($organization, $batch->values(), $asOf))
            ->map(function (array $row) use ($coverage, $complements, $invoices, $parts, $organization, $asOf, $orders) {
                $id = $row['id'];
                $covered = $coverage[$id];
                $lines = $complements->get($id) ?? collect();
                $sum = fn (string $field) => $lines->reduce(fn (string $carry, object $line) => Decimal::add($carry, Decimal::normalize((string) $line->{$field})), '0.0000');
                $value = Decimal::normalize((string) $covered->uncovered_raw);
                $outstanding = Money::outstanding(Decimal::normalize((string) $covered->unbilled_raw), '0.0000', $row['currency_code']);
                $collected = Decimal::subtract($value, Decimal::normalize((string) $covered->unbilled_raw));
                if ((int) $covered->stale_revision === 1 || $lines->isEmpty()) {
                    // A revision replaced the lines: the difference with the effective invoice, at header level.
                    $order = $orders->firstWhere('id', $id);
                    $invoice = $invoices[$covered->invoice_id];
                    $gross = $value;
                    $returned = '0.0000';
                    $netExclTax = Decimal::subtract(Decimal::subtract((string) $order->subtotal_excl_tax, (string) $order->discount_total),
                        Decimal::subtract((string) $invoice->subtotal_excl_tax, (string) $invoice->discount_total));
                    $tax = Decimal::subtract((string) $order->tax_total, (string) $invoice->tax_total);
                    $reference = $row['sale_date'];
                } else {
                    $gross = $sum('total_incl_tax');
                    $returned = $sum('returned_total');
                    $netExclTax = Decimal::subtract(Decimal::subtract($sum('subtotal_excl_tax'), $sum('discount_amount')), $sum('returned_net'));
                    $tax = Decimal::subtract($sum('tax_amount'), $sum('returned_tax'));
                    // The commercial reference of the amount is the complement, not the original sale.
                    $reference = BusinessTime::toLocal($organization, Carbon::parse((string) $lines->max('created_at'), 'UTC'))->toDateString();
                }
                $orderParts = array_values(array_filter($parts[$id] ?? [], fn (array $part) => ! $part['billed']));
                $portions = $this->dueDates->split($outstanding, $row['due_date'], $orderParts);
                $payment = match (true) {
                    Decimal::compare($outstanding, '0') === 0 => 'paid',
                    Decimal::compare($collected, '0') === 0 => 'unpaid',
                    default => 'partial',
                };
                $category = $this->category(['remaining' => $outstanding, 'payment_status' => $payment], $row['delivery_status']);

                return array_replace($row, [
                    'sale_date' => $reference,
                    'net_excl_tax' => $netExclTax, 'tax_total' => $tax, 'total_incl_tax' => $gross, 'returned' => $returned,
                    'net' => $value, 'collections' => $collected, 'refunds' => '0.0000', 'collected' => $collected, 'outstanding' => $outstanding,
                    'payment_status' => $payment, 'category' => $category, 'settlement_date' => null, 'finalized_on' => null, 'age_days' => null,
                    'invoice_status' => 'complement',
                    'due_date' => $portions[0]['due'] ?? ($orderParts[0]['due'] ?? $row['due_date']),
                    'is_overdue' => $this->isOverdue($outstanding, $row['due_date'], $orderParts, $asOf),
                ]);
            })
            ->filter(fn (array $row) => ($filters->period === null || ($row['sale_date'] >= $filters->period->start->toDateString() && $row['sale_date'] <= $filters->period->end->toDateString()))
                && ($filters->dateType !== 'sale' || (($filters->dateFrom === null || $row['sale_date'] >= $filters->dateFrom) && ($filters->dateTo === null || $row['sale_date'] <= $filters->dateTo))))
            ->values();
    }

    private function returnedOnLine(string $column): string
    {
        return "(SELECT COALESCE(SUM(rl.{$column}), 0) FROM customer_return_lines rl JOIN customer_returns r ON r.id = rl.customer_return_id AND r.organization_id = rl.organization_id"
            ." WHERE rl.organization_id = l.organization_id AND rl.sales_order_line_id = l.id AND r.status = 'received')";
    }

    /** @param  Builder<SalesOrder>  $query */
    private function search(Builder $query, UnbilledOrderFilters $filters): Builder
    {
        return $query->when($filters->search !== null, function (Builder $query) use ($filters) {
            // The typed text is a literal: % and _ are not wildcards.
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters->search).'%';
            $query->where(fn (Builder $match) => $match
                ->whereRaw("sales_orders.order_number LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("sales_orders.customer_name LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("sales_orders.customer_company LIKE ? ESCAPE '!'", [$like]));
        });
    }

    /** @param  array{commercial_total: string, returned: string, remaining: string, paid: string}  $summary */
    private function paymentStatus(SalesOrder $order, array $summary): string
    {
        return match (true) {
            Decimal::compare($summary['returned'], '0') > 0 && Decimal::compare($summary['commercial_total'], '0') === 0 => 'fully_returned',
            Decimal::compare((string) $order->total_incl_tax, '0') === 0 => 'zero_value',
            Decimal::compare($summary['remaining'], '0') === 0 => 'paid',
            Decimal::compare($summary['paid'], '0') === 0 => 'unpaid',
            default => 'partial',
        };
    }

    /**
     * Mutually exclusive: money still owed comes first; a settled order is "to finalize" until its delivery is proven
     * complete; a delivered, genuinely paid order is a finalized sale. What remains (delivered orders of no value or fully
     * returned) is an exception, listed under "all" only.
     *
     * @param  array{remaining: string, payment_status: string}  $summary
     */
    private function category(array $summary, string $delivery): string
    {
        return match (true) {
            Decimal::compare($summary['remaining'], '0') > 0 => 'to_collect',
            ! in_array($delivery, ['delivered', 'direct'], true) => 'to_finalize',
            $summary['payment_status'] === 'paid' => 'finalized',
            default => 'exception',
        };
    }

    /** @param  array<string, mixed>  $row  the filters that depend on derived values */
    private function matches(array $row, UnbilledOrderFilters $filters): bool
    {
        if ($filters->payment !== null && $row['payment_status'] !== $filters->payment) {
            return false;
        }
        if ($filters->delivery !== null && $row['delivery_status'] !== $filters->delivery) {
            return false;
        }
        if ($filters->dateType !== 'sale' && $filters->hasDateRange()) {
            // A missing date satisfies no interval.
            $date = $row[$filters->dateType === 'delivery' ? 'delivery_date' : 'settlement_date'];
            if ($date === null || ($filters->dateFrom !== null && $date < $filters->dateFrom) || ($filters->dateTo !== null && $date > $filters->dateTo)) {
                return false;
            }
        }
        if ($filters->age !== null) {
            [$min, $max] = UnbilledOrderFilters::AGES[$filters->age];

            return $row['age_days'] !== null && $row['age_days'] >= $min && ($max === null || $row['age_days'] <= $max);
        }

        return true;
    }
}
