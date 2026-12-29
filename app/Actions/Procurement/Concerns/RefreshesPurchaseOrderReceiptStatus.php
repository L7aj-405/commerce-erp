<?php

namespace App\Actions\Procurement\Concerns;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use App\Support\Decimal;

/** Partially received / received status of a purchase order after a receipt (the caller already holds its lock). */
trait RefreshesPurchaseOrderReceiptStatus
{
    private function refreshPurchaseOrderStatus(User $actor, int $organizationId, int $purchaseOrderId): void
    {
        $purchaseOrder = PurchaseOrder::query()->where('organization_id', $organizationId)->whereKey($purchaseOrderId)
            ->with(['lines', 'organization', 'store'])->firstOrFail();
        $complete = $purchaseOrder->lines->every(fn (PurchaseOrderLine $line) => Decimal::compare($line->openQuantity(), '0') <= 0);
        if ($complete && $purchaseOrder->closed_short_at === null
            && $purchaseOrder->lines->contains(fn (PurchaseOrderLine $line) => Decimal::compare((string) $line->closed_quantity, '0') > 0)) {
            $purchaseOrder->closed_short_at = now();
        }
        $status = $complete ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartiallyReceived;
        if ($purchaseOrder->status === $status) {
            return;
        }
        $old = $purchaseOrder->status;
        $purchaseOrder->status = $status;
        $purchaseOrder->save();

        $this->audit->record($complete ? 'purchase_order.received' : 'purchase_order.partially_received', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
            oldValues: ['status' => $old->value],
            newValues: ['purchase_order_number' => $purchaseOrder->purchase_order_number, 'status' => $status->value]);
    }
}
