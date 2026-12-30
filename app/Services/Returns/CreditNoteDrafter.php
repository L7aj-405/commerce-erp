<?php

namespace App\Services\Returns;

use App\Enums\InvoiceStatus;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Support\BusinessTime;
use App\Support\Decimal;

/**
 * Drafts the Credit Note for the returned lines that are on the order's issued invoice and have no credit note yet. Used
 * when a return is created and again when it is received (an invoice may have been issued in between). Idempotent: a
 * return line already on a non-cancelled credit note, or an invoice already credited by this return, is skipped.
 */
class CreditNoteDrafter
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FinanceClosedPeriodGuard $periods,
    ) {}

    /** Cancels provisional drafts that point at an invoice version which is no longer the issued one. */
    public function discardObsoleteDrafts(CustomerReturn $customerReturn, SalesOrder $order): void
    {
        CreditNote::query()->where('organization_id', $order->organization_id)->where('customer_return_id', $customerReturn->id)->where('status', 'draft')
            ->whereHas('invoice', fn ($query) => $query->where('status', '!=', InvoiceStatus::Issued->value))
            ->get()->each(function (CreditNote $note) {
                $note->status = 'cancelled';
                $note->save();
            });
    }

    /** @return int number of credit note drafts created. Call inside the caller's transaction. */
    public function draftMissing(User $actor, CustomerReturn $customerReturn, SalesOrder $order): int
    {
        $notes = CreditNote::query()->where('organization_id', $order->organization_id)->where('customer_return_id', $customerReturn->id);
        $creditedLines = CreditNoteLine::query()->where('organization_id', $order->organization_id)
            ->whereIn('credit_note_id', (clone $notes)->where('status', '!=', 'cancelled')->pluck('id'))->pluck('customer_return_line_id');
        // R01: units the effective invoice already excludes need no credit note.
        $effectiveId = Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->id)
            ->where('scope', Invoice::SCOPE_FULL)->where('status', InvoiceStatus::Issued->value)->value('id');
        $pending = $customerReturn->lines()->get()->whereNotIn('id', $creditedLines->all());
        // CP-06: lines attributed to a partial / consolidated invoice line are credited on THAT invoice (one note per invoice).
        $sourced = $pending->whereNotNull('invoice_line_id');
        $returnLines = $pending->whereNull('invoice_line_id')
            ->reject(fn ($line) => $effectiveId !== null && (int) $line->netted_invoice_id === (int) $effectiveId)->keyBy('sales_order_line_id');
        if ($returnLines->isEmpty() && $sourced->isEmpty()) {
            return 0;
        }
        $already = (clone $notes)->pluck('invoice_id')->map(fn ($id) => (int) $id)->all();
        $invoiceLines = InvoiceLine::query()->where('organization_id', $order->organization_id)->whereIn('sales_order_line_id', $returnLines->keys())
            ->whereHas('invoice', fn ($query) => $query->where('sales_order_id', $order->id)->where('scope', Invoice::SCOPE_FULL)->where('status', InvoiceStatus::Issued->value))
            ->with('invoice')->get()->groupBy('invoice_id')->toBase()->except($already)
            ->map(fn ($group) => $group->map(fn (InvoiceLine $il) => [$il, $returnLines[$il->sales_order_line_id]]));
        $sourcedLines = InvoiceLine::query()->where('organization_id', $order->organization_id)->whereIn('id', $sourced->pluck('invoice_line_id'))
            ->whereHas('invoice', fn ($query) => $query->where('status', InvoiceStatus::Issued->value))->with('invoice')->get()->keyBy('id');
        foreach ($sourced->groupBy(fn ($line) => (int) $sourcedLines->get($line->invoice_line_id)?->invoice_id) as $invoiceId => $group) {
            if ($invoiceId === 0 || in_array((int) $invoiceId, $already, true)) {
                continue;
            }
            $invoiceLines->put($invoiceId, $group->map(fn ($returnLine) => [$sourcedLines[$returnLine->invoice_line_id], $returnLine])->values());
        }

        foreach ($invoiceLines as $group) {
            $invoice = $group->first()[0]->invoice;
            // F-03: a credit note is dated today (business date); refuse a draft that could never be issued.
            $this->periods->assertOpen($order->organization, BusinessTime::today($order->organization), 'credit_note_date');
            $note = new CreditNote;
            $note->organization_id = $order->organization_id;
            $note->store_id = $order->store_id;
            $note->customer_return_id = $customerReturn->id;
            $note->invoice_id = $invoice->id;
            $note->sales_order_id = $order->id;
            $note->status = 'draft';
            $note->credit_note_date = BusinessTime::today($order->organization);
            $note->currency_code = $invoice->currency_code;
            $note->reason = $customerReturn->reason;
            $note->seller_snapshot = $invoice->seller_snapshot;
            $note->customer_snapshot = ['name' => $invoice->customer_name, 'company' => $invoice->customer_company, 'email' => $invoice->customer_email, 'phone' => $invoice->customer_phone, 'tax_identifier' => $invoice->customer_tax_identifier, 'billing_address' => $invoice->billing_address];
            foreach (['subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax'] as $field) {
                $note->{$field} = '0.0000';
            }
            $note->save();
            foreach ($group->values() as $position => [$invoiceLine, $source]) {
                $line = new CreditNoteLine;
                $line->organization_id = $order->organization_id;
                $line->credit_note_id = $note->id;
                $line->customer_return_line_id = $source->id;
                $line->position = $position + 1;
                $line->description = $source->product_name.($source->variant_name ? ' — '.$source->variant_name : '');
                foreach (['reference', 'unit_label', 'quantity', 'unit_price_excl_tax', 'unit_price_incl_tax', 'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_name', 'tax_rate', 'tax_amount', 'total_incl_tax'] as $field) {
                    $line->{$field} = $source->{$field};
                }
                $line->save();
                $note->subtotal_excl_tax = Decimal::add($note->subtotal_excl_tax, $line->subtotal_excl_tax);
                $note->discount_total = Decimal::add($note->discount_total, $line->discount_amount);
                $note->tax_total = Decimal::add($note->tax_total, $line->tax_amount);
                $note->total_incl_tax = Decimal::add($note->total_incl_tax, $line->total_incl_tax);
            }
            $note->save();
            $this->audit->record('credit_note.created', $actor, $order->organization, $order->store, $note, newValues: [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_version' => $invoice->version,
                'order_number' => $order->order_number,
                'return_number' => $customerReturn->return_number,
                'total_incl_tax' => $note->total_incl_tax,
            ]);
        }

        return $invoiceLines->count();
    }
}
