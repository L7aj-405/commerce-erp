<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY diagnosis of invoices whose customer does not agree with their sales order. It repairs
 * nothing and prints identifiers only (no customer names or contact details).
 */
class CustomerConsistencyReportCommand extends Command
{
    protected $signature = 'sales:customer-consistency-report {--organization= : Limit to one organization id}';

    protected $description = 'List invoices whose customer is missing or differs from their sales order (read-only)';

    private const CATEGORIES = [
        'named_without_customer' => 'Invoice names a customer in free text; neither invoice nor order is linked (confirm the identity with a person)',
        'order_only' => 'Order is linked to a customer, invoice is not (legitimate if the invoice predates the identification or a correction is pending)',
        'invoice_only' => 'Invoice is linked to a customer, order is not (confirm: possible during a commercial correction)',
        'different_customers' => 'Invoice and order are linked to different customers (legitimate for a superseded version; otherwise review)',
    ];

    /** How sure each finding is; none is repaired automatically. */
    private const LEVELS = [
        'named_without_customer' => 'confirm', 'order_only' => 'historical', 'invoice_only' => 'potential', 'different_customers' => 'potential',
    ];

    public function handle(): int
    {
        $rows = [];
        DB::table('invoices as i')
            ->join('sales_orders as o', fn ($join) => $join->on('o.id', '=', 'i.sales_order_id')->on('o.organization_id', '=', 'i.organization_id'))
            ->whereNull('i.sandbox_id')
            ->when($this->option('organization'), fn ($query, $id) => $query->where('i.organization_id', (int) $id))
            ->where('i.status', '!=', 'cancelled')
            ->orderBy('i.id')
            ->select([
                'i.id', 'i.organization_id', 'i.store_id', 'i.status', 'i.invoice_number', 'i.customer_id as invoice_customer',
                'o.id as order_id', 'o.order_number', 'o.customer_id as order_customer',
                'i.customer_name', 'i.customer_company', 'i.customer_tax_identifier',
                'o.customer_name as order_name', 'o.customer_company as order_company',
            ])
            ->each(function (object $row) use (&$rows) {
                $category = $this->category($row);
                if ($category !== null) {
                    $rows[] = [$row->organization_id, $row->store_id, $row->id, $row->invoice_number ?? '—', $row->status,
                        $row->order_id, $row->order_number, $category, self::LEVELS[$category]];
                }
            });

        if ($rows === []) {
            $this->info('No customer inconsistency found.');

            return self::SUCCESS;
        }
        $this->table(['Org', 'Store', 'Invoice id', 'Number', 'Status', 'Order id', 'Order', 'Category', 'Level'], $rows);
        foreach (collect($rows)->countBy(fn (array $row) => $row[7]) as $category => $count) {
            $this->line("{$category}: {$count} — ".self::CATEGORIES[$category]);
        }
        $this->warn('Nothing was modified. Issued and superseded invoices are immutable: review them before any correction.');

        return self::SUCCESS;
    }

    private function category(object $row): ?string
    {
        if ($row->invoice_customer !== null && $row->order_customer !== null) {
            return (int) $row->invoice_customer === (int) $row->order_customer ? null : 'different_customers';
        }
        if ($row->invoice_customer !== null) {
            return 'invoice_only';
        }
        if ($row->order_customer !== null) {
            return 'order_only';
        }
        $differs = fn (?string $invoice, ?string $order) => trim((string) $invoice) !== '' && trim((string) $invoice) !== trim((string) $order);

        return $differs($row->customer_name, $row->order_name) || $differs($row->customer_company, $row->order_company)
            || trim((string) $row->customer_tax_identifier) !== '' ? 'named_without_customer' : null;
    }
}
