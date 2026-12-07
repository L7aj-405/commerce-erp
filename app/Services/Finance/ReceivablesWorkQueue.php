<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * UX-22 — the receivables WORK QUEUE ("Créances"): the existing authoritative order exposure (FinanceReceivablesService::orderExposureQuery,
 * R06 dated portions) made searchable, filterable and sortable, with the next customers to chase on top.
 *
 * Nothing is calculated here that the register did not already calculate: outstanding amounts and portion due dates come from the
 * receivables service; this class only classifies each dated portion against the operational date (overdue / due within 7 days /
 * later / undated), joins the follow-up facts that exist (open payment promises per order, open follow-ups per customer) and
 * pages the result. The set is bounded (CAP orders): beyond it the result says so instead of silently truncating a total.
 *
 * Distinctions kept: invoiced receivables and unbilled exposure live in the aging report / customer account (this queue is the
 * order-level exposure register, as before); an UNDATED balance is never treated as overdue or as upcoming.
 */
final class ReceivablesWorkQueue
{
    public const CAP = 5000;

    public const STATUSES = ['all', 'overdue', 'upcoming', 'undated', 'promised'];

    public const SORTS = ['priority', 'due', 'outstanding', 'age', 'customer', 'sale'];

    public const VIEWS = ['customers', 'orders'];

    private const PER_PAGE = 25;

    public function __construct(private readonly FinanceReceivablesService $receivables) {}

    /**
     * @param  array{search?: ?string, status?: string, sort?: string, dir?: string, view?: string, page?: int}  $input
     * @return array{view: string, customers: LengthAwarePaginator, orders: LengthAwarePaginator, counts: array<string, array<string, int>>, kpis: array<string, array<string, string|int>>, truncated: bool, filters: array<string, mixed>}
     */
    public function build(Organization $organization, ?Store $store, Carbon $asOf, Carbon $today, array $input): array
    {
        $organizationId = (int) $organization->getKey();
        $search = $this->text($input['search'] ?? null);
        $status = in_array($input['status'] ?? null, self::STATUSES, true) ? $input['status'] : 'all';
        $view = in_array($input['view'] ?? null, self::VIEWS, true) ? $input['view'] : 'customers';
        $sort = in_array($input['sort'] ?? null, self::SORTS, true) ? $input['sort'] : 'priority';
        $dir = ($input['dir'] ?? null) === 'asc' ? 'asc' : (($input['dir'] ?? null) === 'desc' ? 'desc' : null);
        $page = max(1, (int) ($input['page'] ?? 1));

        $query = $this->receivables->orderExposureQuery($organization, $asOf, $store)->reorder()->orderBy('sales_orders.sale_date')->orderBy('sales_orders.id')
            ->when($search !== null, function ($q) use ($search) {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $q->where(fn ($w) => $w->where('sales_orders.order_number', 'like', $like)->orWhere('sales_orders.customer_name', 'like', $like)->orWhere('sales_orders.customer_company', 'like', $like));
            });
        $orders = $query->limit(self::CAP + 1)->get();
        $truncated = $orders->count() > self::CAP;
        $orders = $orders->take(self::CAP)->values();
        $rows = $this->classify($organization, $this->receivables->exposureRowsWithPortions($organization, $orders, $today), $today, $organizationId);

        // Per-currency KPIs are sums of DATED PORTIONS of the same rows, so they always add up to the register total.
        $kpis = [];
        foreach ($rows as $row) {
            $k = &$kpis[$row['currency_code']];
            $k ??= ['orders' => 0, 'customers' => 0, 'total' => '0.0000', 'overdue' => '0.0000', 'overdue_orders' => 0, 'week' => '0.0000', 'later' => '0.0000', 'undated' => '0.0000'];
            $k['orders']++;
            $k['total'] = Decimal::add($k['total'], $row['outstanding']);
            foreach (['overdue', 'week', 'later', 'undated'] as $bucket) {
                $k[$bucket] = Decimal::add($k[$bucket], $row['amounts'][$bucket]);
            }
            $k['overdue_orders'] += $row['status'] === 'overdue' ? 1 : 0;
            unset($k);
        }
        foreach ($kpis as $currency => $_) {
            $kpis[$currency]['customers'] = $rows->where('currency_code', $currency)->pluck('customer_key')->unique()->count();
        }

        // Both registers are always built from the same classified rows: the order register keeps its historical order (sale date)
        // unless the order view itself is active; the customer register is the work queue.
        $pages = [];
        $counts = [];
        foreach (['customers' => $this->byCustomer($rows), 'orders' => $rows] as $name => $items) {
            $counts[$name] = ['all' => $items->count()];
            foreach (['overdue', 'upcoming', 'undated', 'promised'] as $s) {
                $counts[$name][$s] = $items->filter(fn (array $r) => $this->matches($r, $s))->count();
            }
            $active = $name === $view;
            $selected = $this->sorted($items->filter(fn (array $r) => $this->matches($r, $status)), $active || $name === 'customers' ? $sort : 'sale', $active ? $dir : null)->values();
            $at = $active ? $page : 1;
            $pages[$name] = new LengthAwarePaginator($selected->forPage($at, self::PER_PAGE)->values(), $selected->count(), self::PER_PAGE, $at, ['path' => request()->url()]);
        }

        return ['view' => $view, 'customers' => $pages['customers'], 'orders' => $pages['orders'], 'counts' => $counts, 'kpis' => $kpis, 'truncated' => $truncated,
            'filters' => ['search' => $search, 'status' => $status, 'sort' => $sort, 'dir' => $dir ?? (in_array($sort, ['customer', 'due'], true) ? 'asc' : 'desc'), 'view' => $view]];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function classify(Organization $organization, Collection $rows, Carbon $today, int $organizationId): Collection
    {
        $day = $today->toDateString();
        $weekEnd = $today->copy()->addDays(6)->toDateString();
        $orderIds = $rows->pluck('id')->all();
        $customerIds = $rows->pluck('customer_id')->filter()->unique()->values()->all();
        $promises = $orderIds === [] ? collect() : DB::table('customer_payment_promises')->where('organization_id', $organizationId)->whereIn('sales_order_id', $orderIds)->where('status', 'open')
            ->selectRaw('sales_order_id, MIN(promised_date) as first_date, COUNT(*) as n')->groupBy('sales_order_id')->get()->keyBy('sales_order_id');
        $followUps = $customerIds === [] ? collect() : DB::table('follow_ups')->where('organization_id', $organizationId)->whereIn('customer_id', $customerIds)->where('status', 'open')
            ->selectRaw('customer_id, COUNT(*) as n')->groupBy('customer_id')->pluck('n', 'customer_id');

        return $rows->map(function (array $row) use ($day, $weekEnd, $today, $promises, $followUps) {
            $amounts = ['overdue' => '0.0000', 'week' => '0.0000', 'later' => '0.0000', 'undated' => '0.0000'];
            $oldest = null;
            $nextDue = null;
            foreach ($row['portions'] as $portion) {
                $due = $portion['due'];
                $bucket = $due === null ? 'undated' : ($due < $day ? 'overdue' : ($due <= $weekEnd ? 'week' : 'later'));
                $amounts[$bucket] = Decimal::add($amounts[$bucket], $portion['amount']);
                if ($bucket === 'overdue' && ($oldest === null || $due < $oldest)) {
                    $oldest = $due;
                }
                if ($due !== null && ($nextDue === null || $due < $nextDue)) {
                    $nextDue = $due;
                }
            }
            $promise = $promises->get($row['id']);
            $status = Decimal::compare($amounts['overdue'], '0') > 0 ? 'overdue'
                : (Decimal::compare($amounts['week'], '0') > 0 || Decimal::compare($amounts['later'], '0') > 0 ? 'upcoming' : 'undated');

            return [
                'id' => $row['id'], 'order_number' => $row['order_number'], 'sale_date' => $row['sale_date'], 'customer' => $row['customer'], 'customer_id' => $row['customer_id'],
                'customer_key' => $row['customer_id'] !== null ? 'c'.$row['customer_id'] : 'n'.$row['customer'], 'store_id' => $row['store_id'], 'currency_code' => $row['currency_code'],
                'total_incl_tax' => $row['total_incl_tax'], 'paid_amount' => $row['paid_amount'], 'outstanding' => $row['outstanding'], 'payment_status' => $row['payment_status'],
                'last_payment_date' => $row['last_payment_date'], 'due_date' => $row['due_date'], 'is_overdue' => $row['is_overdue'],
                'status' => $status, 'amounts' => $amounts, 'oldest_overdue' => $oldest, 'overdue_days' => $oldest === null ? 0 : (int) Carbon::parse($oldest)->diffInDays($today, true),
                // Earliest dated open portion (overdue included): the date the balance first fell, or falls, due. Null = only undated.
                'next_due' => $nextDue,
                'promise_date' => $promise?->first_date ? substr((string) $promise->first_date, 0, 10) : null, 'promises' => (int) ($promise->n ?? 0),
                'follow_ups' => (int) ($followUps[$row['customer_id']] ?? 0),
            ];
        });
    }

    /**
     * One row per customer and currency: the work queue of people to chase. Amounts are sums of the orders' own portions.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function byCustomer(Collection $rows): Collection
    {
        return $rows->groupBy(fn (array $r) => $r['customer_key'].'|'.$r['currency_code'])->map(function (Collection $group) {
            $first = $group->first();
            $sum = fn (callable $pick) => $group->reduce(fn (string $carry, array $r) => Decimal::add($carry, $pick($r)), '0.0000');
            $overdue = $sum(fn ($r) => $r['amounts']['overdue']);
            $week = $sum(fn ($r) => $r['amounts']['week']);
            $later = $sum(fn ($r) => $r['amounts']['later']);
            $undated = $sum(fn ($r) => $r['amounts']['undated']);
            $status = Decimal::compare($overdue, '0') > 0 ? 'overdue' : (Decimal::compare($week, '0') > 0 || Decimal::compare($later, '0') > 0 ? 'upcoming' : 'undated');
            $nextDue = $group->pluck('next_due')->filter()->sort()->first();

            return ['id' => $first['customer_id'] ?? $first['customer_key'], 'customer' => $first['customer'], 'customer_id' => $first['customer_id'], 'customer_key' => $first['customer_key'], 'currency_code' => $first['currency_code'],
                'orders' => $group->count(), 'order_ids' => $group->pluck('id')->take(3)->all(), 'outstanding' => $sum(fn ($r) => $r['outstanding']), 'amounts' => ['overdue' => $overdue, 'week' => $week, 'later' => $later, 'undated' => $undated],
                'status' => $status, 'overdue_days' => (int) $group->max('overdue_days'), 'oldest_overdue' => $group->pluck('oldest_overdue')->filter()->sort()->first(), 'next_due' => $nextDue,
                'promise_date' => $group->pluck('promise_date')->filter()->sort()->first(), 'promises' => (int) $group->sum('promises'), 'follow_ups' => (int) $first['follow_ups'],
                'due_date' => $nextDue, 'sale_date' => $group->min('sale_date'), 'store_ids' => $group->pluck('store_id')->unique()->values()->all()];
        })->values();
    }

    /** @param array<string, mixed> $row */
    private function matches(array $row, string $status): bool
    {
        return match ($status) {
            'overdue' => $row['status'] === 'overdue',
            'upcoming' => $row['status'] === 'upcoming',
            'undated' => $row['status'] === 'undated',
            'promised' => $row['promises'] > 0,
            default => true,
        };
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return Collection<int, array<string, mixed>>
     */
    private function sorted(Collection $items, string $sort, ?string $dir): Collection
    {
        $dir ??= in_array($sort, ['customer', 'due'], true) ? 'asc' : 'desc';
        $sign = $dir === 'asc' ? 1 : -1;
        $cmpMoney = fn ($a, $b) => Decimal::compare((string) $a, (string) $b);

        return $items->sort(function (array $a, array $b) use ($sort, $sign, $cmpMoney) {
            $result = match ($sort) {
                'customer' => strcasecmp($a['customer'], $b['customer']),
                'outstanding' => $cmpMoney($a['outstanding'], $b['outstanding']),
                'age' => $a['overdue_days'] <=> $b['overdue_days'],
                // Undated sorts last whatever the direction.
                'due' => ($a['next_due'] === null) <=> ($b['next_due'] === null) ?: ($a['next_due'] <=> $b['next_due']) * $sign,
                'sale' => $a['sale_date'] <=> $b['sale_date'],
                default => ($a['overdue_days'] <=> $b['overdue_days']) ?: $cmpMoney($a['amounts']['overdue'], $b['amounts']['overdue']) ?: $cmpMoney($a['outstanding'], $b['outstanding']),
            };
            if ($sort === 'due') {
                return $result ?: strcasecmp($a['customer'], $b['customer']);
            }

            return ($result * $sign) ?: strcasecmp($a['customer'], $b['customer']);
        });
    }

    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 100);
    }
}
