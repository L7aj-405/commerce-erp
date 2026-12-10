<?php

namespace App\Services\Documents;

use App\Models\SalesOrder;

/**
 * The ONE server-side rule deciding whether a full invoice may be drafted or issued after returns (FC033-D01 / R01).
 *
 * An invoice bills what the customer keeps (InvoiceCoverage). It is refused only when:
 *   - returned units billed on the effective invoice still await their credit note: replacing that invoice would count
 *     the return twice; financial processing comes first;
 *   - every line was returned: there is nothing to invoice (balances and refunds owed stay visible).
 *
 * Draft and cancelled returns have no effect. Issued invoices are never re-evaluated or modified. Choosing which
 * quantities to invoice is not supported (FC-03.5).
 */
class InvoiceEligibility
{
    public function __construct(private readonly InvoiceCoverage $coverage) {}

    /**
     * The translated refusal, or null. Call inside the invoicing transaction after the Sales Order row lock (which return
     * reception also takes) with `$lock`, so the latest committed reception is read.
     */
    public function refusalReason(SalesOrder $order, bool $lock = false): ?string
    {
        // An open exchange will change what the customer keeps (return, then replacement): a draft made or issued now would
        // be stale. The invoice is drafted once the replacement is handed over (or the exchange is cancelled).
        if ($order->customerExchanges()->whereIn('status', ['awaiting_return_receipt', 'awaiting_replacement'])->exists()) {
            return __('invoices.exchange_in_progress');
        }
        $returns = $this->coverage->returns($order, lock: $lock);
        if ($returns['awaiting']->isNotEmpty()) {
            return __('invoices.return_awaiting_credit');
        }
        if ($returns['netted']->isEmpty()) {
            return null;
        }

        return $this->coverage->retainedLines($order->lines()->get(), $returns['netted']) === [] ? __('invoices.nothing_to_invoice') : null;
    }
}
