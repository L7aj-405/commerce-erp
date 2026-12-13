<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY report of the records the CP-04..06 backfills could not attribute deterministically. Nothing is
 * repaired or presumed: each finding is listed by identifier for an authorized review.
 *
 *   unsourced_invoice_line      production invoice line without an order line: no source row was invented
 *   source_amount_mismatch      sum of an invoice line's sources differs from the line (quantity or TTC)
 *   overinvoiced_order_line     active invoices carry more of an order line than was ordered
 *   unattributed_sourced_return return line on an order billed by partial invoices, without an invoice line
 *   settlement_over_payment     settlements attributed from one payment exceed its allocation to the order
 */
class InvoiceSourceReportCommand extends Command
{
    protected $signature = 'invoices:source-report {--organization= : Limit to one organization id}';

    protected $description = 'List invoice sources, settlements and return attributions needing review (read-only)';

    private const CATEGORIES = [
        'unsourced_invoice_line' => 'Invoice line without an order line: left unsourced by the backfill',
        'source_amount_mismatch' => 'Sources of an invoice line do not add up to the line',
        'overinvoiced_order_line' => 'Active invoices carry more than the ordered quantity',
        'unattributed_sourced_return' => 'Return line on a partially invoiced order without an invoice line',
        'settlement_over_payment' => 'Settlements of a payment exceed its allocation to the order',
    ];

    public function handle(): int
    {
        $org = $this->option('organization') !== null ? (int) $this->option('organization') : null;
        $scope = fn ($query, string $column) => $org === null ? $query : $query->where($column, $org);
        $findings = [];
        $add = function (string $category, $row, string $reference) use (&$findings) {
            $findings[] = [$category, (int) $row->organization_id, (int) $row->id, $reference];
        };

        $scope(DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->whereNull('i.sandbox_id')
            ->whereNotExists(fn ($q) => $q->from('invoice_line_sources as s')->whereColumn('s.invoice_line_id', 'l.id')), 'l.organization_id')
            ->orderBy('l.id')->get(['l.organization_id', 'l.id', 'i.invoice_number'])
            ->each(fn ($r) => $add('unsourced_invoice_line', $r, (string) ($r->invoice_number ?? 'brouillon')));

        $scope(DB::table('invoice_lines as l')->join('invoice_line_sources as s', 's.invoice_line_id', '=', 'l.id'), 'l.organization_id')
            ->groupBy('l.organization_id', 'l.id', 'l.quantity', 'l.total_incl_tax')
            ->havingRaw('ABS(SUM(s.quantity) - l.quantity) > 0.00005 OR ABS(SUM(s.total_incl_tax) - l.total_incl_tax) > 0.00005')
            ->get(['l.organization_id', 'l.id'])->each(fn ($r) => $add('source_amount_mismatch', $r, 'invoice_line'));

        // Active = draft or issued; a full family counts only its latest active version.
        $scope(DB::table('invoice_line_sources as s')->join('invoices as i', 'i.id', '=', 's.invoice_id')
            ->join('sales_order_lines as sol', 'sol.id', '=', 's.sales_order_line_id')
            ->whereIn('i.status', ['draft', 'issued'])->where('i.scope', '!=', 'full'), 's.organization_id')
            ->groupBy('s.organization_id', 'sol.id', 'sol.quantity')
            ->havingRaw('SUM(s.quantity) > sol.quantity + 0.00005')
            ->get(['s.organization_id', 'sol.id'])->each(fn ($r) => $add('overinvoiced_order_line', $r, 'sales_order_line'));

        $scope(DB::table('customer_return_lines as rl')->join('customer_returns as r', 'r.id', '=', 'rl.customer_return_id')
            ->where('r.status', 'received')->whereNull('rl.invoice_line_id')
            ->whereExists(fn ($q) => $q->from('invoices as i')->whereColumn('i.sales_order_id', 'r.sales_order_id')
                ->where('i.scope', '!=', 'full')->where('i.status', 'issued')), 'rl.organization_id')
            ->get(['rl.organization_id', 'rl.id', 'r.return_number'])
            ->each(fn ($r) => $add('unattributed_sourced_return', $r, (string) $r->return_number));

        $scope(DB::table('invoice_settlements as st'), 'st.organization_id')
            ->groupBy('st.organization_id', 'st.payment_id', 'st.sales_order_id')
            ->select('st.organization_id', 'st.payment_id as id', 'st.sales_order_id')
            ->selectRaw('SUM(st.amount) as settled')
            ->get()->each(function ($r) use ($add) {
                $allocated = (float) DB::table('payment_allocations')->where('payment_id', $r->id)->where('sales_order_id', $r->sales_order_id)->sum('amount');
                if ((float) $r->settled > $allocated + 0.00005) {
                    $add('settlement_over_payment', $r, "order {$r->sales_order_id}");
                }
            });

        if ($findings === []) {
            $this->info('No invoice source, settlement or return attribution needs review.');

            return self::SUCCESS;
        }
        $this->table(['Category', 'Org', 'Id', 'Reference'], $findings);
        foreach (collect($findings)->countBy(fn (array $row) => $row[0]) as $category => $count) {
            $this->line("{$category}: {$count} — ".self::CATEGORIES[$category]);
        }
        $this->warn('Nothing was modified. Each finding needs the source documents and an authorized user.');

        return self::SUCCESS;
    }
}
