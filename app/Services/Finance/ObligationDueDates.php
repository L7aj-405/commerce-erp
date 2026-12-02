<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * R06 - the ONE rule for the due date of amounts a POS complement added to an order. A complement carries its own due
 * date (stamped when it is added, from the customer's payment term). The order or invoice due date keeps applying to
 * everything else, so an old overdue balance is never reset and a new complement is never born overdue. Money pays the
 * oldest obligation first: what is still open belongs to the latest complements. Complements recorded before this rule
 * have no due date and keep following the order / invoice date.
 */
class ObligationDueDates
{
    /**
     * Dated complement parts per order, net of their received returns. `billed` = on the effective issued invoice.
     *
     * @param  list<int>  $orderIds
     * @return array<int, list<array{due: string, amount: string, billed: bool}>>
     */
    public function parts(int $organizationId, array $orderIds): array
    {
        $parts = [];
        foreach (array_chunk($orderIds, 500) as $ids) {
            $rows = DB::table('sales_order_lines as l')
                ->join('sales_order_addenda as a', fn ($join) => $join->on('a.id', '=', 'l.sales_order_addendum_id')->on('a.organization_id', '=', 'l.organization_id'))
                ->where('l.organization_id', $organizationId)->whereIn('l.sales_order_id', $ids)->whereNotNull('a.due_date')
                ->select(['l.id', 'l.sales_order_id', 'a.due_date', 'l.total_incl_tax'])
                ->selectRaw('(SELECT COALESCE(SUM(rl.total_incl_tax), 0) FROM customer_return_lines rl JOIN customer_returns r ON r.id = rl.customer_return_id AND r.organization_id = rl.organization_id'
                    ." WHERE rl.organization_id = l.organization_id AND rl.sales_order_line_id = l.id AND r.status = 'received') as returned_amount")
                ->selectRaw('(SELECT COUNT(*) FROM invoice_lines il JOIN invoices i ON i.id = il.invoice_id AND i.organization_id = il.organization_id'
                    .' WHERE il.organization_id = l.organization_id AND il.sales_order_line_id = l.id AND i.status = ?) as billed', [InvoiceStatus::Issued->value])
                ->get();
            foreach ($rows as $row) {
                $amount = Decimal::subtract(Decimal::normalize((string) $row->total_incl_tax), Decimal::normalize((string) $row->returned_amount));
                if (Decimal::compare($amount, '0') > 0) {
                    $parts[(int) $row->sales_order_id][] = ['due' => substr((string) $row->due_date, 0, 10), 'amount' => $amount, 'billed' => (int) $row->billed > 0];
                }
            }
        }

        return $parts;
    }

    /**
     * Splits an open amount whose general due date is `$baseDue`. Only a complement due LATER than that date moves.
     *
     * @param  list<array{due: string, amount: string}>  $parts
     * @return list<array{due: ?string, amount: string}> non-zero portions; they add up to `$outstanding`
     */
    public function split(string $outstanding, ?string $baseDue, array $parts): array
    {
        $baseDue = $baseDue === null ? null : substr($baseDue, 0, 10);
        usort($parts, fn (array $a, array $b) => $b['due'] <=> $a['due']);
        $left = $outstanding;
        $portions = [];
        foreach ($parts as $part) {
            if (Decimal::compare($left, '0') <= 0 || ($baseDue !== null && $part['due'] <= $baseDue)) {
                continue;
            }
            $take = Decimal::compare($part['amount'], $left) < 0 ? $part['amount'] : $left;
            $portions[] = ['due' => $part['due'], 'amount' => $take];
            $left = Decimal::subtract($left, $take);
        }
        if (Decimal::compare($left, '0') > 0) {
            $portions[] = ['due' => $baseDue, 'amount' => $left];
        }

        return $portions;
    }

    /**
     * The date an alert about this open amount must use: the earliest due date of its portions. A complement's open
     * amount is due on the complement's own date, not on the older order / invoice date; while any amount remains on the
     * general date, that date still applies. Falls back to `$baseDue` when no dated complement is involved.
     *
     * @param  bool  $billedOnly  true for an issued invoice (its own complements), false for an order not invoiced
     */
    public function alertDueDate(int $organizationId, int $salesOrderId, string $baseDue, string $outstanding, bool $billedOnly): string
    {
        $baseDue = substr($baseDue, 0, 10);
        $parts = array_values(array_filter($this->parts($organizationId, [$salesOrderId])[$salesOrderId] ?? [],
            fn (array $part) => ! $billedOnly || $part['billed']));
        if ($parts === []) {
            return $baseDue;
        }
        $dates = array_map(fn (array $portion) => $portion['due'] ?? $baseDue, $this->split($outstanding, $baseDue, $parts));

        return $dates === [] ? $baseDue : min($dates);
    }
}
