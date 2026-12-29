<?php

namespace App\Services;

use App\Enums\SupplierReturnLineSource;
use App\Enums\SupplierReturnResolution;
use App\Enums\SupplierReturnStatus;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Support\InventoryQuantity;

/** PUR-07 T05: the "Bon de retour fournisseur" (RF-). Quantities only, never prices. */
class SupplierReturnDocumentRenderer
{
    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentValueFormatter $format,
        private readonly DocumentSellerProfile $sellerProfile,
    ) {}

    /** @return array<string, mixed> */
    public function payload(SupplierReturn $return): array
    {
        $return->loadMissing(['organization', 'store', 'supplier', 'warehouse', 'purchaseOrder', 'shippedBy', 'lines.productVariant.product']);
        [$status, $watermark] = match ($return->status) {
            SupplierReturnStatus::Draft => ['Brouillon', 'BROUILLON'],
            SupplierReturnStatus::Shipped => ['Expédié', null],
            SupplierReturnStatus::Cancelled => ['Abandonné', 'ABANDONNÉ'],
        };
        $total = InventoryQuantity::ZERO;
        foreach ($return->lines as $line) {
            $total = InventoryQuantity::add($total, (string) $line->quantity);
        }

        return [
            'title' => 'Bon de retour fournisseur',
            'watermark' => $watermark,
            'seller' => $this->sellerProfile->snapshot($return->organization, $return->store),
            'supplier' => ['name' => $return->supplier?->name, 'address' => $return->supplier?->address],
            'document' => [
                'number' => $return->return_number,
                'status' => $status,
                'return_date' => $this->format->date($return->return_date),
                'store_name' => $return->store?->name,
                'purchase_order_number' => $return->purchaseOrder?->purchase_order_number,
                'warehouse' => $return->warehouse?->name,
                'carrier_reference' => $return->carrier_reference,
                'reason' => $return->reason,
                'notes' => $return->notes,
                'shipped_by' => $return->shippedBy?->name,
            ],
            'lines' => $return->lines->map(function (SupplierReturnLine $line) {
                $name = (string) $line->productVariant?->product?->name;

                return [
                    'position' => $line->position,
                    'sku' => $line->productVariant?->sku,
                    'name' => $line->productVariant?->label ? $name.' — '.$line->productVariant->label : $name,
                    'source' => $line->source === SupplierReturnLineSource::Quarantine ? 'Quarantaine' : 'Stock',
                    'quantity' => $this->format->decimal((string) $line->quantity),
                    'resolution' => $line->resolution === SupplierReturnResolution::Replacement ? 'Remplacement' : 'Avoir',
                    'reason' => $line->reason,
                ];
            })->all(),
            'total' => $this->format->decimal($total),
            // No stamp apposition: the shared partial renders nothing for null.
            'stamp' => null,
        ];
    }

    public function html(SupplierReturn $return): string
    {
        return view($this->templates->supplierReturnView($this->templates->currentSupplierReturnVersion()), $this->payload($return))->render();
    }
}
