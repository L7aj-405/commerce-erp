<?php

namespace App\Services\Procurement;

use App\Enums\SupplierInvoiceStatus;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * PUR-02 (P-01, P-05, P-06): how much of each purchase-order line is already on supplier invoices.
 *
 * "Non-void" = draft or approved invoices (a draft is evidence the supplier billed it and blocks destructive changes);
 * "approved" = invoices that froze the commercial terms. Supplier invoices exist only in the live environment: a
 * sandbox purchase order has none (its line ids live in another table), so callers skip this for sandbox orders.
 *
 * With $lock, the invoice lines are read FOR UPDATE: callers must already hold the purchase order / line locks
 * (canonical order: purchase orders -> purchase order lines -> supplier invoices).
 */
final class PurchaseOrderLineInvoicing
{
    /**
     * @param  list<int>  $purchaseOrderLineIds
     * @return array<int, array{non_void: string, approved: string}>
     */
    public function quantities(int $organizationId, array $purchaseOrderLineIds, bool $lock = false): array
    {
        if ($purchaseOrderLineIds === []) {
            return [];
        }

        $rows = DB::table('supplier_invoice_lines as l')
            ->join('supplier_invoices as i', fn ($join) => $join->on('i.id', '=', 'l.supplier_invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $organizationId)
            ->whereIn('l.purchase_order_line_id', $purchaseOrderLineIds)
            ->where('i.status', '!=', SupplierInvoiceStatus::Void->value)
            ->orderBy('l.id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['l.purchase_order_line_id', 'l.quantity', 'i.status']);

        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row->purchase_order_line_id;
            $result[$id] ??= ['non_void' => '0.0000', 'approved' => '0.0000'];
            $result[$id]['non_void'] = Decimal::add($result[$id]['non_void'], (string) $row->quantity);
            if ($row->status === SupplierInvoiceStatus::Approved->value) {
                $result[$id]['approved'] = Decimal::add($result[$id]['approved'], (string) $row->quantity);
            }
        }

        return $result;
    }
}
