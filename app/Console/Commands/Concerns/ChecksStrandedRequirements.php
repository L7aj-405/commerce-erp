<?php

namespace App\Console\Commands\Concerns;

use App\Enums\SalesOrderStatus;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SalesOrderProcurement;
use App\Models\Supplier;
use App\Support\Decimal;

/**
 * PUR-02 P-03: a requirement left "pending_supplier" (the former supplier
 * change) can neither be ordered nor confirmed. These are the conditions under
 * which it may be restored to "À commander", shared by the read-only diagnostic
 * and the single-id restore. With $lock the rows are read FOR UPDATE; the caller
 * already holds the sales order and requirement locks (order → line →
 * requirement → purchase order lines).
 */
trait ChecksStrandedRequirements
{
    /** @return list<string> empty when the requirement can be restored */
    private function restoreBlockers(SalesOrderProcurement $requirement, ?SalesOrder $order, ?SalesOrderLine $line, bool $lock = false): array
    {
        $blockers = [];
        if ($order === null || ! in_array($order->status, [SalesOrderStatus::Draft, SalesOrderStatus::Confirmed], true)) {
            $blockers[] = 'sales order missing or cancelled';
        }
        if ($line === null || (int) $line->product_variant_id !== (int) $requirement->product_variant_id) {
            $blockers[] = 'sales order line missing or changed article';
        } elseif (Decimal::compare((string) $requirement->quantity, (string) $line->quantity) > 0) {
            $blockers[] = 'quantity exceeds the sales order line';
        }
        $supplier = $requirement->supplier_id === null ? null : Supplier::query()
            ->where('organization_id', $requirement->organization_id)->whereKey($requirement->supplier_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($supplier === null || ! $supplier->active) {
            $blockers[] = 'supplier missing or inactive';
        }
        if (Decimal::compare((string) ($requirement->received_quantity ?? '0'), '0') > 0) {
            $blockers[] = 'goods already received';
        }
        if (Decimal::compare($requirement->activePurchaseOrderQuantity($lock), '0') > 0) {
            $blockers[] = 'on an active purchase order';
        }

        return $blockers;
    }

    private function salesOrderOf(SalesOrderProcurement $requirement, bool $lock = false): ?SalesOrder
    {
        return SalesOrder::query()->where('organization_id', $requirement->organization_id)
            ->whereKey($requirement->sales_order_id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    private function salesOrderLineOf(SalesOrderProcurement $requirement, bool $lock = false): ?SalesOrderLine
    {
        if ($requirement->sales_order_line_id === null) {
            return null;
        }

        return SalesOrderLine::query()->where('organization_id', $requirement->organization_id)
            ->where('sales_order_id', $requirement->sales_order_id)->whereKey($requirement->sales_order_line_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }
}
