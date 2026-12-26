<?php

namespace App\Services;

use App\Enums\SupplierConsultationStatus;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationLine;

/** PUR-04 T04: the request for quotation ("Demande de prix"): articles and quantities, never a price. */
class SupplierConsultationDocumentRenderer
{
    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentValueFormatter $format,
        private readonly DocumentSellerProfile $sellerProfile,
    ) {}

    /** @return array<string, mixed> */
    public function payload(SupplierConsultation $consultation, ?Supplier $supplier = null): array
    {
        $consultation->loadMissing(['organization', 'store', 'lines.productVariant:id,product_id,sku,label', 'lines.productVariant.product:id,name']);

        return [
            'title' => 'Demande de prix',
            'watermark' => $consultation->status === SupplierConsultationStatus::Cancelled ? 'ANNULÉE' : null,
            'seller' => $this->sellerProfile->snapshot($consultation->organization, $consultation->store),
            'supplier' => $supplier?->only(['name', 'ice', 'address', 'phone', 'email']),
            'document' => [
                'number' => $consultation->consultation_number,
                'date' => $this->format->date($consultation->created_at),
                'reply_by' => $this->format->date($consultation->reply_by),
                'store_name' => $consultation->store?->name,
                'currency' => $consultation->currency_code,
                'notes' => $consultation->notes,
            ],
            'lines' => $consultation->lines->map(fn (SupplierConsultationLine $line) => [
                'sku' => $line->productVariant?->sku,
                'name' => trim(($line->productVariant?->product?->name ?? '').($line->productVariant?->label ? ' — '.$line->productVariant->label : '')),
                'quantity' => $this->format->decimal($line->quantity),
                'note' => $line->note,
            ])->all(),
            'stamp' => null,
        ];
    }

    public function html(SupplierConsultation $consultation, ?Supplier $supplier = null): string
    {
        return view($this->templates->supplierConsultationView($this->templates->currentSupplierConsultationVersion()),
            $this->payload($consultation, $supplier))->render();
    }
}
