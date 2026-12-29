<?php

namespace App\Actions\Procurement\Concerns;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Services\Procurement\PurchaseOrderSnapshot;
use Illuminate\Validation\ValidationException;

/** PUR-04 T05: only the current issued revision of a placed order goes to the supplier. */
trait RequiresIssuedPurchaseOrder
{
    private function assertPlaced(PurchaseOrder $purchaseOrder): void
    {
        if (! in_array($purchaseOrder->status, [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received], true)) {
            throw ValidationException::withMessages(['purchase_order' => 'Seule une commande fournisseur passée au fournisseur peut être envoyée.']);
        }
    }

    private function currentRevisionOrFail(PurchaseOrder $purchaseOrder): PurchaseOrderRevision
    {
        $snapshots = app(PurchaseOrderSnapshot::class);
        $revision = PurchaseOrderRevision::query()->where('organization_id', $purchaseOrder->organization_id)
            ->where('purchase_order_id', $purchaseOrder->getKey())->orderByDesc('revision_number')->first();
        if ($revision === null || $revision->content_sha256 !== $snapshots->contentHash($snapshots->build($purchaseOrder))) {
            throw ValidationException::withMessages(['purchase_order' => 'Émettez une nouvelle révision avant d’envoyer.']);
        }

        return $revision;
    }
}
