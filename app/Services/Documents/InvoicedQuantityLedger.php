<?php

namespace App\Services\Documents;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;

/**
 * CP-04: the ONE account of invoiced quantities for sourced (partial / consolidated) invoices. Draft and issued sourced
 * invoices both hold their quantities (a draft is a reservation: two drafts can never bill the same unit); cancelled
 * drafts release them. Credit notes issued against sourced invoices give quantities back.
 *
 *   billable cap  = delivered (catalog lines; ordered for service lines) - received returns
 *   net invoiced  = Σ active sourced quantities - Σ credited quantities on sourced invoices
 *   available     = cap - net invoiced
 *
 * Full invoices (one versioned family per order) keep their own rule; the two regimes never share an order.
 * Writers must hold the row locks of every order involved (ascending id) before reading.
 */
class InvoicedQuantityLedger
{
    public const AMOUNTS = ['subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax'];

    public function __construct(private readonly FulfillmentEngine $fulfillment) {}

    /** @return array<int, array<string, string>> per order line: quantity + amounts of active sourced invoices */
    public function invoiced(int $organizationId, array $orderLineIds, ?int $excludeInvoiceId = null): array
    {
        $select = ['s.sales_order_line_id', DB::raw('SUM(s.quantity) as quantity')];
        foreach (self::AMOUNTS as $amount) {
            $select[] = DB::raw("SUM(s.{$amount}) as {$amount}");
        }

        return DB::table('invoice_line_sources as s')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $organizationId)->whereIn('s.sales_order_line_id', $orderLineIds)
            ->where('i.scope', '!=', Invoice::SCOPE_FULL)
            ->whereIn('i.status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])
            ->when($excludeInvoiceId, fn ($q, $id) => $q->where('i.id', '!=', $id))
            ->groupBy('s.sales_order_line_id')->get($select)
            ->mapWithKeys(fn ($row) => [(int) $row->sales_order_line_id => collect((array) $row)->except('sales_order_line_id')
                ->map(fn ($v) => Decimal::normalize((string) $v))->all()])->all();
    }

    /** @return array<int, string> quantity already invoiced per delivery-note line (active sourced invoices) */
    public function invoicedByDeliveryNoteLine(int $organizationId, array $deliveryNoteLineIds, ?int $excludeInvoiceId = null): array
    {
        return DB::table('invoice_line_sources as s')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $organizationId)->whereIn('s.delivery_note_line_id', $deliveryNoteLineIds)
            ->whereIn('i.status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])
            ->when($excludeInvoiceId, fn ($q, $id) => $q->where('i.id', '!=', $id))
            ->groupBy('s.delivery_note_line_id')->selectRaw('s.delivery_note_line_id, SUM(s.quantity) as qty')
            ->pluck('qty', 's.delivery_note_line_id')->map(fn ($v) => InventoryQuantity::normalize((string) $v))->all();
    }

    /** @return array<int, string> quantity credited on sourced invoices per order line (issued credit notes) */
    public function credited(int $organizationId, array $orderLineIds): array
    {
        return DB::table('credit_note_lines as cl')
            ->join('credit_notes as c', fn ($j) => $j->on('c.id', '=', 'cl.credit_note_id')->on('c.organization_id', '=', 'cl.organization_id'))
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 'c.invoice_id')->on('i.organization_id', '=', 'c.organization_id'))
            ->join('customer_return_lines as rl', fn ($j) => $j->on('rl.id', '=', 'cl.customer_return_line_id')->on('rl.organization_id', '=', 'cl.organization_id'))
            ->where('cl.organization_id', $organizationId)->whereIn('rl.sales_order_line_id', $orderLineIds)
            ->where('c.status', 'issued')->where('i.scope', '!=', Invoice::SCOPE_FULL)
            ->groupBy('rl.sales_order_line_id')->selectRaw('rl.sales_order_line_id, SUM(cl.quantity) as qty')
            ->pluck('qty', 'rl.sales_order_line_id')->map(fn ($v) => InventoryQuantity::normalize((string) $v))->all();
    }

    /** @return array<int, string> received return quantity per order line */
    public function returned(int $organizationId, array $orderLineIds): array
    {
        return DB::table('customer_return_lines as rl')
            ->join('customer_returns as r', fn ($j) => $j->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $organizationId)->whereIn('rl.sales_order_line_id', $orderLineIds)->where('r.status', 'received')
            ->groupBy('rl.sales_order_line_id')->selectRaw('rl.sales_order_line_id, SUM(rl.quantity) as qty')
            ->pluck('qty', 'rl.sales_order_line_id')->map(fn ($v) => InventoryQuantity::normalize((string) $v))->all();
    }

    public function hasActiveFullInvoice(SalesOrder $order): bool
    {
        return Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())
            ->where('scope', Invoice::SCOPE_FULL)->whereIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value, InvoiceStatus::Superseded->value])->exists();
    }

    public function hasActiveSourcedInvoice(SalesOrder $order): bool
    {
        return DB::table('invoice_line_sources as s')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $order->organization_id)->where('s.sales_order_id', $order->getKey())
            ->where('i.scope', '!=', Invoice::SCOPE_FULL)
            ->whereIn('i.status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])->exists();
    }

    /**
     * Per order line of the order: ordered, delivered, returned, invoiced, credited, available to invoice.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(SalesOrder $order, ?int $excludeInvoiceId = null): array
    {
        $order->loadMissing('lines');
        $ids = $order->lines->pluck('id')->map(fn ($id) => (int) $id)->all();
        $state = $this->fulfillment->lineState($order);
        $invoiced = $this->invoiced($order->organization_id, $ids, $excludeInvoiceId);
        $credited = $this->credited($order->organization_id, $ids);
        $returned = $this->returned($order->organization_id, $ids);
        $rows = [];
        foreach ($order->lines->sortBy('position') as $line) {
            $id = (int) $line->getKey();
            $catalog = $state[$id]['catalog'] ?? false;
            $delivered = $catalog ? ($state[$id]['delivered'] ?? InventoryQuantity::ZERO) : InventoryQuantity::normalize((string) $line->quantity);
            $cap = InventoryQuantity::subtract($delivered, $returned[$id] ?? '0');
            $net = InventoryQuantity::subtract($invoiced[$id]['quantity'] ?? '0', $credited[$id] ?? '0');
            $available = InventoryQuantity::subtract($cap, $net);
            $rows[$id] = [
                'sales_order_line_id' => $id, 'sales_order_id' => (int) $order->getKey(), 'description' => $line->product_name,
                'ordered' => InventoryQuantity::normalize((string) $line->quantity), 'delivered' => $delivered,
                'returned' => $returned[$id] ?? InventoryQuantity::ZERO, 'invoiced' => $invoiced[$id]['quantity'] ?? InventoryQuantity::ZERO,
                'credited' => $credited[$id] ?? InventoryQuantity::ZERO,
                'available' => InventoryQuantity::compare($available, '0') > 0 ? $available : InventoryQuantity::ZERO,
            ];
        }

        return $rows;
    }
}
