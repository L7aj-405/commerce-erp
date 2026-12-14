<?php

namespace App\Console\Commands;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY report of the records the CP-04..06 backfills could not attribute deterministically. Nothing is
 * repaired or presumed: each finding is listed by identifier for an authorized review.
 *
 *   unsourced_invoice_line      production invoice line without an order line: no source row was invented
 *   source_amount_mismatch      sum of an invoice line's sources differs from the line (quantity or TTC)
 *   overinvoiced_order_line     active invoices carry more of an order line than was ordered
 *   unattributed_sourced_return received return line on an order billed by partial / consolidated invoices, without an
 *                               invoice line, although the order line's unattributed returns exceed what was delivered
 *                               and never invoiced (within that quantity the return is legitimately uninvoiced)
 *   settlement_over_payment     settlements attributed from one payment exceed its allocation to the order
 *
 * Each organization is read on its own: every query, join and sub-query is bound to that organization_id. Quantities
 * and amounts are compared as decimal strings, never as floats.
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

    public function handle(FulfillmentEngine $fulfillment): int
    {
        $organizationIds = $this->option('organization') !== null
            ? collect([(int) $this->option('organization')])
            : DB::table('organizations')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id);

        $findings = [];
        foreach ($organizationIds as $organizationId) {
            array_push($findings, ...$this->organizationFindings($organizationId, $fulfillment));
        }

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

    /** @return list<array{0: string, 1: int, 2: int, 3: string}> */
    private function organizationFindings(int $organizationId, FulfillmentEngine $fulfillment): array
    {
        $findings = [];
        $add = function (string $category, int $id, string $reference) use (&$findings, $organizationId) {
            $findings[] = [$category, $organizationId, $id, $reference];
        };

        DB::table('invoice_lines as l')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 'l.invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $organizationId)->whereNull('i.sandbox_id')
            ->whereNotExists(fn ($q) => $q->from('invoice_line_sources as s')->whereColumn('s.invoice_line_id', 'l.id')->whereColumn('s.organization_id', 'l.organization_id'))
            ->orderBy('l.id')->get(['l.id', 'i.invoice_number'])
            ->each(fn ($r) => $add('unsourced_invoice_line', (int) $r->id, (string) ($r->invoice_number ?? 'brouillon')));

        DB::table('invoice_line_sources as s')
            ->join('invoice_lines as l', fn ($j) => $j->on('l.id', '=', 's.invoice_line_id')->on('l.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $organizationId)->orderBy('s.invoice_line_id')->orderBy('s.id')
            ->get(['s.invoice_line_id', 's.quantity', 's.total_incl_tax', 'l.quantity as line_quantity', 'l.total_incl_tax as line_total'])
            ->groupBy('invoice_line_id')
            ->each(function (Collection $sources, $lineId) use ($add) {
                $line = $sources->first();
                if (InventoryQuantity::compare($this->sum($sources, 'quantity'), (string) $line->line_quantity) !== 0
                    || Decimal::compare($this->sum($sources, 'total_incl_tax'), (string) $line->line_total) !== 0) {
                    $add('source_amount_mismatch', (int) $lineId, 'invoice_line');
                }
            });

        // Active = draft or issued; a full family counts only its latest active version.
        $invoiced = DB::table('invoice_line_sources as s')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $organizationId)
            ->whereIn('i.status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])->where('i.scope', '!=', Invoice::SCOPE_FULL)
            ->get(['s.sales_order_line_id', 's.quantity'])->groupBy('sales_order_line_id')
            ->map(fn (Collection $rows) => $this->sum($rows, 'quantity'));
        DB::table('sales_order_lines')->where('organization_id', $organizationId)->whereIn('id', $invoiced->keys())->orderBy('id')
            ->get(['id', 'quantity'])
            ->each(function ($orderLine) use ($invoiced, $add) {
                if (InventoryQuantity::compare($invoiced[$orderLine->id], (string) $orderLine->quantity) > 0) {
                    $add('overinvoiced_order_line', (int) $orderLine->id, 'sales_order_line');
                }
            });

        $this->unattributedReturns($organizationId, $fulfillment, $add);

        $allocated = DB::table('payment_allocations')->where('organization_id', $organizationId)
            ->get(['payment_id', 'sales_order_id', 'amount'])
            ->groupBy(fn ($r) => $r->payment_id.':'.$r->sales_order_id)
            ->map(fn (Collection $rows) => $this->sum($rows, 'amount'));
        DB::table('invoice_settlements')->where('organization_id', $organizationId)->orderBy('payment_id')->orderBy('sales_order_id')
            ->get(['payment_id', 'sales_order_id', 'amount'])
            ->groupBy(fn ($r) => $r->payment_id.':'.$r->sales_order_id)
            ->each(function (Collection $rows, string $key) use ($allocated, $add) {
                $first = $rows->first();
                if (Decimal::compare($this->sum($rows, 'amount'), $allocated[$key] ?? InventoryQuantity::ZERO) > 0) {
                    $add('settlement_over_payment', (int) $first->payment_id, "order {$first->sales_order_id}");
                }
            });

        return $findings;
    }

    /**
     * Mirrors ReturnInvoiceAttribution. An order is billed by partial / consolidated invoices when an issued one SOURCES
     * it (so a consolidated invoice counts whatever its primary order is). On such an order a return line may stay without
     * an invoice line only while the order line's unattributed returns fit in "delivered - issued sourced quantity":
     * within it the return is legitimately uninvoiced, beyond it the received lines are missing their invoice attribution.
     */
    private function unattributedReturns(int $organizationId, FulfillmentEngine $fulfillment, callable $add): void
    {
        $unattributed = DB::table('customer_return_lines as rl')
            ->join('customer_returns as r', fn ($j) => $j->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $organizationId)->whereNull('rl.invoice_line_id')->whereIn('r.status', ['draft', 'received'])
            ->whereExists(fn ($q) => $q->from('invoice_line_sources as s')
                ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
                ->whereColumn('s.organization_id', 'r.organization_id')->whereColumn('s.sales_order_id', 'r.sales_order_id')
                ->where('i.scope', '!=', Invoice::SCOPE_FULL)->where('i.status', InvoiceStatus::Issued->value))
            ->orderBy('rl.id')
            ->get(['rl.id', 'rl.sales_order_line_id', 'rl.quantity', 'r.status', 'r.sales_order_id', 'r.return_number']);
        if ($unattributed->isEmpty()) {
            return;
        }

        $invoiced = DB::table('invoice_lines as l')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 'l.invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $organizationId)->whereIn('l.sales_order_line_id', $unattributed->pluck('sales_order_line_id')->unique()->values())
            ->where('i.scope', '!=', Invoice::SCOPE_FULL)->where('i.status', InvoiceStatus::Issued->value)
            ->get(['l.sales_order_line_id', 'l.quantity'])->groupBy('sales_order_line_id')
            ->map(fn (Collection $rows) => $this->sum($rows, 'quantity'));
        $orders = SalesOrder::query()->where('organization_id', $organizationId)
            ->whereIn('id', $unattributed->pluck('sales_order_id')->unique()->values())->with('lines')->get()->keyBy('id');

        foreach ($unattributed->groupBy('sales_order_line_id') as $orderLineId => $returnLines) {
            $order = $orders->get($returnLines->first()->sales_order_id);
            $orderLine = $order?->lines->firstWhere('id', (int) $orderLineId);
            if ($orderLine === null) {
                continue;
            }
            $state = $fulfillment->lineState($order)[(int) $orderLineId] ?? null;
            $delivered = ($state['catalog'] ?? false) ? (string) ($state['delivered'] ?? '0') : (string) $orderLine->quantity;
            $notInvoiced = InventoryQuantity::subtract($delivered, $invoiced[$orderLineId] ?? InventoryQuantity::ZERO);
            if (InventoryQuantity::compare($this->sum($returnLines, 'quantity'), $notInvoiced) <= 0) {
                continue;
            }
            $returnLines->where('status', 'received')
                ->each(fn ($r) => $add('unattributed_sourced_return', (int) $r->id, (string) $r->return_number));
        }
    }

    /** Exact decimal sum of one DECIMAL(19,4) column (quantities or amounts). */
    private function sum(Collection $rows, string $column): string
    {
        return $rows->reduce(fn (string $sum, $row) => InventoryQuantity::add($sum, (string) $row->{$column}), InventoryQuantity::ZERO);
    }
}
