<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class DocumentTemplateRegistry
{
    public function currentInvoiceVersion(): string
    {
        return (string) config('documents.invoice_template_version', 'v1');
    }

    public function currentDeliveryNoteVersion(): string
    {
        return (string) config('documents.delivery_note_template_version', 'v1');
    }

    public function currentQuotationVersion(): string
    {
        return (string) config('documents.quotation_template_version', 'v1');
    }

    public function currentPurchaseOrderVersion(): string
    {
        return (string) config('documents.purchase_order_template_version', 'v1');
    }

    public function currentSupplierConsultationVersion(): string
    {
        return (string) config('documents.supplier_consultation_template_version', 'v1');
    }

    public function currentGoodsReceiptVersion(): string
    {
        return (string) config('documents.goods_receipt_template_version', 'v1');
    }

    public function goodsReceiptView(string $version): string
    {
        return $this->view('goods-receipt', $version);
    }

    public function currentSupplierReturnVersion(): string
    {
        return (string) config('documents.supplier_return_template_version', 'v1');
    }

    public function supplierReturnView(string $version): string
    {
        return $this->view('supplier-return', $version);
    }

    public function currentSupplierInvoiceVersion(): string
    {
        return (string) config('documents.supplier_invoice_template_version', 'v1');
    }

    public function supplierInvoiceView(string $version): string
    {
        return $this->view('supplier-invoice', $version);
    }

    public function currentSupplierCreditNoteVersion(): string
    {
        return (string) config('documents.supplier_credit_note_template_version', 'v1');
    }

    public function supplierCreditNoteView(string $version): string
    {
        return $this->view('supplier-credit-note', $version);
    }

    public function currentInventoryCountSheetVersion(): string
    {
        return (string) config('documents.inventory_count_sheet_template_version', 'v1');
    }

    public function inventoryCountSheetView(string $version): string
    {
        return $this->view('inventory-count-sheet', $version);
    }

    public function currentInventoryCountReportVersion(): string
    {
        return (string) config('documents.inventory_count_report_template_version', 'v1');
    }

    public function inventoryCountReportView(string $version): string
    {
        return $this->view('inventory-count-report', $version);
    }

    public function purchaseOrderView(string $version): string
    {
        return $this->view('purchase-order', $version);
    }

    public function supplierConsultationView(string $version): string
    {
        return $this->view('supplier-consultation', $version);
    }

    public function invoiceView(string $version): string
    {
        return $this->view('invoice', $version);
    }

    public function quotationView(string $version): string
    {
        return $this->view('quotation', $version);
    }

    public function deliveryNoteView(string $version): string
    {
        return $this->view('delivery-note', $version);
    }

    public function transferRequestView(string $version): string
    {
        return $this->view('transfer-request', $version);
    }

    private function view(string $document, string $version): string
    {
        if ($version !== 'v1') {
            throw ValidationException::withMessages(['template_version' => 'This document template version is not supported.']);
        }

        return "documents.{$document}.{$version}";
    }
}
