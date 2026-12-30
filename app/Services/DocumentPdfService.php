<?php

namespace App\Services;

use App\Contracts\PdfGenerator;
use App\Enums\DeliveryNoteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\QuotationStatus;
use App\Models\CreditNote;
use App\Models\DeliveryNote;
use App\Models\GoodsReceipt;
use App\Models\InventoryCountSession;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierCreditNote;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\TransferRequest;
use Illuminate\Validation\ValidationException;

class DocumentPdfService
{
    public function __construct(
        private readonly PdfGenerator $pdf,
        private readonly InvoiceDocumentRenderer $invoices,
        private readonly DeliveryNoteDocumentRenderer $deliveryNotes,
        private readonly QuotationDocumentRenderer $quotations,
        private readonly TransferRequestDocumentRenderer $transferRequests,
        private readonly CreditNoteDocumentRenderer $creditNotes,
        private readonly PurchaseOrderDocumentRenderer $purchaseOrders,
        private readonly SupplierConsultationDocumentRenderer $consultations,
        private readonly GoodsReceiptDocumentRenderer $goodsReceipts,
        private readonly SupplierReturnDocumentRenderer $supplierReturns,
        private readonly SupplierInvoiceDocumentRenderer $supplierInvoices,
        private readonly SupplierCreditNoteDocumentRenderer $supplierCreditNotes,
        private readonly InventoryCountDocumentRenderer $inventoryCounts,
    ) {}

    /** @return array{bytes:string, filename:string, mime:string} */
    public function creditNote(CreditNote $note): array
    {
        if ($note->status !== 'issued') {
            throw ValidationException::withMessages(['credit_note' => 'Only an issued Credit Note has an official PDF.']);
        }

        return ['bytes' => $this->pdf->generate($this->creditNotes->html($note), $this->snapshotPaginationOptions($note->seller_snapshot ?? [], true)), 'filename' => $this->filename('Avoir', $note->credit_note_number), 'mime' => 'application/pdf'];
    }

    /**
     * PUR-04: an issued revision (frozen supplier data) or, without one, the order's current state.
     *
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function purchaseOrder(PurchaseOrder $purchaseOrder, ?PurchaseOrderRevision $revision = null): array
    {
        $html = $this->purchaseOrders->html($purchaseOrder, $revision);
        $number = $purchaseOrder->purchase_order_number.($revision ? '-R'.$revision->revision_number : '');

        return ['bytes' => $this->pdf->generate($html, $this->paginationOptions($purchaseOrder->organization, true)), 'filename' => $this->filename('Bon-de-commande', $number), 'mime' => 'application/pdf'];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function goodsReceipt(GoodsReceipt $receipt): array
    {
        $html = $this->goodsReceipts->html($receipt);

        return ['bytes' => $this->pdf->generate($html, $this->paginationOptions($receipt->organization, true)), 'filename' => $this->filename('Bon-de-reception', $receipt->receipt_number), 'mime' => 'application/pdf'];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function supplierReturn(SupplierReturn $return): array
    {
        $html = $this->supplierReturns->html($return);

        return ['bytes' => $this->pdf->generate($html, $this->paginationOptions($return->organization, true)), 'filename' => $this->filename('Bon-de-retour', $return->return_number), 'mime' => 'application/pdf'];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function supplierInvoice(SupplierInvoice $invoice): array
    {
        $html = $this->supplierInvoices->html($invoice);

        return ['bytes' => $this->pdf->generate($html, $this->paginationOptions($invoice->organization, true)), 'filename' => $this->filename('Fiche-facture-fournisseur', $invoice->internal_number), 'mime' => 'application/pdf'];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function supplierCreditNote(SupplierCreditNote $note): array
    {
        $html = $this->supplierCreditNotes->html($note);

        return ['bytes' => $this->pdf->generate($html, $this->paginationOptions($note->organization, true)), 'filename' => $this->filename('Fiche-avoir-fournisseur', $note->internal_number), 'mime' => 'application/pdf'];
    }

    /** INV-01: blank counting sheet (no quantity at all for a blind session). @return array{bytes:string, filename:string, mime:string} */
    public function inventoryCountSheet(InventoryCountSession $session): array
    {
        return $this->inventoryCountPdf($session, $this->inventoryCounts->sheetHtml($session), 'Feuille-comptage');
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function inventoryCountVarianceReport(InventoryCountSession $session, bool $costs): array
    {
        return $this->inventoryCountPdf($session, $this->inventoryCounts->varianceHtml($session, $costs), 'Ecarts-inventaire');
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function inventoryCountFinalReport(InventoryCountSession $session): array
    {
        return $this->inventoryCountPdf($session, $this->inventoryCounts->finalHtml($session), 'Rapport-inventaire');
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    private function inventoryCountPdf(InventoryCountSession $session, string $html, string $stem): array
    {
        $options = $this->paginationOptions($session->organization, true) + ['orientation' => 'landscape'];

        return ['bytes' => $this->pdf->generate($html, $options), 'filename' => $this->filename($stem, $session->session_number), 'mime' => 'application/pdf'];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function supplierConsultation(SupplierConsultation $consultation, ?Supplier $supplier = null): array
    {
        $html = $this->consultations->html($consultation, $supplier);

        return ['bytes' => $this->pdf->generate($html, $this->paginationOptions($consultation->organization, true)), 'filename' => $this->filename('Demande-de-prix', $consultation->consultation_number), 'mime' => 'application/pdf'];
    }

    /**
     * The optional Bon de sortie for an internal Transfer Request. Purely a
     * printable warehouse justificatif — no inventory or finance effect, no
     * status guard here (the controller only offers it from `preparing`
     * onward). Reprintable at any time.
     *
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function transferRequestBonDeSortie(TransferRequest $request): array
    {
        return [
            'bytes' => $this->pdf->generate($this->transferRequests->html($request)),
            'filename' => $this->filename('Bon-de-sortie', $request->request_number),
            'mime' => 'application/pdf',
        ];
    }

    /**
     * Render a Devis through the real Dompdf document pipeline.
     *
     * A draft renders too — as a genuine A4 BROUILLON PDF with no official
     * number and no issue metadata — so the "Aperçu PDF" preview and the issued
     * "Voir PDF" come out of the exact same rendering architecture. Callers that
     * must refuse a draft (public shared link, email delivery) guard it
     * themselves.
     *
     * @return array{bytes:string, filename:string, mime:string}
     */
    public function quotation(Quotation $quotation): array
    {
        return [
            'bytes' => $this->pdf->generate(
                $this->quotations->html($quotation),
                $quotation->status === QuotationStatus::Draft
                    ? $this->paginationOptions($quotation->organization, true)
                    : $this->snapshotPaginationOptions($quotation->seller_snapshot, true),
            ),
            'filename' => $this->filename('Devis', $quotation->quotation_number ?? 'brouillon'),
            'mime' => 'application/pdf',
        ];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function invoice(Invoice $invoice): array
    {
        // An issued Invoice has an official PDF; a superseded one keeps its own
        // (it stays a real historical document after a correction replaces it).
        if (! in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::Superseded], true)) {
            throw ValidationException::withMessages(['invoice' => 'Only an issued Invoice has an official PDF.']);
        }

        $number = $invoice->invoice_number;
        if ($invoice->version > 1 || $invoice->status === InvoiceStatus::Superseded) {
            $number .= '-V'.$invoice->version;
        }

        return ['bytes' => $this->pdf->generate($this->invoices->html($invoice), $this->snapshotPaginationOptions($invoice->seller_snapshot, true)), 'filename' => $this->filename('Facture', $number), 'mime' => 'application/pdf'];
    }

    /** @return array{bytes:string, filename:string, mime:string} */
    public function deliveryNote(DeliveryNote $note): array
    {
        if ($note->status !== DeliveryNoteStatus::Issued) {
            throw ValidationException::withMessages(['delivery_note' => 'Only an issued Delivery Note has an official PDF.']);
        }

        return ['bytes' => $this->pdf->generate($this->deliveryNotes->html($note), $this->snapshotPaginationOptions($note->seller_snapshot, false)), 'filename' => $this->filename('Bon-de-Livraison', $note->delivery_note_number), 'mime' => 'application/pdf'];
    }

    private function pageNumbersEnabled(Organization $organization, bool $default): bool
    {
        $profile = data_get($organization->settings, 'document_profile', []);
        $templateValue = data_get($profile, 'pdf_template.published.pagination.visible');
        if ($templateValue !== null) {
            return filter_var($templateValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        }

        if (! is_array($profile) || ! array_key_exists('show_pdf_pagination', $profile)) {
            return $default;
        }

        return filter_var($profile['show_pdf_pagination'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** @return array{pageNumbers:bool,pagination:array<string,mixed>} */
    private function paginationOptions(Organization $organization, bool $default): array
    {
        $profile = data_get($organization->settings, 'document_profile', []);
        $pagination = data_get($profile, 'pdf_template.published.pagination', []);

        return [
            'pageNumbers' => $this->pageNumbersEnabled($organization, $default),
            'pagination' => is_array($pagination) ? $pagination : [],
        ];
    }

    /**
     * Official PDFs must use issuance-time pagination, never the organization's
     * current Studio settings.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{pageNumbers:bool,pagination:array<string,mixed>}
     */
    private function snapshotPaginationOptions(array $snapshot, bool $default): array
    {
        $pagination = data_get($snapshot, 'pdf_style.pagination', []);
        $pageNumbers = data_get($snapshot, 'show_pdf_pagination');

        return [
            'pageNumbers' => $pageNumbers === null
                ? $default
                : (filter_var($pageNumbers, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default),
            'pagination' => is_array($pagination) ? $pagination : [],
        ];
    }

    private function filename(string $prefix, ?string $number): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $number) ?: 'document';

        return "{$prefix}-{$safe}.pdf";
    }
}
