<?php

namespace App\Services\Documents;

use App\Models\CustomerReturnLine;
use App\Models\SalesOrder;

/**
 * The ONE server-side rule deciding whether a normal full-order invoice may be drafted or issued (FC033-D01).
 *
 * A full invoice copies every order line at its original quantity. It is therefore invalid as soon as goods were
 * received back and no issued credit note covers them: the document would bill a sale that no longer exists. Draft and
 * cancelled returns have no effect. A return already covered by an issued credit note (return received after an earlier
 * invoice) stays compatible with a replacement version, because the credit note nets it.
 *
 * Temporary protection: invoicing only the remaining quantities belongs to the partial-invoicing phase (FC-03.5).
 * Issued invoices are never re-evaluated or modified.
 */
class InvoiceEligibility
{
    /** The translated refusal, or null when the returns of the order do not prevent a full invoice. */
    public function refusalReason(SalesOrder $order): ?string
    {
        return $this->hasUncreditedReceivedReturn($order) ? __('invoices.returned_goods') : null;
    }

    /**
     * Call inside the invoicing transaction, after the Sales Order row lock (which return reception also takes). The
     * read is locking so it sees the latest committed reception whatever the transaction snapshot.
     */
    private function hasUncreditedReceivedReturn(SalesOrder $order): bool
    {
        return CustomerReturnLine::query()
            ->where('organization_id', $order->organization_id)
            ->whereHas('customerReturn', fn ($query) => $query->where('sales_order_id', $order->getKey())->where('status', 'received'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('credit_note_lines')
                ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_lines.credit_note_id')
                ->whereColumn('credit_note_lines.customer_return_line_id', 'customer_return_lines.id')
                ->where('credit_notes.status', 'issued'))
            ->lockForUpdate()
            ->first(['id']) !== null;
    }
}
