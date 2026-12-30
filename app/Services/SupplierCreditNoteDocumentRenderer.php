<?php

namespace App\Services;

use App\Enums\SupplierCreditNoteStatus;
use App\Models\SupplierCreditAllocation;
use App\Models\SupplierCreditNote;
use App\Models\SupplierCreditNoteLine;
use App\Support\Decimal;

/**
 * The "Fiche avoir fournisseur", an internal record of a received supplier credit note. It is not the supplier's
 * document and is never presented as a reissue of it.
 */
class SupplierCreditNoteDocumentRenderer
{
    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentValueFormatter $format,
        private readonly DocumentSellerProfile $sellerProfile,
    ) {}

    /** @return array<string, mixed> */
    public function payload(SupplierCreditNote $note): array
    {
        $note->loadMissing(['organization', 'store', 'supplier', 'purchaseOrder', 'supplierReturn', 'supplierInvoice', 'createdBy', 'approvedBy',
            'lines.productVariant', 'allocations.obligation']);
        $watermark = match ($note->status) {
            SupplierCreditNoteStatus::Draft => 'BROUILLON',
            SupplierCreditNoteStatus::Approved => null,
            SupplierCreditNoteStatus::Void => 'ANNULÉ',
        };
        $allocated = $note->allocations->whereNull('reversed_at')
            ->reduce(fn (string $sum, SupplierCreditAllocation $row) => Decimal::add($sum, (string) $row->amount), '0');
        $available = Decimal::subtract((string) $note->total_ttc, $allocated);

        return [
            'title' => 'Fiche avoir fournisseur',
            'watermark' => $watermark,
            'seller' => $this->sellerProfile->snapshot($note->organization, $note->store),
            // A credit note freezes no supplier identity: the current supplier record is shown.
            'supplier' => [
                'name' => $note->supplier?->name,
                'address' => $note->supplier?->address,
                'ice' => $note->supplier?->ice,
            ],
            'document' => [
                'number' => $note->internal_number,
                'supplier_number' => $note->credit_note_number,
                'status' => match ($note->status) {
                    SupplierCreditNoteStatus::Draft => 'Brouillon',
                    SupplierCreditNoteStatus::Approved => 'Approuvé',
                    SupplierCreditNoteStatus::Void => 'Annulé',
                },
                'credit_note_date' => $this->format->date($note->credit_note_date),
                'store_name' => $note->store?->name,
                'supplier_return_number' => $note->supplierReturn?->return_number,
                'purchase_order_number' => $note->purchaseOrder?->purchase_order_number,
                'supplier_invoice_number' => $note->supplierInvoice?->internal_number,
                'currency' => $note->currency_code,
                'exchange_rate' => $note->exchange_rate === null ? null : $this->format->decimal((string) $note->exchange_rate),
                'notes' => $note->notes,
                'created_by' => $note->createdBy?->name,
                'approved_by' => $note->approvedBy?->name,
                'approved_on' => $this->format->date($note->approved_at),
                'voided_on' => $this->format->date($note->voided_at),
                'void_reason' => $note->void_reason,
            ],
            'lines' => $note->lines->map(fn (SupplierCreditNoteLine $line) => [
                'position' => $line->position,
                'kind' => match ($line->kind->value) {
                    'return' => 'Retour',
                    'price' => 'Remise sur prix',
                    default => 'Autre',
                },
                'description' => $line->description,
                'sku' => $line->productVariant?->sku,
                'quantity' => $this->format->decimal((string) $line->quantity),
                'unit_price_ht' => $this->format->money((string) $line->unit_price_ht),
                'tax_rate' => $this->format->decimal((string) $line->tax_rate_percent),
                'line_ht' => $this->format->money((string) $line->line_ht),
                'line_tva' => $this->format->money((string) $line->line_tva),
                'line_ttc' => $this->format->money((string) $line->line_ttc),
            ])->all(),
            'totals' => [
                'ht' => $this->format->money((string) $note->subtotal_ht),
                'tva' => $this->format->money((string) $note->total_tva),
                'ttc' => $this->format->money((string) $note->total_ttc),
            ],
            'allocations' => $note->allocations->sortBy('id')->map(fn (SupplierCreditAllocation $row) => [
                'obligation_number' => $row->obligation?->obligation_number,
                'allocated_on' => $this->format->date($row->allocated_on),
                'amount' => $this->format->money((string) $row->amount),
                'reversed' => $row->reversed_at !== null,
            ])->values()->all(),
            'allocated' => $this->format->money($allocated),
            // Only an approved credit can be used against payables.
            'available' => $note->status === SupplierCreditNoteStatus::Approved
                ? $this->format->money(Decimal::compare($available, '0') > 0 ? $available : '0')
                : null,
            // No stamp apposition: the shared partial renders nothing for null.
            'stamp' => null,
        ];
    }

    public function html(SupplierCreditNote $note): string
    {
        return view($this->templates->supplierCreditNoteView($this->templates->currentSupplierCreditNoteVersion()), $this->payload($note))->render();
    }
}
