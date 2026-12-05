<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which official documents belong to a month's accounting package (read-only; never creates or changes a document).
 *
 *   scope "issued"      — issued (current, effective) invoices / credit notes whose DOCUMENT date is in the month;
 *   scope "referenced"  — OLDER or later issued documents that the month's money movements point to (an advance paid in
 *                         November against an order invoiced in December, a December refund of a November invoice's credit note…).
 *
 * A document appears once, in the strongest scope ("issued" wins). A month with only advances, only refunds or no
 * invoice at all simply yields empty collections — nothing is ever fabricated.
 */
class FinanceAccountingDocumentSelector
{
    public function __construct(private readonly FinanceInvoiceReadModel $invoices) {}

    /**
     * @return array{invoices: Collection<int, Invoice>, creditNotes: Collection<int, CreditNote>, scopes: array<string, string>}
     *                                                                                                                            scopes keyed "invoice:{id}" / "credit_note:{id}" => issued|referenced
     */
    public function select(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $org = $organization->getKey();
        $from = $period->start->toDateString();
        $to = $period->end->toDateString();

        $issuedInvoices = $this->invoices->issuedInMonth($organization, $period, $store);

        $orderIds = DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->where('p.organization_id', $org)->where('p.status', 'posted')
            ->when($store, fn ($q) => $q->where('p.store_id', $store->getKey()))
            ->whereDate('p.payment_date', '>=', $from)->whereDate('p.payment_date', '<=', $to)
            ->distinct()->pluck('a.sales_order_id');
        $refunds = DB::table('payment_refunds')->where('organization_id', $org)->where('status', 'posted')
            ->when($store, fn ($q) => $q->where('store_id', $store->getKey()))
            ->whereDate('refund_date', '>=', $from)->whereDate('refund_date', '<=', $to)
            ->get(['sales_order_id', 'customer_return_id']);
        $orderIds = $orderIds->merge($refunds->pluck('sales_order_id'))->unique()->values()->all();

        $referencedInvoices = $orderIds === [] ? collect() : Invoice::query()
            ->where('organization_id', $org)
            ->when($store, fn ($q) => $q->where('store_id', $store->getKey()))
            ->where('status', InvoiceStatus::Issued->value)
            ->whereIn('sales_order_id', $orderIds)
            ->whereNotIn('id', $issuedInvoices->pluck('id'))
            ->orderBy('invoice_date')->orderBy('id')->get();

        $creditQuery = fn () => CreditNote::query()->where('organization_id', $org)
            ->when($store, fn ($q) => $q->where('store_id', $store->getKey()))
            ->where('status', 'issued')->with('invoice:id,invoice_number,version,sales_order_id');
        $issuedCredits = $creditQuery()->whereDate('credit_note_date', '>=', $from)->whereDate('credit_note_date', '<=', $to)
            ->orderBy('credit_note_date')->orderBy('id')->get();
        $returnIds = $refunds->pluck('customer_return_id')->filter()->unique()->values()->all();
        $referencedCredits = $returnIds === [] ? collect() : $creditQuery()->whereIn('customer_return_id', $returnIds)
            ->whereNotIn('id', $issuedCredits->pluck('id'))->orderBy('credit_note_date')->orderBy('id')->get();

        $scopes = [];
        foreach ($issuedInvoices as $invoice) {
            $scopes['invoice:'.$invoice->id] = 'issued';
        }
        foreach ($referencedInvoices as $invoice) {
            $scopes['invoice:'.$invoice->id] = 'referenced';
        }
        foreach ($issuedCredits as $note) {
            $scopes['credit_note:'.$note->id] = 'issued';
        }
        foreach ($referencedCredits as $note) {
            $scopes['credit_note:'.$note->id] = 'referenced';
        }

        return [
            'invoices' => $issuedInvoices->concat($referencedInvoices)->values(),
            'creditNotes' => $issuedCredits->concat($referencedCredits)->values(),
            'scopes' => $scopes,
        ];
    }
}
