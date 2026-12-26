<?php

namespace App\Services\Inventory;

use App\Models\Organization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PUR-05 T06 (P-29): the condition ledger — goods held outside sellable stock (quarantine, damaged) from customer returns
 * and supplier deliveries, with every release, write-off, return and reversal. One query for the page and its export.
 */
class ConditionLedgerQuery
{
    public const CONDITIONS = ['quarantine', 'damaged'];

    public const KINDS = ['received', 'released', 'written_off', 'returned', 'reversed'];

    /** @param  array<string, mixed>  $filters  warehouse, condition, kind, search, from, to */
    public function rows(Organization $organization, array $filters): Builder
    {
        $orgId = (int) $organization->getKey();

        return DB::table('inventory_condition_movements as m')
            ->join('product_variants as v', fn ($join) => $join->on('v.id', '=', 'm.product_variant_id')->on('v.organization_id', '=', 'm.organization_id'))
            ->join('products as p', fn ($join) => $join->on('p.id', '=', 'v.product_id')->on('p.organization_id', '=', 'v.organization_id'))
            ->leftJoin('warehouses as w', fn ($join) => $join->on('w.id', '=', 'm.warehouse_id')->on('w.organization_id', '=', 'm.organization_id'))
            ->leftJoin('users as u', 'u.id', '=', 'm.performed_by_user_id')
            ->leftJoin('customer_return_lines as crl', fn ($join) => $join->on('crl.id', '=', 'm.customer_return_line_id')->on('crl.organization_id', '=', 'm.organization_id'))
            ->leftJoin('customer_returns as cr', fn ($join) => $join->on('cr.id', '=', 'crl.customer_return_id')->on('cr.organization_id', '=', 'crl.organization_id'))
            ->leftJoin('goods_receipt_lines as gl', fn ($join) => $join->on('gl.id', '=', 'm.goods_receipt_line_id')->on('gl.organization_id', '=', 'm.organization_id'))
            ->leftJoin('goods_receipts as g', fn ($join) => $join->on('g.id', '=', 'gl.goods_receipt_id')->on('g.organization_id', '=', 'gl.organization_id'))
            ->where('m.organization_id', $orgId)
            ->when($filters['warehouse'] ?? null, fn ($query, int $warehouse) => $query->where('m.warehouse_id', $warehouse))
            ->when($filters['condition'] ?? null, fn ($query, string $condition) => $query->where('m.condition', $condition))
            ->when($filters['kind'] ?? null, fn ($query, string $kind) => $query->where('m.kind', $kind))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->whereDate('m.created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->whereDate('m.created_at', '<=', $to))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('v.sku', 'like', "%{$search}%")->orWhere('p.name', 'like', "%{$search}%")))
            ->orderByDesc('m.id')
            ->select(['m.id', 'm.created_at', 'm.condition', 'm.kind', 'm.quantity', 'm.reason', 'm.inventory_movement_id',
                'm.customer_return_line_id', 'm.goods_receipt_line_id', 'v.id as variant_id', 'v.sku', 'v.label as variant', 'p.id as product_id',
                'p.name as product', 'w.name as warehouse', 'u.name as user', 'cr.id as customer_return_id', 'cr.return_number',
                'g.id as goods_receipt_id', 'g.receipt_number']);
    }
}
