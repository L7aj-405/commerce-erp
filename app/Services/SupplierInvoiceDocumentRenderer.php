<?php

namespace App\Services;

use App\Enums\SupplierInvoiceStatus;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceInstallment;
use App\Models\SupplierInvoiceLine;

/**
 * PUR-08 P8-9 (P-38): the "Fiche facture fournisseur", an internal record of a received invoice. It is not the supplier's
 * document and is never presented as a reissue of it.
 */
class SupplierInvoiceDocumentRenderer
{
    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentValueFormatter $format,
        private readonly DocumentSellerProfile $sellerProfile,
    ) {}

    /** @return array<string, mixed> */
    public function payload(SupplierInvoice $invoice): array
    {
        $invoice->loadMissing(['organization', 'store', 'supplier', 'purchaseOrder', 'createdBy', 'approvedBy', 'lines', 'installments']);
        $watermark = match ($invoice->status) {
            SupplierInvoiceStatus::Draft => 'BROUILLON',
            SupplierInvoiceStatus::Approved => null,
            SupplierInvoiceStatus::Void => 'ANNULÉE',
        };
        // An approved invoice keeps the supplier identity frozen at approval.
        $approved = $invoice->approved_at !== null;

        return [
            'title' => 'Fiche facture fournisseur',
            'watermark' => $watermark,
            'seller' => $this->sellerProfile->snapshot($invoice->organization, $invoice->store),
            'supplier' => [
                'name' => ($approved ? $invoice->supplier_name_snapshot : null) ?: $invoice->supplier?->name,
                'address' => $invoice->supplier?->address,
                'ice' => $approved ? $invoice->supplier_ice_snapshot : $invoice->supplier?->ice,
            ],
            'document' => [
                'number' => $invoice->internal_number,
                'supplier_number' => $invoice->invoice_number,
                'status' => $invoice->status->label(),
                'invoice_date' => $this->format->date($invoice->invoice_date),
                'store_name' => $invoice->store?->name,
                'purchase_order_number' => $invoice->purchaseOrder?->purchase_order_number,
                'currency' => $invoice->currency_code,
                'exchange_rate' => $invoice->exchange_rate === null ? null : $this->format->decimal((string) $invoice->exchange_rate),
                'notes' => $invoice->notes,
                'created_by' => $invoice->createdBy?->name,
                'approved_by' => $invoice->approvedBy?->name,
                'approved_on' => $this->format->date($invoice->approved_at),
                'voided_on' => $this->format->date($invoice->voided_at),
                'void_reason' => $invoice->void_reason,
            ],
            'lines' => $invoice->lines->map(fn (SupplierInvoiceLine $line) => [
                'position' => $line->position,
                'description' => $line->description,
                'quantity' => $this->format->decimal((string) $line->quantity),
                'unit_price_ht' => $this->format->money((string) $line->unit_price_ht),
                'tax_rate' => $this->format->decimal((string) $line->tax_rate_percent),
                'line_ht' => $this->format->money((string) $line->line_ht),
                'line_tva' => $this->format->money((string) $line->line_tva),
                'line_ttc' => $this->format->money((string) $line->line_ttc),
            ])->all(),
            'totals' => [
                'ht' => $this->format->money((string) $invoice->subtotal_ht),
                'tva' => $this->format->money((string) $invoice->total_tva),
                'rounding' => (float) $invoice->rounding_adjustment === 0.0 ? null : $this->format->money((string) $invoice->rounding_adjustment),
                'ttc' => $this->format->money((string) $invoice->total_ttc),
            ],
            'installments' => $invoice->installments->map(fn (SupplierInvoiceInstallment $installment) => [
                'due_date' => $this->format->date($installment->due_date),
                'amount' => $this->format->money((string) $installment->amount),
            ])->all(),
            // No stamp apposition: the shared partial renders nothing for null.
            'stamp' => null,
        ];
    }

    public function html(SupplierInvoice $invoice): string
    {
        return view($this->templates->supplierInvoiceView($this->templates->currentSupplierInvoiceVersion()), $this->payload($invoice))->render();
    }
}
