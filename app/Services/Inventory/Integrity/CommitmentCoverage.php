<?php

namespace App\Services\Inventory\Integrity;

use App\Enums\InventoryReservationStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\SalesOrderProcurement;
use App\Support\InventoryQuantity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Order lines that expect stock nobody is holding for them (Production, read only).
 *
 * Confirmed, not fulfilled order: every catalog unit must be shipped, held by an
 * active reservation, or still awaited from a supplier. An allocation without a
 * live hold is reported even when the totals happen to add up.
 *
 * Draft order: supplier goods already received for it must still be held.
 *
 * A shortfall is not tied to a warehouse with certainty, so callers treat it as
 * blocking for the product wherever it is.
 */
class CommitmentCoverage
{
    /**
     * @param  list<int>|null  $variantIds
     * @return Collection<int, array{order_id: int, order_number: string, line_id: int, product_variant_id: int, warehouse_id: int|null, quantity: string}>
     */
    public function shortfalls(int $organizationId, ?array $variantIds = null): Collection
    {
        $lines = $this->lines($organizationId, $variantIds);
        if ($lines->isEmpty()) {
            return collect();
        }
        $shortfalls = collect();
        foreach ($lines->chunk(500) as $chunk) {
            $shortfalls = $shortfalls->concat($this->assess($organizationId, $chunk->values()));
        }

        return $shortfalls->values();
    }

    /** Confirmed open lines, plus draft lines that received supplier goods. */
    private function lines(int $organizationId, ?array $variantIds): Collection
    {
        return DB::table('sales_order_lines as l')
            ->join('sales_orders as o', 'o.id', '=', 'l.sales_order_id')
            ->where('l.organization_id', $organizationId)->whereNull('o.sandbox_id')->whereNotNull('l.product_variant_id')
            ->when($variantIds !== null, fn (Builder $query) => $query->whereIn('l.product_variant_id', $variantIds))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $confirmed) => $confirmed->where('o.status', SalesOrderStatus::Confirmed->value)
                    ->where('o.fulfillment_status', '!=', SalesOrderFulfillmentStatus::Fulfilled->value))
                ->orWhere(fn (Builder $draft) => $draft->where('o.status', SalesOrderStatus::Draft->value)
                    ->whereExists(fn (Builder $received) => $received->from('sales_order_procurements as p')
                        ->whereColumn('p.sales_order_line_id', 'l.id')->where('p.organization_id', $organizationId)
                        ->where('p.status', '!=', SupplierProcurementStatus::Cancelled->value)->where('p.received_quantity', '>', 0))))
            ->orderBy('l.id')
            ->get(['l.id', 'l.product_variant_id', 'l.quantity', 'o.id as order_id', 'o.order_number', 'o.status']);
    }

    private function assess(int $organizationId, Collection $lines): Collection
    {
        $ids = $lines->pluck('id')->all();
        $allocations = DB::table('sales_order_inventory_allocations as a')
            ->leftJoin('inventory_reservations as r', fn ($join) => $join->on('r.id', '=', 'a.inventory_reservation_id')->on('r.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organizationId)->whereIn('a.sales_order_line_id', $ids)->orderBy('a.id')
            ->get(['a.sales_order_line_id as line_id', 'a.warehouse_id', 'a.quantity as allocated', 'r.status', 'r.quantity as held'])
            ->groupBy('line_id');
        $procurements = DB::table('sales_order_procurements')->where('organization_id', $organizationId)->whereIn('sales_order_line_id', $ids)
            ->get(['id', 'sales_order_line_id as line_id', 'status', 'quantity', 'received_quantity'])->groupBy('line_id');
        // Receipt holds still referenced by their requirement (no allocation owns them yet).
        $receiptHolds = DB::table('inventory_reservations as r')
            ->join('sales_order_procurements as p', fn ($join) => $join->on('p.id', '=', 'r.reference_id')->on('p.organization_id', '=', 'r.organization_id'))
            ->leftJoin('sales_order_inventory_allocations as a', fn ($join) => $join->on('a.inventory_reservation_id', '=', 'r.id')->on('a.organization_id', '=', 'r.organization_id'))
            ->where('r.organization_id', $organizationId)->where('r.reference_type', SalesOrderProcurement::class)
            ->where('r.status', InventoryReservationStatus::Active->value)->whereNull('a.id')
            ->whereIn('p.sales_order_line_id', $ids)
            ->get(['p.sales_order_line_id as line_id', 'r.quantity'])->groupBy('line_id');
        $shipped = DB::table('fulfillment_items as i')
            ->join('fulfillments as f', fn ($join) => $join->on('f.id', '=', 'i.fulfillment_id')->on('f.organization_id', '=', 'i.organization_id'))
            ->where('i.organization_id', $organizationId)->whereIn('i.sales_order_line_id', $ids)->whereNotNull('f.stock_consumed_at')
            ->get(['i.sales_order_line_id as line_id', 'i.quantity'])->groupBy('line_id');
        $receiptWarehouses = DB::table('procurement_receipts as pr')
            ->join('sales_order_procurements as p', 'p.id', '=', 'pr.sales_order_procurement_id')
            ->where('pr.organization_id', $organizationId)->whereIn('p.sales_order_line_id', $ids)->orderBy('pr.id')
            ->get(['p.sales_order_line_id as line_id', 'pr.warehouse_id'])->groupBy('line_id');

        return $lines->map(function (object $line) use ($allocations, $procurements, $receiptHolds, $shipped, $receiptWarehouses) {
            $rows = $allocations->get($line->id, collect());
            $active = $rows->where('status', InventoryReservationStatus::Active->value);
            $held = $this->sum($active->pluck('held')->concat($receiptHolds->get($line->id, collect())->pluck('quantity')));
            $requirements = $procurements->get($line->id, collect());

            if ($line->status === SalesOrderStatus::Draft->value) {
                $received = $this->sum($requirements->where('status', '!=', SupplierProcurementStatus::Cancelled->value)->pluck('received_quantity'));
                $short = InventoryQuantity::subtract($received, $held);
                $warehouseId = $receiptWarehouses->get($line->id, collect())->first()?->warehouse_id;
            } else {
                // Shipments recorded either way; the larger figure covers consumption without a shipment record.
                $consumed = $this->sum($rows->where('status', InventoryReservationStatus::Consumed->value)->pluck('held'));
                $recorded = $this->sum($shipped->get($line->id, collect())->pluck('quantity'));
                if (InventoryQuantity::compare($recorded, $consumed) > 0) {
                    $consumed = $recorded;
                }
                $awaited = $this->sum($requirements
                    ->reject(fn (object $p) => in_array($p->status, [SupplierProcurementStatus::Cancelled->value, SupplierProcurementStatus::Unavailable->value, SupplierProcurementStatus::Completed->value], true))
                    ->map(function (object $p) {
                        $open = InventoryQuantity::subtract((string) $p->quantity, (string) $p->received_quantity);

                        return InventoryQuantity::compare($open, InventoryQuantity::ZERO) > 0 ? $open : InventoryQuantity::ZERO;
                    }));
                $short = InventoryQuantity::subtract(InventoryQuantity::subtract(InventoryQuantity::subtract((string) $line->quantity, $consumed), $held), $awaited);
                $unheld = $rows->filter(fn (object $a) => $a->status === null || $a->status === InventoryReservationStatus::Released->value);
                $unheldQuantity = $this->sum($unheld->pluck('allocated'));
                if (InventoryQuantity::compare($unheldQuantity, $short) > 0) {
                    $short = $unheldQuantity;
                }
                $warehouseId = ($unheld->first() ?? $rows->first())?->warehouse_id;
            }

            if (InventoryQuantity::compare($short, InventoryQuantity::ZERO) <= 0) {
                return null;
            }

            return [
                'order_id' => (int) $line->order_id, 'order_number' => (string) $line->order_number, 'line_id' => (int) $line->id,
                'product_variant_id' => (int) $line->product_variant_id,
                'warehouse_id' => $warehouseId === null ? null : (int) $warehouseId, 'quantity' => $short,
            ];
        })->filter()->values();
    }

    private function sum(Collection $quantities): string
    {
        return $quantities->reduce(fn (string $sum, mixed $quantity) => InventoryQuantity::add($sum, (string) $quantity), InventoryQuantity::ZERO);
    }
}
