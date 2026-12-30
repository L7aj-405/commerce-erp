<?php

namespace App\Http\Controllers\Documents;

use App\Actions\Documents\CancelDeliveryNoteDraftAction;
use App\Actions\Documents\CreateFullDeliveryNoteFromSalesOrderAction;
use App\Actions\Documents\IssueDeliveryNoteAction;
use App\Actions\Documents\UpdateDeliveryNoteDraftAction;
use App\Enums\DeliveryNoteStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Documents\CreateDeliveryNoteRequest;
use App\Http\Requests\Documents\UpdateDeliveryNoteDraftRequest;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\ActiveTenantContext;
use App\Services\Documents\DeliveryQuantityLedger;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\InventoryQuantity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DeliveryNoteController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        $this->authorize('viewAny', [DeliveryNote::class, $organization, $store]);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(DeliveryNoteStatus::class)],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $notes = DeliveryNote::query()->where('organization_id', $organization->getKey())->where('store_id', $store->getKey())
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('delivery_note_number', 'like', "%{$search}%")
                ->orWhere('recipient_name', 'like', "%{$search}%")
                ->orWhere('recipient_company', 'like', "%{$search}%")
                ->orWhereHas('salesOrder', fn ($query) => $query->where('order_number', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['delivery_date'] ?? null, fn ($query, string $date) => $query->whereDate('delivery_date', $date))
            ->with(['store:id,name,code', 'salesOrder:id,order_number'])
            ->latest('delivery_date')->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('Documents/DeliveryNotes/Index', ['deliveryNotes' => $notes, 'filters' => $filters]);
    }

    public function store(CreateDeliveryNoteRequest $request, SalesOrder $order, CreateFullDeliveryNoteFromSalesOrderAction $action): RedirectResponse
    {
        $this->authorize('create', [DeliveryNote::class, $order]);
        $note = $action->execute($request->user(), $order, $request->validated());

        return redirect()->route('delivery-notes.show', $note);
    }

    public function show(Request $request, DeliveryNote $deliveryNote): Response
    {
        $this->authorize('view', $deliveryNote);
        $deliveryNote->load(['store:id,name,code', 'salesOrder:id,order_number', 'lines', 'issuedBy:id,name', 'cancelledBy:id,name']);

        return Inertia::render('Documents/DeliveryNotes/Show', [
            'deliveryNote' => $deliveryNote,
            'can' => [
                'updateDraft' => $request->user()->can('updateDraft', $deliveryNote),
                'issue' => $request->user()->can('issue', $deliveryNote),
                'backdate' => $request->user()->hasPermission($deliveryNote->organization_id, 'delivery_notes.backdate'),
                'email' => $request->user()->can('email', $deliveryNote),
                'configureMail' => $request->user()->hasPermission($deliveryNote->organization_id, 'settings.update'),
            ],
            'mailConfigured' => $deliveryNote->organization->mailSetting()->first()?->isUsable() ?? false,
            // CP-03: ordered / prepared / shipped / delivered / documented / remaining per order line, and the policy.
            'quantities' => app(DeliveryQuantityLedger::class)->rows($deliveryNote->salesOrder()->with('lines')->firstOrFail()),
            'partialPolicy' => app(CommercialPolicyResolver::class)->partialDeliveryNotesForOrder($deliveryNote->salesOrder()->firstOrFail()),
            'invoicing' => $this->invoicing($request, $deliveryNote),
        ]);
    }

    /**
     * UAT-FIX-01 T15/T16: entry points to the CP-04 partial / consolidated invoicing of this note (the existing routes and
     * actions decide; this only says whether to offer them): the customer's effective modes, whether the issued note still
     * has uninvoiced quantities, and whether the viewer may invoice the order.
     *
     * @return array{partial: bool, consolidated: bool, open: bool, delivered: ?string, invoiced: ?string, remaining: ?string, can_create: bool, order_id: int, customer_id: ?int}
     */
    private function invoicing(Request $request, DeliveryNote $deliveryNote): array
    {
        $order = $deliveryNote->salesOrder()->with('customer')->firstOrFail();
        $modes = app(CommercialPolicyResolver::class)->invoicingModes($deliveryNote->organization, $order->customer);
        $ledger = app(InvoicedQuantityLedger::class);
        // UAT-FIX-01: open while something is still invoiceable through this note, bounded by its order line.
        $figures = $ledger->deliveryNoteInvoiceable((int) $deliveryNote->organization_id, [(int) $deliveryNote->getKey()])[$deliveryNote->getKey()] ?? null;
        $open = $deliveryNote->status === DeliveryNoteStatus::Issued && $deliveryNote->sandbox_id === null && $figures !== null
            && InventoryQuantity::compare($figures['remaining'], '0') > 0;

        return ['partial' => $modes['partial'], 'consolidated' => $modes['consolidated'], 'open' => $open,
            'delivered' => $figures['delivered'] ?? null, 'invoiced' => $figures['invoiced'] ?? null, 'remaining' => $figures['remaining'] ?? null,
            'can_create' => $request->user()->can('create', [Invoice::class, $order]), 'order_id' => (int) $order->getKey(),
            'customer_id' => $order->customer_id === null ? null : (int) $order->customer_id];
    }

    public function update(UpdateDeliveryNoteDraftRequest $request, DeliveryNote $deliveryNote, UpdateDeliveryNoteDraftAction $action): RedirectResponse
    {
        $this->authorize('updateDraft', $deliveryNote);
        $action->execute($request->user(), $deliveryNote, $request->validated());

        return back();
    }

    public function issue(Request $request, DeliveryNote $deliveryNote, IssueDeliveryNoteAction $action): RedirectResponse
    {
        $this->authorize('issue', $deliveryNote);
        $action->execute($request->user(), $deliveryNote);

        return back();
    }

    public function cancel(Request $request, DeliveryNote $deliveryNote, CancelDeliveryNoteDraftAction $action): RedirectResponse
    {
        $this->authorize('updateDraft', $deliveryNote);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        $action->execute($request->user(), $deliveryNote, $data['reason'] ?? null);

        return back();
    }
}
