<?php

namespace App\Services\Inventory\Integrity;

use App\Models\Organization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only business records around one stock identity (warehouse + variant),
 * including reservations that the audit log saw created but that no longer
 * exist, and the data resets recorded for the organization.
 */
class InventoryIntegrityRecords
{
    private const LIMIT = 50;

    /** @return array<string, mixed> */
    public function for(Organization $organization, int $warehouseId, int $variantId): array
    {
        $organizationId = (int) $organization->getKey();
        $identity = fn (Builder $query, string $prefix = '') => $query
            ->where("{$prefix}organization_id", $organizationId)
            ->where("{$prefix}warehouse_id", $warehouseId)
            ->where("{$prefix}product_variant_id", $variantId);

        return [
            'reservations' => $identity(DB::table('inventory_reservations')->where('organization_id', $organizationId))->orderByDesc('id')->limit(self::LIMIT)
                ->get(['id', 'quantity', 'status', 'reference_type', 'reference_id', 'reference', 'created_at', 'updated_at'])
                ->map(fn (object $row) => ['reference_type' => class_basename((string) $row->reference_type)] + (array) $row)->values(),
            'orders' => DB::table('sales_order_lines as l')
                ->join('sales_orders as o', 'o.id', '=', 'l.sales_order_id')
                ->leftJoin('sales_order_inventory_allocations as a', fn ($join) => $join->on('a.sales_order_line_id', '=', 'l.id')->where('a.warehouse_id', '=', $warehouseId))
                ->leftJoin('inventory_reservations as r', 'r.id', '=', 'a.inventory_reservation_id')
                ->where('l.organization_id', $organizationId)->where('l.product_variant_id', $variantId)->whereNull('o.sandbox_id')
                ->orderByDesc('o.id')->limit(self::LIMIT)
                ->get(['o.id', 'o.order_number', 'o.status', 'o.fulfillment_status', 'l.quantity', 'a.quantity as allocated', 'r.id as reservation_id', 'r.status as reservation_status']),
            'procurements' => DB::table('sales_order_procurements as p')
                ->join('sales_order_lines as l', 'l.id', '=', 'p.sales_order_line_id')
                ->where('p.organization_id', $organizationId)->where('l.product_variant_id', $variantId)
                ->orderByDesc('p.id')->limit(self::LIMIT)
                ->get(['p.id', 'p.procurement_number', 'p.status', 'p.quantity', 'p.sales_order_id']),
            'transfers' => DB::table('transfer_requests as t')
                ->join('transfer_request_lines as tl', 'tl.transfer_request_id', '=', 't.id')
                ->where('t.organization_id', $organizationId)->where('tl.product_variant_id', $variantId)
                ->where(fn (Builder $query) => $query->where('t.source_warehouse_id', $warehouseId)->orWhere('t.destination_warehouse_id', $warehouseId))
                ->orderByDesc('t.id')->limit(self::LIMIT)
                ->get(['t.id', 't.request_number', 't.status', 'tl.quantity']),
            'movements' => $identity(DB::table('inventory_movements')->where('organization_id', $organizationId))->orderByDesc('id')->limit(self::LIMIT)
                ->get(['id', 'movement_type', 'quantity', 'quantity_before', 'quantity_after', 'reference', 'created_at']),
            'vanished_reservations' => $this->vanished($organizationId, $warehouseId, $variantId),
            'data_resets' => $this->dataResets($organizationId),
        ];
    }

    /** Created according to the audit log, absent from the reservation table. */
    private function vanished(int $organizationId, int $warehouseId, int $variantId): Collection
    {
        $events = DB::table('audit_logs')->where('organization_id', $organizationId)
            ->whereIn('event', [
                'inventory.reservation.created', 'inventory.reservation.increased', 'inventory.reservation.decreased',
                'inventory.reservation.released', 'inventory.reservation.consumed',
            ])
            ->where('new_values->product_variant_id', $variantId)->where('new_values->warehouse_id', $warehouseId)
            ->orderBy('id')->get(['event', 'auditable_id', 'new_values', 'created_at']);
        if ($events->isEmpty()) {
            return collect();
        }
        $existing = DB::table('inventory_reservations')->where('organization_id', $organizationId)->whereIn('id', $events->pluck('auditable_id')->unique()->all())->pluck('id')->flip();

        return $events->reject(fn (object $event) => $existing->has($event->auditable_id))
            ->groupBy('auditable_id')
            ->map(function (Collection $history, int|string $id) {
                $last = $history->last();

                return [
                    'id' => (int) $id,
                    'quantity' => json_decode((string) $last->new_values, true)['quantity'] ?? null,
                    'last_event' => substr($last->event, strlen('inventory.reservation.')),
                    'created_at' => $history->first()->created_at,
                ];
            })->values()->take(self::LIMIT);
    }

    private function dataResets(int $organizationId): Collection
    {
        return DB::table('audit_logs')->where('organization_id', $organizationId)
            ->where('event', 'like', 'organization.data_reset%completed')
            ->orderByDesc('id')->limit(10)->get(['id', 'event', 'new_values', 'created_at'])
            ->map(function (object $row) {
                $values = json_decode((string) $row->new_values, true) ?: [];
                $affected = (array) ($values['affected'] ?? []);

                return [
                    'id' => $row->id, 'created_at' => $row->created_at, 'scope' => $values['scope'] ?? null,
                    'reservations_deleted' => $affected['sales_and_documents.inventory_reservations'] ?? null,
                    // Only the reset code of 2026-10-22 (commit 3cd4d35) recorded both counters: it
                    // deleted reservations without lowering the reserved balances.
                    'defective_version' => isset($affected['sales_and_documents.inventory_reservations'], $affected['sales_and_documents.sales_order_inventory_allocations']),
                ];
            });
    }
}
