<?php

namespace App\Services\Documents;

use App\Enums\DeliveryNoteStatus;
use App\Models\SalesOrder;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;

/**
 * CP-03: the ONE computation of documented delivery quantities per order line. Documented = Σ quantities of the order's
 * draft + issued delivery notes (cancelled notes release theirs). A delivery note is a DOCUMENT: physical stock leaves only
 * through the fulfillment engine, so this ledger never moves stock and the fulfillment quantities are shown beside it.
 * Callers that write must hold the sales-order row lock (taken by every delivery-note writer) so two concurrent notes
 * cannot both claim the same remaining quantity.
 */
class DeliveryQuantityLedger
{
    public function __construct(private readonly FulfillmentEngine $fulfillment) {}

    /** @return array<int, string> documented quantity per order line id */
    public function documented(SalesOrder $order, ?int $excludeNoteId = null, bool $issuedOnly = false): array
    {
        return DB::table('delivery_note_lines as l')
            ->join('delivery_notes as n', fn ($j) => $j->on('n.id', '=', 'l.delivery_note_id')->on('n.organization_id', '=', 'l.organization_id'))
            ->where('n.organization_id', $order->organization_id)->where('n.sales_order_id', $order->getKey())
            ->whereIn('n.status', $issuedOnly ? [DeliveryNoteStatus::Issued->value] : [DeliveryNoteStatus::Draft->value, DeliveryNoteStatus::Issued->value])
            ->when($excludeNoteId, fn ($q, $id) => $q->where('n.id', '!=', $id))
            ->groupBy('l.sales_order_line_id')
            ->selectRaw('l.sales_order_line_id, SUM(l.quantity) as qty')
            ->pluck('qty', 'l.sales_order_line_id')
            ->map(fn ($qty) => InventoryQuantity::normalize((string) $qty))->all();
    }

    /**
     * Per order line: ordered, prepared, shipped, delivered (fulfillment engine), documented, remaining to document.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(SalesOrder $order): array
    {
        $order->loadMissing('lines');
        $documented = $this->documented($order);
        $physical = $this->fulfillment->lineState($order); // keyed by order line id
        $rows = [];
        foreach ($order->lines->sortBy('position') as $line) {
            $state = $physical[(int) $line->getKey()] ?? [];
            $doc = $documented[$line->getKey()] ?? InventoryQuantity::ZERO;
            $rows[] = [
                'sales_order_line_id' => (int) $line->getKey(), 'description' => $line->product_name, 'sku' => $line->sku,
                'unit_label' => $line->unit_label, 'ordered' => InventoryQuantity::normalize((string) $line->quantity),
                'prepared' => $state['planned'] ?? null, 'shipped' => $state['shipped'] ?? null, 'delivered' => $state['delivered'] ?? null,
                'documented' => $doc, 'remaining' => InventoryQuantity::subtract((string) $line->quantity, $doc),
            ];
        }

        return $rows;
    }
}
