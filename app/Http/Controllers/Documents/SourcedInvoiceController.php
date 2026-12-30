<?php

namespace App\Http\Controllers\Documents;

use App\Actions\Documents\CreateSourcedInvoiceAction;
use App\Enums\DeliveryNoteStatus;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\ActiveTenantContext;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\InventoryQuantity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CP-04/05 HTTP entry points: partial invoices of one order (selected delivered quantities or issued delivery notes),
 * consolidated invoices of one customer (several issued delivery notes, several orders) and manual invoice-level
 * settlement. Every rule lives in the actions; this only authorizes, validates the shape and redirects.
 */
class SourcedInvoiceController extends Controller
{
    public function storeForOrder(Request $request, SalesOrder $order, CreateSourcedInvoiceAction $action): RedirectResponse
    {
        $this->authorize('create', [Invoice::class, $order]);
        $data = $request->validate([
            'mode' => ['required', 'in:quantities,delivery_notes'],
            'lines' => ['required_if:mode,quantities', 'array', 'max:500'], 'lines.*.sales_order_line_id' => ['required', 'integer'], 'lines.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'delivery_note_ids' => ['required_if:mode,delivery_notes', 'array', 'max:200'], 'delivery_note_ids.*' => ['integer'],
            'invoice_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        // Only this order's lines / notes: a consolidated invoice is created from the customer screen.
        if ($data['mode'] === 'quantities') {
            $ids = $order->lines()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $data['lines'] = collect($data['lines'])->filter(fn ($l) => in_array((int) $l['sales_order_line_id'], $ids, true) && InventoryQuantity::compare((string) ($l['quantity'] ?? '0'), InventoryQuantity::ZERO) > 0)->values()->all();
            unset($data['delivery_note_ids']);
        } else {
            $data['delivery_note_ids'] = $order->deliveryNotes()->whereIn('id', $data['delivery_note_ids'])->pluck('id')->all();
            unset($data['lines']);
        }
        $invoice = $action->execute($request->user(), $data);

        return redirect()->route('invoices.show', $invoice)->with('success', 'Facture partielle créée en brouillon.');
    }

    public function createConsolidated(Request $request, ActiveTenantContext $context, Customer $customer, CommercialPolicyResolver $policies): Response
    {
        $organization = $context->organizationOrFail();
        abort_unless((int) $customer->organization_id === (int) $organization->getKey(), 404);
        $this->authorize('view', $customer);
        abort_unless($request->user()->hasPermission($organization->getKey(), 'invoices.create'), 403);
        $notes = DB::table('delivery_notes as dn')->join('sales_orders as so', fn ($j) => $j->on('so.id', '=', 'dn.sales_order_id')->on('so.organization_id', '=', 'dn.organization_id'))
            ->where('dn.organization_id', $organization->getKey())->where('so.customer_id', $customer->getKey())->whereNull('dn.sandbox_id')
            ->where('dn.status', DeliveryNoteStatus::Issued->value)->orderBy('dn.delivery_date')->orderBy('dn.id')
            ->get(['dn.id', 'dn.delivery_note_number', 'dn.delivery_date', 'so.id as order_id', 'so.order_number', 'so.currency_code', 'so.store_id']);
        // UAT-FIX-01: a note is offered while something is still invoiceable through it, bounded by its order line (an
        // order invoiced by quantity, a return or a full invoice takes it away), with the figures the server will use.
        $invoiceable = app(InvoicedQuantityLedger::class)->deliveryNoteInvoiceable((int) $organization->getKey(), $notes->pluck('id')->all(), shared: false);
        $open = $notes->filter(fn ($n) => InventoryQuantity::compare($invoiceable[$n->id]['remaining'] ?? '0', '0') > 0)->values();
        // Each order's own invoicing condition at issuance (deposit, payment, delivery): the consolidated invoice is issued
        // only when every one of its orders meets it.
        $refusals = collect($policies->invoiceRefusalsForOrders(SalesOrder::query()->where('organization_id', $organization->getKey())
            ->whereIn('id', $open->pluck('order_id')->unique())->orderBy('id')->get(), issuing: true))->keyBy('order_id');

        return Inertia::render('Documents/ConsolidatedInvoice', [
            'customer' => $customer->only(['id', 'display_name']),
            'modes' => $policies->invoicingModes($organization, $customer),
            'notes' => $open->map(fn ($n) => [...(array) $n,
                'delivered' => $invoiceable[$n->id]['delivered'], 'invoiced' => $invoiceable[$n->id]['invoiced'],
                'unavailable' => $invoiceable[$n->id]['unavailable'], 'remaining' => $invoiceable[$n->id]['remaining'],
                'policy_refusal' => $refusals->get($n->order_id)['refusal'] ?? null,
                'policy_message' => $refusals->get($n->order_id)['message'] ?? null,
            ])->values(),
        ]);
    }

    public function storeConsolidated(Request $request, ActiveTenantContext $context, Customer $customer, CreateSourcedInvoiceAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        abort_unless((int) $customer->organization_id === (int) $organization->getKey(), 404);
        $this->authorize('view', $customer);
        $data = $request->validate(['delivery_note_ids' => ['required', 'array', 'min:1', 'max:200'], 'delivery_note_ids.*' => ['integer'],
            'invoice_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:2000']]);
        $data['delivery_note_ids'] = DB::table('delivery_notes as dn')->join('sales_orders as so', 'so.id', '=', 'dn.sales_order_id')
            ->where('dn.organization_id', $organization->getKey())->where('so.customer_id', $customer->getKey())->whereIn('dn.id', $data['delivery_note_ids'])->pluck('dn.id')->all();
        $invoice = $action->execute($request->user(), $data);

        return redirect()->route('invoices.show', $invoice)->with('success', 'Facture groupée créée en brouillon.');
    }

    public function assignSettlement(Request $request, Invoice $invoice, InvoiceSettlementLedger $ledger): RedirectResponse
    {
        $this->authorize('view', $invoice);
        $data = $request->validate(['payment_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'gt:0'], 'reason' => ['nullable', 'string', 'max:500']]);
        $payment = Payment::query()->where('organization_id', $invoice->organization_id)->findOrFail($data['payment_id']);
        $ledger->assign($request->user(), $payment, $invoice, (string) $data['amount'], $data['reason'] ?? null);

        return back()->with('success', 'Règlement affecté à la facture.');
    }
}
