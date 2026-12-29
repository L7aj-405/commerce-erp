<?php

namespace App\Services;

use App\Enums\GoodsReceiptStatus;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\ProductVariant;
use App\Support\InventoryQuantity;

/** PUR-05 T07: the "Bon de réception" of a goods receipt. Quantities only, never prices. */
class GoodsReceiptDocumentRenderer
{
    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentValueFormatter $format,
        private readonly DocumentSellerProfile $sellerProfile,
    ) {}

    /** @return array<string, mixed> */
    public function payload(GoodsReceipt $receipt): array
    {
        $receipt->loadMissing([
            'organization', 'store', 'supplier', 'warehouse', 'purchaseOrder', 'postedBy',
            'lines.orderedVariant.product', 'lines.receivedVariant.product', 'lines.purchaseOrderLine',
        ]);
        $reversed = $receipt->status === GoodsReceiptStatus::Reversed;
        $totals = ['accepted' => InventoryQuantity::ZERO, 'quarantine' => InventoryQuantity::ZERO, 'rejected' => InventoryQuantity::ZERO];
        foreach ($receipt->lines as $line) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] = InventoryQuantity::add($totals[$key], (string) $line->{$key.'_quantity'});
            }
        }

        return [
            'title' => 'Bon de réception',
            'banner' => $reversed ? 'ANNULÉE — '.$receipt->reversal_reason : null,
            'watermark' => $reversed ? 'ANNULÉE' : null,
            'seller' => $this->sellerProfile->snapshot($receipt->organization, $receipt->store),
            'supplier' => ['name' => $receipt->supplier?->name, 'address' => $receipt->supplier?->address],
            'document' => [
                'number' => $receipt->receipt_number,
                'status' => $reversed ? 'Annulée' : 'Validée',
                'received_on' => $this->format->date($receipt->received_on),
                'store_name' => $receipt->store?->name,
                'purchase_order_number' => $receipt->purchaseOrder?->purchase_order_number,
                'warehouse' => $receipt->warehouse?->name,
                'supplier_delivery_reference' => $receipt->supplier_delivery_reference,
                'notes' => $receipt->notes,
                'posted_by' => $receipt->postedBy?->name,
            ],
            'lines' => $receipt->lines->map(fn (GoodsReceiptLine $line) => [
                'position' => $line->position,
                'order_line_position' => $line->purchaseOrderLine?->position,
                'ordered' => $this->article($line->orderedVariant),
                'received' => (int) $line->ordered_variant_id !== (int) $line->received_variant_id ? $this->article($line->receivedVariant) : null,
                'accepted' => $this->format->decimal((string) $line->accepted_quantity),
                'quarantine' => $this->format->decimal((string) $line->quarantine_quantity),
                'rejected' => $this->format->decimal((string) $line->rejected_quantity),
                'rejection_reason' => $line->rejection_reason,
                'note' => $line->note,
            ])->all(),
            'totals' => array_map(fn (string $value) => $this->format->decimal($value), $totals),
            // Goods receipts have no stamp apposition: the shared partial renders nothing for null.
            'stamp' => null,
        ];
    }

    public function html(GoodsReceipt $receipt): string
    {
        return view($this->templates->goodsReceiptView($this->templates->currentGoodsReceiptVersion()), $this->payload($receipt))->render();
    }

    /** @return array{sku: ?string, name: string} */
    private function article(?ProductVariant $variant): array
    {
        $name = (string) $variant?->product?->name;

        return ['sku' => $variant?->sku, 'name' => $variant?->label ? $name.' — '.$variant->label : $name];
    }
}
