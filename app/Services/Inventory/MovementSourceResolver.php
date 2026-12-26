<?php

namespace App\Services\Inventory;

use App\Models\CustomerReturn;
use App\Models\GoodsReceipt;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\PurchaseOrder;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\SalesOrderProcurement;
use App\Models\SupplierReturn;

/**
 * PUR-05 T06 (P-34): the business document behind a stock movement, for the journal and its export.
 * Links point to the existing pages, which apply their own permissions; unknown sources keep their stored reference.
 */
class MovementSourceResolver
{
    /** @return array{label: string, number: ?string, url: ?string} */
    public function resolve(InventoryMovement $movement): array
    {
        $type = $movement->reference_type;
        $id = $movement->reference_id === null ? null : (int) $movement->reference_id;
        $metadata = is_array($movement->metadata) ? $movement->metadata : [];
        $salesOrderId = isset($metadata['sales_order_id']) ? (int) $metadata['sales_order_id'] : null;

        return match ($type) {
            GoodsReceipt::class => ['label' => 'Réception fournisseur', 'number' => $movement->reference, 'url' => $id ? "/procurement/goods-receipts/{$id}" : null],
            SupplierReturn::class => ['label' => 'Retour fournisseur', 'number' => $movement->reference, 'url' => $id ? "/procurement/supplier-returns/{$id}" : null],
            PurchaseOrder::class => ['label' => 'Commande fournisseur', 'number' => $movement->reference, 'url' => $id ? "/procurement/purchase-orders/{$id}" : null],
            SalesOrderProcurement::class, SalesOrderInventoryAllocation::class, InventoryReservation::class => [
                'label' => $type === SalesOrderProcurement::class ? 'Réception pour commande client' : 'Commande client',
                'number' => $movement->reference, 'url' => $salesOrderId ? "/sales/orders/{$salesOrderId}" : null,
            ],
            CustomerReturn::class => ['label' => 'Retour client', 'number' => $movement->reference, 'url' => $id ? "/sales/returns/{$id}" : null],
            'inventory_transfer' => ['label' => 'Transfert', 'number' => $movement->reference, 'url' => $id ? "/inventory/transfers/{$id}" : null],
            default => ['label' => $movement->reference !== null ? 'Référence' : 'Saisie manuelle', 'number' => $movement->reference, 'url' => null],
        };
    }
}
