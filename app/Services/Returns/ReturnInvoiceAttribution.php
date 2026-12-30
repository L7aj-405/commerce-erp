<?php

namespace App\Services\Returns;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CP-06: which partial / consolidated invoice line a returned quantity is credited against.
 *
 * Only for orders billed by partial / consolidated invoices (a full invoice keeps the historical rule: credit note against
 * the order's effective invoice). Per order line:
 *
 *   creditable(invoice line) = its quantity - returns (draft / received) already attributed to it
 *   not invoiced             = delivered - issued sourced quantities - returns (draft / received) not attributed
 *
 * An explicit invoice is honoured when it can absorb the quantity; otherwise the not-invoiced units come back first (no
 * credit note needed), then the most recent issued invoice that can absorb the whole quantity. A quantity spanning
 * two invoices must be split into two returns: one return line is credited on exactly one invoice line.
 */
class ReturnInvoiceAttribution
{
    public function __construct(private readonly FulfillmentEngine $fulfillment) {}

    public function applies(SalesOrder $order): bool
    {
        return DB::table('invoice_line_sources as s')->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $order->organization_id)->where('s.sales_order_id', $order->getKey())
            ->where('i.scope', '!=', Invoice::SCOPE_FULL)->where('i.status', InvoiceStatus::Issued->value)->exists();
    }

    /** @return int|null invoice line id, or null when the quantity is not invoiced */
    public function attribute(SalesOrder $order, SalesOrderLine $line, string $quantity, ?int $invoiceId): ?int
    {
        $candidates = $this->candidates($order, $line);
        if ($invoiceId !== null) {
            $match = $candidates->firstWhere('invoice_id', $invoiceId);
            if ($match === null || InventoryQuantity::compare($match['creditable'], $quantity) < 0) {
                throw ValidationException::withMessages(['lines' => sprintf('« %s » : la facture choisie ne peut créditer que %s unité(s).',
                    $line->product_name, $match['creditable'] ?? '0')]);
            }

            return $match['invoice_line_id'];
        }
        if (InventoryQuantity::compare($this->notInvoiced($order, $line, $candidates), $quantity) >= 0) {
            return null;
        }
        $match = $candidates->sortByDesc('invoice_id')->first(fn (array $c) => InventoryQuantity::compare($c['creditable'], $quantity) >= 0);
        if ($match === null) {
            throw ValidationException::withMessages(['lines' => sprintf('« %s » : la quantité retournée couvre plusieurs factures ; créez un retour par facture.', $line->product_name)]);
        }

        return $match['invoice_line_id'];
    }

    /** @return Collection<int, array{invoice_id: int, invoice_number: ?string, invoice_line_id: int, quantity: string, creditable: string}> */
    public function candidates(SalesOrder $order, SalesOrderLine $line)
    {
        $rows = DB::table('invoice_lines as l')->join('invoices as i', fn ($j) => $j->on('i.id', '=', 'l.invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $order->organization_id)->where('l.sales_order_line_id', $line->getKey())
            ->where('i.scope', '!=', Invoice::SCOPE_FULL)->where('i.status', InvoiceStatus::Issued->value)
            ->orderBy('i.id')->get(['i.id as invoice_id', 'i.invoice_number', 'l.id as invoice_line_id', 'l.quantity']);
        $claimed = DB::table('customer_return_lines as rl')->join('customer_returns as r', fn ($j) => $j->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $order->organization_id)->whereIn('rl.invoice_line_id', $rows->pluck('invoice_line_id'))->whereIn('r.status', ['draft', 'received'])
            ->groupBy('rl.invoice_line_id')->selectRaw('rl.invoice_line_id, SUM(rl.quantity) as qty')->pluck('qty', 'rl.invoice_line_id');

        return $rows->map(fn ($row) => [
            'invoice_id' => (int) $row->invoice_id, 'invoice_number' => $row->invoice_number, 'invoice_line_id' => (int) $row->invoice_line_id,
            'quantity' => InventoryQuantity::normalize((string) $row->quantity),
            'creditable' => InventoryQuantity::subtract((string) $row->quantity, (string) ($claimed[$row->invoice_line_id] ?? '0')),
        ])->values();
    }

    private function notInvoiced(SalesOrder $order, SalesOrderLine $line, $candidates): string
    {
        $state = $this->fulfillment->lineState($order)[(int) $line->getKey()] ?? null;
        $delivered = ($state['catalog'] ?? false) ? ($state['delivered'] ?? '0') : (string) $line->quantity;
        $invoiced = $candidates->reduce(fn (string $sum, array $c) => InventoryQuantity::add($sum, $c['quantity']), '0');
        $unattributed = (string) DB::table('customer_return_lines as rl')->join('customer_returns as r', fn ($j) => $j->on('r.id', '=', 'rl.customer_return_id')->on('r.organization_id', '=', 'rl.organization_id'))
            ->where('rl.organization_id', $order->organization_id)->where('rl.sales_order_line_id', $line->getKey())->whereNull('rl.invoice_line_id')
            ->whereIn('r.status', ['draft', 'received'])->sum('rl.quantity');

        return InventoryQuantity::subtract(InventoryQuantity::subtract($delivered, $invoiced), $unattributed);
    }
}
