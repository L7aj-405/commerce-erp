<?php

namespace App\Actions\Documents;

use App\Actions\Documents\Concerns\AuthorizesDocumentAction;
use App\Enums\InvoiceStatus;
use App\Enums\SalesOrderDiscountType;
use App\Enums\SalesOrderStatus;
use App\Models\Invoice;
use App\Models\InvoiceFamily;
use App\Models\InvoiceLine;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\InvoiceCoverage;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Services\Documents\InvoiceEligibility;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentSnapshotVerifier;
use App\Services\DocumentTemplateRegistry;
use App\Services\Payments\OrderPaymentMethodSummary;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateFullInvoiceFromSalesOrderAction
{
    use AuthorizesDocumentAction;

    public function __construct(
        private readonly DocumentSnapshotVerifier $verifier,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentTemplateRegistry $templates,
        private readonly AuditLogger $audit,
        private readonly InvoiceEligibility $eligibility,
        private readonly InvoiceCoverage $coverage,
        private readonly OrderPaymentMethodSummary $paymentMethods,
        private readonly CommercialPolicyResolver $commercialPolicies,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(User $actor, SalesOrder $order, array $data = []): Invoice
    {
        $this->authorizeOrderDocument($actor, $order, 'invoices.create');
        // Default document date = the organization's business date (Africa/Casablanca for a Moroccan organization), not UTC.
        $invoiceDate = $data['invoice_date'] ?? BusinessTime::today($order->organization);
        $this->authorizeBusinessDate($actor, $order->organization, $invoiceDate, 'invoices.backdate');

        return DB::transaction(function () use ($actor, $order, $data, $invoiceDate) {
            $order = SalesOrder::query()
                ->where('organization_id', $order->organization_id)->where('store_id', $order->store_id)
                ->whereKey($order->getKey())->lockForUpdate()->with(['lines', 'customer', 'organization', 'store', 'createdBy:id,name', 'currentRevision', 'addenda'])->firstOrFail();
            // Test orders cannot be confirmed (stock/finance are not sandboxed):
            // a Test draft order is the source of its non-official Test invoice.
            $eligibleStatuses = $order->sandbox_id !== null ? [SalesOrderStatus::Draft, SalesOrderStatus::Confirmed] : [SalesOrderStatus::Confirmed];
            if (! in_array($order->status, $eligibleStatuses, true)) {
                throw ValidationException::withMessages(['order' => 'Only a confirmed Sales Order can be invoiced.']);
            }
            if ($order->lines->isEmpty()) {
                throw ValidationException::withMessages(['order' => 'A Sales Order must have lines before it can be invoiced.']);
            }
            $revision = $order->currentRevision;
            if ($revision && $revision->status !== 'completed') {
                throw ValidationException::withMessages(['order' => 'La correction commerciale doit être confirmée avant de créer la facture.']);
            }

            if (($refusal = $this->eligibility->refusalReason($order, lock: true)) !== null) {
                throw ValidationException::withMessages(['order' => $refusal]);
            }
            // CP-02: invoice timing (delivery reached). The payment requirement is checked at issuance only.
            if ($order->sandbox_id === null && ($refusal = $this->commercialPolicies->invoiceRefusal($order, issuing: false)) !== null) {
                throw ValidationException::withMessages(['order' => $refusal]);
            }

            // CP-04: an order invoiced by partial / consolidated invoices never also gets a full invoice (double billing).
            if (app(InvoicedQuantityLedger::class)->hasActiveSourcedInvoice($order)) {
                throw ValidationException::withMessages(['order' => 'Cette commande est facturée par factures partielles : poursuivez la facturation partielle.']);
            }
            $activeInvoices = Invoice::query()->where('organization_id', $order->organization_id)
                ->where('sales_order_id', $order->getKey())->where('scope', Invoice::SCOPE_FULL)
                ->whereIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value]);
            if ($revision) {
                if ((clone $activeInvoices)->where('sales_order_revision_id', $revision->getKey())->exists()
                    || (clone $activeInvoices)->where('status', InvoiceStatus::Draft->value)->exists()) {
                    throw ValidationException::withMessages(['order' => 'Cette version commerciale possède déjà une facture active.']);
                }
            } elseif ((clone $activeInvoices)->where('status', InvoiceStatus::Draft->value)->exists()) {
                throw ValidationException::withMessages(['order' => 'Cette commande possède déjà une facture brouillon active.']);
            }

            $latestIssued = Invoice::query()->where('organization_id', $order->organization_id)
                ->where('sales_order_id', $order->getKey())->where('scope', Invoice::SCOPE_FULL)
                ->where('status', InvoiceStatus::Issued->value)
                ->latest('version')->lockForUpdate()->with('lines:id,invoice_id,sales_order_line_id,quantity')->first();
            $previousInvoice = $revision ? $latestIssued : null;
            if (! $revision && $latestIssued) {
                if ($this->coverage->representsCurrentOrder($latestIssued, $order)) {
                    throw ValidationException::withMessages(['order' => 'Cette commande possède déjà une facture active à jour.']);
                }

                // A POS addendum expands the commercial snapshot without ever
                // changing the previously issued document. Continue its family.
                $previousInvoice = $latestIssued;
            }

            $latestAddendum = $order->addenda->sortByDesc('sequence')->first();

            if ($previousInvoice) {
                $family = InvoiceFamily::query()
                    ->where('organization_id', $order->organization_id)
                    ->whereKey($previousInvoice->invoice_family_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $version = ((int) $family->invoices()->max('version')) + 1;
            } else {
                $family = new InvoiceFamily;
                $family->organization_id = $order->organization_id;
                $family->canonical_invoice_number = null;
                $family->save();
                $version = 1;
            }

            $invoice = new Invoice;
            $invoice->organization_id = $order->organization_id;
            $invoice->invoice_family_id = $family->getKey();
            $invoice->store_id = $order->store_id;
            $invoice->sales_order_id = $order->getKey();
            $invoice->sales_order_revision_id = $revision?->getKey();
            $invoice->sales_order_addendum_id = $latestAddendum?->getKey();
            $invoice->corrected_invoice_id = $previousInvoice?->getKey();
            $invoice->correction_reason = $revision?->reason
                ?? ($previousInvoice && $latestAddendum ? 'Complément POS #'.$latestAddendum->sequence : null);
            $invoice->customer_id = $order->customer_id;
            $invoice->invoice_number = $previousInvoice?->invoice_number;
            $invoice->version = $version;
            $invoice->status = InvoiceStatus::Draft;
            $invoice->currency_code = $order->currency_code;
            $invoice->invoice_date = $invoiceDate;
            $invoice->customer_name = $order->customer_name;
            $invoice->customer_company = $order->customer_company;
            $invoice->customer_email = $order->customer_email;
            $invoice->customer_phone = $order->customer_phone;
            $invoice->customer_whatsapp_username = $order->customer_whatsapp_username;
            $invoice->customer_tax_identifier = $order->customer?->tax_identifier;
            $invoice->billing_address = $order->customer?->billing_address;
            $invoice->representative_name = $data['representative_name'] ?? $order->createdBy?->name;
            $invoice->payment_method_summary = $data['payment_method_summary'] ?? $this->paymentMethods->for($order);
            // R01: the invoice bills what the customer keeps; received returns it excludes are snapshotted on it.
            $netted = $this->coverage->returns($order, $latestIssued)['netted'];
            $retained = $this->coverage->retainedLines($order->lines, $netted);
            foreach ($this->coverage->retainedTotals($order, $netted) as $field => $value) {
                $invoice->{$field} = $value;
            }
            $invoice->netted_returns = $this->coverage->snapshot($netted);
            // Basket promotion: the immutable record of what the cart earned, limited to the lines this invoice bills.
            $cart = $order->cart_promotion_snapshot;
            if (is_array($cart) && Decimal::compare((string) $order->cart_promotion_amount, '0') > 0) {
                $allocation = $cart['allocation'] ?? null;
                $billed = (string) $order->cart_promotion_amount;
                if ($allocation !== null) {
                    // Only what the retained quantities of each line carry (a partly returned line keeps its share pro rata).
                    $billed = '0.0000';
                    foreach ($retained as $lineId => $values) {
                        $source = $order->lines->firstWhere('id', $lineId);
                        $share = (string) ($allocation[(string) $lineId] ?? '0');
                        if ($source && Decimal::compare((string) $source->quantity, '0') > 0) {
                            $billed = Decimal::add($billed, Decimal::divide(Decimal::multiply($share, $values['quantity']), (string) $source->quantity, 4));
                        }
                    }
                }
                $invoice->cart_promotion_id = $order->cart_promotion_id;
                $invoice->cart_promotion_name = $order->cart_promotion_name;
                $invoice->cart_promotion_amount = Decimal::normalize($billed);
                $invoice->cart_promotion_snapshot = $cart;
            }
            $invoice->notes = $data['notes'] ?? null;
            $invoice->seller_snapshot = $this->sellerProfile->snapshot($order->organization, $order->store);
            $invoice->template_version = $this->templates->currentInvoiceVersion();
            $invoice->save();

            foreach ($order->lines->filter(fn ($line) => isset($retained[(int) $line->getKey()])) as $source) {
                $values = $retained[(int) $source->getKey()];
                $line = new InvoiceLine;
                $line->organization_id = $order->organization_id;
                $line->invoice_id = $invoice->getKey();
                $line->sales_order_line_id = $source->getKey();
                $line->product_variant_id = $source->product_variant_id;
                $line->position = $source->position;
                $line->line_type = $source->line_type;
                $line->description = $source->product_name;
                foreach (['product_name', 'variant_name', 'sku', 'reference', 'unit_label', 'quantity', 'unit_price_excl_tax', 'unit_price_incl_tax', 'discount_type', 'discount_value', 'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_name', 'tax_rate', 'tax_amount', 'total_incl_tax'] as $field) {
                    $line->{$field} = $source->{$field};
                }
                foreach ($values as $field => $value) {
                    $line->{$field} = $value;
                }
                // A fixed line discount is an amount: the invoice states the retained part of it.
                if ($source->discount_type === SalesOrderDiscountType::Fixed) {
                    $line->discount_value = $values['discount_amount'];
                }
                // The promotion trail travels with the line, verbatim and immutable. The promotional part of
                // the discount follows the retained share (a netted return keeps its proportion).
                $line->promotion_id = $source->promotion_id;
                $line->promotion_name = $source->promotion_name;
                $line->promotion_snapshot = $source->promotion_snapshot;
                $line->is_bonus = (bool) $source->is_bonus;
                $sourceDiscount = Decimal::normalize((string) $source->discount_amount);
                $line->promotion_discount_amount = Decimal::compare($sourceDiscount, '0.0000') > 0
                    ? Decimal::divide(Decimal::multiply(Decimal::normalize((string) $source->promotion_discount_amount), Decimal::normalize((string) $values['discount_amount'])), $sourceDiscount, 4)
                    : '0.0000';
                $line->save();
            }

            $this->verifier->verifyInvoice($invoice);
            $this->audit->record('invoice.draft_created', $actor, $order->organization, $order->store, $invoice, newValues: [
                'sales_order_number' => $order->order_number, 'invoice_date' => $invoiceDate,
                'sales_order_revision_id' => $revision?->getKey(),
                'sales_order_addendum_id' => $latestAddendum?->getKey(),
                'replaces_invoice_number' => $previousInvoice?->invoice_number,
                'invoice_version' => $version,
                'status' => InvoiceStatus::Draft->value, 'total_incl_tax' => $invoice->total_incl_tax,
            ]);

            return $invoice->load(['lines', 'salesOrder']);
        });
    }
}
