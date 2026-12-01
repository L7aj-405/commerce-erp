<?php

namespace App\Services\Payments;

use App\Enums\InvoiceStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Models\Invoice;
use App\Models\PaymentCorrection;

/**
 * An issued invoice whose printed payment method predates a recorded payment correction. The
 * document is never rewritten: this only says that it needs a review, and which path exists.
 */
class IssuedInvoicePaymentReview
{
    public function __construct(private readonly OrderPaymentMethodSummary $summaries) {}

    /** @return array{recorded: ?string, current: ?string, can_correct_order: bool}|null */
    public function for(Invoice $invoice): ?array
    {
        if ($invoice->status !== InvoiceStatus::Issued || $invoice->sandbox_id !== null) {
            return null;
        }
        $order = $invoice->salesOrder()->firstOrFail();
        $current = $this->summaries->for($order);
        if ($invoice->payment_method_summary === $current) {
            return null;
        }
        $flagged = PaymentCorrection::query()->where('organization_id', $invoice->organization_id)
            ->where('created_at', '>=', $invoice->issued_at)
            ->whereIn('replacement_payment_id', $order->paymentAllocations()->select('payment_id'))
            ->get(['id', 'document_effects'])
            ->contains(fn (PaymentCorrection $correction) => in_array($invoice->getKey(), $correction->document_effects['issued_to_review'] ?? [], true));
        // A later correction in the same chain replaces the flagged payment: look at every correction of the order.
        $flagged = $flagged || PaymentCorrection::query()->where('organization_id', $invoice->organization_id)
            ->whereIn('original_payment_id', $order->paymentAllocations()->select('payment_id'))
            ->get(['id', 'document_effects'])
            ->contains(fn (PaymentCorrection $correction) => in_array($invoice->getKey(), $correction->document_effects['issued_to_review'] ?? [], true));

        return $flagged ? [
            'recorded' => $invoice->payment_method_summary,
            'current' => $current,
            'can_correct_order' => $order->fulfillment_status === SalesOrderFulfillmentStatus::Unfulfilled,
        ] : null;
    }
}
