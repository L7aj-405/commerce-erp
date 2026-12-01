<?php

namespace App\Services\Payments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\PaymentAllocation;
use App\Models\SalesOrder;

/** The invoice "Modalité de paiement" text derived from the canonical posted payments of an order. */
class OrderPaymentMethodSummary
{
    /**
     * A concise French rendering of the payment methods actually used on the Order's posted payments
     * (e.g. "ESPÈCES / TPE"). Display only: no Invoice-level payment exists.
     */
    public function for(SalesOrder $order): ?string
    {
        $methods = PaymentAllocation::query()
            ->where('organization_id', $order->organization_id)
            ->where('sales_order_id', $order->getKey())
            ->whereHas('payment', fn ($query) => $query->where('status', PaymentStatus::Posted->value))
            ->with('payment:id,method')
            ->get()
            ->pluck('payment.method')
            ->filter();

        $summary = PaymentMethod::summary($methods->all());

        return $summary === '' ? null : $summary;
    }

    /**
     * Whether a draft's text must be replaced after the posted methods changed from `$previous` to
     * `$current`: it is empty, it is the previous derived text, or it still names a method that no
     * longer applies. Other hand-written wording is the operator's and is kept.
     */
    public function isObsolete(?string $text, ?string $previous, ?string $current): bool
    {
        $text = mb_strtoupper(trim((string) $text));
        if ($text === '' || $text === mb_strtoupper((string) $previous)) {
            return true;
        }
        $names = fn (?string $summary, PaymentMethod $method) => str_contains((string) $summary, $method->documentLabel());
        foreach (PaymentMethod::cases() as $method) {
            if (! $names($previous, $method) || $names($current, $method)) {
                continue;
            }
            foreach ([$method->documentLabel(), $method->operationalLabel()] as $label) {
                if (str_contains($text, mb_strtoupper($label))) {
                    return true;
                }
            }
        }

        return false;
    }
}
