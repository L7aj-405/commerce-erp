<?php

namespace App\Http\Controllers\Sales;

use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\ReassignSalesOrderSalespersonAction;
use App\Actions\Sales\StartSalesOrderCorrectionAction;
use App\Actions\Sales\UpdateSalesOrderAction;
use App\Enums\CatalogStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderLineType;
use App\Enums\SalesOrderPaymentStatus;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\SalesOrderRules;
use App\Models\Customer;
use App\Models\CustomerExchange;
use App\Models\DeliveryNote;
use App\Models\FinancialAccount;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\Documents\DeliveryQuantityLedger;
use App\Services\Documents\InvoiceCoverage;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Services\Documents\InvoiceEligibility;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\Fulfillment\FulfillmentQuery;
use App\Services\Fulfillment\SplitShipmentLedger;
use App\Services\Policies\CommercialPolicyResolver;
use App\Services\Pos\PosDraftLifecycle;
use App\Services\Pos\PosOrderCompletionEligibility;
use App\Services\PosStockAllocator;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use App\Services\Procurement\SupplierCatalogQuery;
use App\Services\ProductPriceResolver;
use App\Services\ReturnPolicyService;
use App\Services\Returns\ExchangeEligibility;
use App\Services\Returns\OrderReturnVisibility;
use App\Services\Returns\ReturnableQuantities;
use App\Services\Sales\CustomerAssignmentSummary;
use App\Services\SalesMarginReportService;
use App\Services\SalesOrderPaymentCalculator;
use App\Services\SalespersonEligibilityService;
use App\Support\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SalesOrderController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        $this->authorize('viewAny', [SalesOrder::class, $organization, $store]);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(SalesOrderStatus::class)],
            'fulfillment_status' => ['nullable', Rule::enum(SalesOrderFulfillmentStatus::class)],
            'payment_status' => ['nullable', Rule::enum(SalesOrderPaymentStatus::class)],
            'sale_date' => ['nullable', 'date'],
            'attention' => ['nullable', 'boolean'],
        ]);
        $lifecycle = app(PosDraftLifecycle::class);

        $scope = fn () => SalesOrder::query()
            ->where('organization_id', $organization->getKey())
            ->where('store_id', $store->getKey())
            ->withoutEmptyPosDrafts();

        $orders = $scope()
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('order_number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('customer_company', 'like', "%{$search}%")
                ->orWhere('customer_phone', 'like', "%{$search}%")))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['fulfillment_status'] ?? null, fn ($query, string $value) => $query->where('fulfillment_status', $value))
            ->when($filters['payment_status'] ?? null, fn ($query, string $value) => $query->where('payment_status', $value))
            ->when($filters['sale_date'] ?? null, fn ($query, string $date) => $query->whereDate('sale_date', $date))
            ->when($request->boolean('attention'), fn ($query) => $this->posAttentionScope($query, $lifecycle))
            ->with([
                'store:id,name,code',
                'lines:id,sales_order_id,product_variant_id,quantity',
                'customerReturns' => fn ($query) => $query->where('status', 'received')
                    ->select('id', 'sales_order_id', 'status', 'total_incl_tax')
                    ->with('lines:id,customer_return_id,sales_order_line_id,quantity'),
            ])
            ->withExists(['invoices as has_active_invoice' => fn ($query) => $query
                ->whereIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])])
            ->latest('ordered_at')
            ->paginate(20)
            ->withQueryString()
            ->through(function (SalesOrder $order) use ($lifecycle) {
                $order->setAttribute('pos_attention', $this->posDraftState($order, $order->lines->count(), $lifecycle)['attention'] ?? false);
                $returnSummary = $this->returnSummary($order, $order->customerReturns);
                $order->setAttribute('returned_total', $returnSummary['returns']);
                $order->setAttribute('net_total', $returnSummary['net']);
                $order->setAttribute('return_state', $returnSummary['state']);
                $order->unsetRelation('lines');
                $order->unsetRelation('customerReturns');

                return $order;
            });

        return Inertia::render('Sales/Orders/Index', [
            'orders' => $orders,
            'filters' => [...$filters, 'attention' => $request->boolean('attention') ? '1' : null],
            'summary' => [
                'total' => $scope()->count(),
                'a_preparer' => $scope()
                    ->where('status', SalesOrderStatus::Confirmed->value)
                    ->where('fulfillment_status', SalesOrderFulfillmentStatus::Unfulfilled->value)->count(),
                'partiellement_payees' => $scope()->where('payment_status', SalesOrderPaymentStatus::PartiallyPaid->value)->count(),
                'payees' => $scope()->where('payment_status', SalesOrderPaymentStatus::Paid->value)->count(),
                'brouillons' => $scope()->where('status', SalesOrderStatus::Draft->value)->count(),
                'annulees' => $scope()->where('status', SalesOrderStatus::Cancelled->value)->count(),
                'pos_inactifs' => $this->posAttentionScope($scope(), $lifecycle)->count(),
            ],
        ]);
    }

    /** POS drafts WITH products idle past the inactivity window (never auto-deleted: only flagged). */
    private function posAttentionScope($query, PosDraftLifecycle $lifecycle)
    {
        return $query->posOpenDrafts()->whereHas('lines')
            ->whereRaw('COALESCE(pos_last_activity_at, updated_at, created_at) < ?', [$lifecycle->inactivityCutoff()]);
    }

    /**
     * POS-specific state for the list badge and the detail banner; null for every other order.
     *
     * @return array{attention: bool, inactive_hours: int|null, last_activity_at: string|null, lines: int, can_delete: bool}|null
     */
    private function posDraftState(SalesOrder $order, int $lineCount, PosDraftLifecycle $lifecycle): ?array
    {
        if ($order->source !== SalesOrderSource::Pos) {
            return null;
        }
        $last = $lifecycle->lastActivityAt($order);
        $attention = $lifecycle->needsAttention($order, $lineCount);

        return [
            'attention' => $attention,
            'inactive_hours' => $attention && $last ? (int) $last->diffInHours(now()) : null,
            'last_activity_at' => $last?->toIso8601String(),
            'lines' => $lineCount,
            'can_delete' => request()->user()?->can('deleteCancelledPosDraft', $order) ?? false,
        ];
    }

    public function store(Request $request, ActiveTenantContext $context, CreateSalesOrderAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        $this->authorize('create', [SalesOrder::class, $organization, $store]);
        $order = $action->execute($request->user(), $organization, $store, $request->validate($this->headerRules($organization->getKey())));

        return redirect()->route('sales.orders.edit', $order);
    }

    /**
     * The same proof CreatePurchaseOrderFromProcurementRequirementsAction asks of the
     * POST: procurement.manage, the order's store active and the user a member of it.
     *
     * @return 'missing_permission'|'not_store_member'|null
     */
    private function purchaseOrderBlockedReason(SalesOrder $order): ?string
    {
        $user = request()->user();
        if (! $user->hasPermission($order->organization_id, 'procurement.manage')) {
            return 'missing_permission';
        }

        return (int) $user->active_store_id === (int) $order->store_id
            && $user->storeMemberships()->where('store_id', $order->store_id)->exists() ? null : 'not_store_member';
    }

    /**
     * Supplier catalog price and last actual PO price per line still to order,
     * keyed by sales order line id; empty without purchase-price visibility.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function procurementPriceHints(SalesOrder $order, array $lines): array
    {
        if (! SupplierCatalogQuery::canViewPrices(request()->user(), (int) $order->organization_id)) {
            return [];
        }
        $pending = array_values(array_filter($lines, fn (array $line) => $line['state'] === SalesOrderProcurementPlanner::REQUIRED
            && $line['supplier'] !== null && $line['product_variant_id'] !== null));
        $hints = app(SupplierCatalogQuery::class)->priceHints((int) $order->organization_id, array_map(fn (array $line) => [
            'supplier_id' => (int) $line['supplier']['id'], 'product_variant_id' => (int) $line['product_variant_id'],
        ], $pending));

        $result = [];
        foreach ($pending as $line) {
            $hint = $hints[$line['supplier']['id'].':'.$line['product_variant_id']] ?? null;
            if ($hint !== null && ($hint['catalog_price'] !== null || $hint['last_purchase_price'] !== null)) {
                $result[(int) $line['line_id']] = $hint;
            }
        }

        return $result;
    }

    public function show(SalesOrder $order, SalesOrderPaymentCalculator $payments, PosStockAllocator $stock, ReturnPolicyService $returnPolicies, PosOrderCompletionEligibility $completionEligibility, SalesMarginReportService $margins, SalespersonEligibilityService $salespersons, SalesOrderProcurementPlanner $procurementPlanner): Response
    {
        $this->authorize('view', $order);
        $order = $this->loadOrder($order);
        $canViewMargin = request()->user()->hasPermission($order->organization_id, 'product_cost.view');
        $canReassignSalesperson = request()->user()->hasPermission($order->organization_id, 'sales_orders.reassign_salesperson');
        if (! $canViewMargin) {
            $order->lines->each->makeHidden([
                'purchase_price_snapshot',
                'cost_total_snapshot',
                'margin_amount_snapshot',
                'margin_rate_snapshot',
                'cost_status',
            ]);
        }

        $canRecordPayment = request()->user()->can('create', [Payment::class, $order]);
        $invoices = $order->invoices()->latest('id')->get([
            'id',
            'sales_order_revision_id',
            'sales_order_addendum_id',
            'invoice_number',
            'version',
            'invoice_date',
            'status',
            'total_incl_tax',
            'scope',
        ]);
        // CP-04: partial / consolidated invoices whose PRIMARY order is another one still bill this order.
        $sourcedElsewhere = Invoice::query()->where('organization_id', $order->organization_id)->where('scope', '!=', Invoice::SCOPE_FULL)
            ->where('sales_order_id', '!=', $order->getKey())
            ->whereIn('id', DB::table('invoice_line_sources')->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())->select('invoice_id'))
            ->latest('id')->get(['id', 'sales_order_revision_id', 'sales_order_addendum_id', 'invoice_number', 'version', 'invoice_date', 'status', 'total_incl_tax', 'scope']);
        $invoices = $invoices->concat($sourcedElsewhere)->values();
        $currentRevision = $order->currentRevision;
        $activeCorrection = $order->hasActiveCorrection() ? [
            'id' => $currentRevision->id,
            'revision_number' => $currentRevision->revision_number,
            'reason' => $currentRevision->reason,
        ] : null;
        $pendingReplacementInvoice = $currentRevision?->status === 'completed'
            && ! $invoices->contains(fn (Invoice $invoice) => $invoice->sales_order_revision_id === $currentRevision->id
                && $invoice->status !== InvoiceStatus::Cancelled);
        $latestIssuedInvoice = $order->invoices()->where('scope', Invoice::SCOPE_FULL)
            ->where('status', InvoiceStatus::Issued->value)
            ->latest('version')
            ->with('lines:id,invoice_id,sales_order_line_id,quantity')
            ->first();
        $invoiceStaleAfterCompletion = $latestIssuedInvoice !== null
            && ! app(InvoiceCoverage::class)->representsCurrentOrder($latestIssuedInvoice, $order);
        $pendingReplacementInvoice = $pendingReplacementInvoice || ($invoiceStaleAfterCompletion
            && ! $invoices->contains(fn (Invoice $invoice) => $invoice->status === InvoiceStatus::Draft));
        $returns = $order->customerReturns()->with(['lines', 'creditNotes:id,customer_return_id,credit_note_number,status,total_incl_tax', 'refunds:id,customer_return_id,status,amount'])->latest('id')->get();
        $receivedReturns = $returns->where('status', 'received');
        $returnSummary = $this->returnSummary($order, $receivedReturns);
        // FC-03.3: per-line return visibility; money figures only for viewers allowed to see payments.
        $canViewFinancials = request()->user()->hasPermission($order->organization_id, 'payments.view');
        $returnVisibility = app(OrderReturnVisibility::class);
        $lineReturns = $returnVisibility->lines($order, $returns, $canViewFinancials);
        $completion = $completionEligibility->evaluate(request()->user(), $order);
        $returnState = in_array($order->fulfillment_status, [SalesOrderFulfillmentStatus::Fulfilled, SalesOrderFulfillmentStatus::PartiallyFulfilled], true)
            ? app(ReturnableQuantities::class)->for($order)['state']
            : null;
        // Nothing delivered yet on a partly shipped order: no return notice at all.
        if ($order->fulfillment_status === SalesOrderFulfillmentStatus::PartiallyFulfilled && $returnState === ReturnableQuantities::NOTHING_RETURNABLE) {
            $returnState = null;
        }

        // Real handed-over quantity per line (BUG-05): a counter-fulfilled order has delivered its lines; otherwise the
        // fulfillment engine's shipped figure (handed-over POS addenda included), never "confirmed" or "reserved".
        $lineState = app(FulfillmentEngine::class)->lineState($order);
        foreach ($order->lines as $orderLine) {
            $orderLine->setAttribute(
                'handed_over_quantity',
                $order->fulfillment_status === SalesOrderFulfillmentStatus::Fulfilled
                    ? Decimal::normalize((string) $orderLine->quantity)
                    : Decimal::normalize((string) ($lineState[(int) $orderLine->id]['shipped'] ?? '0')),
            );
        }
        $this->attachAllocationSummaries($order);

        // Why "Exchange" is unavailable although the order was delivered (shown instead of silently hiding the action).
        $exchangeBlockedReason = $order->fulfillment_status === SalesOrderFulfillmentStatus::Fulfilled
            && request()->user()->hasPermission($order->organization_id, 'sales_exchanges.create')
            ? (app(ExchangeEligibility::class)->refusalReason($order)
                ?? ($returnState !== ReturnableQuantities::AVAILABLE ? __('returns.nothing_returnable_for_exchange') : null))
            : null;
        $fulfillmentPayload = request()->user()->hasPermission($order->organization_id, 'fulfillment.view')
            && ($order->status === SalesOrderStatus::Confirmed || $order->fulfillments()->exists())
            ? app(FulfillmentQuery::class)->forOrder($order, request()->user())
            : null;
        if ($fulfillmentPayload !== null) {
            // Historical shipments stay untouched; the returned/retained split is per line, never per shipment.
            $fulfillmentPayload['lines'] = collect($fulfillmentPayload['lines'])->map(fn (array $row) => [
                ...$row,
                'returned' => $lineReturns[$row['line_id']]['returned'] ?? '0.0000',
                'pending_return' => $lineReturns[$row['line_id']]['pending_return'] ?? '0.0000',
                'retained' => $lineReturns[$row['line_id']]['retained'] ?? $row['delivered'],
                'return_status' => $lineReturns[$row['line_id']]['status'] ?? OrderReturnVisibility::NONE,
            ])->all();
        }

        return Inertia::render('Sales/Orders/Show', [
            'lineReturns' => $lineReturns,
            'exchangeBlockedReason' => $exchangeBlockedReason,
            'exchangeDetails' => $returnVisibility->exchanges(
                $order,
                $canViewFinancials && request()->user()->hasPermission($order->organization_id, 'sales_exchanges.view'),
                request()->user()->hasPermission($order->organization_id, 'sales_returns.view'),
                request()->user()->hasPermission($order->organization_id, 'credit_notes.view'),
            ),
            'financialRecap' => $canViewFinancials && $returns->isNotEmpty() ? $returnVisibility->financialRecap($order, $returns) : null,
            'customerAssignment' => app(CustomerAssignmentSummary::class)->for(request()->user(), $order),
            'order' => $order,
            'posDraft' => $this->posDraftState($order, $order->lines()->count(), app(PosDraftLifecycle::class)),
            'paymentSummary' => $payments->summary($order),
            'payments' => $order->paymentAllocations()
                ->with(['payment.financialAccount:id,name,code,type', 'payment.receivedBy:id,name'])
                ->latest('id')
                ->get()
                ->map(fn ($allocation) => [
                    ...$allocation->payment->only(['id', 'payment_number', 'method', 'status', 'amount', 'currency_code', 'payment_date', 'reference']),
                    'allocated_amount' => $allocation->amount,
                    'financial_account' => $allocation->payment->financialAccount,
                    'received_by' => $allocation->payment->receivedBy,
                ]),
            'refunds' => $order->paymentRefunds()
                ->with(['payment:id,payment_number', 'financialAccount:id,name,code,type', 'refundedBy:id,name'])
                ->latest('id')
                ->get()
                ->map(fn ($refund) => [
                    ...$refund->only(['id', 'refund_number', 'method', 'status', 'amount', 'currency_code', 'refund_date', 'reason']),
                    'original_payment' => $refund->payment,
                    'financial_account' => $refund->financialAccount,
                    'refunded_by' => $refund->refundedBy,
                ]),
            'financialAccounts' => $canRecordPayment
                ? FinancialAccount::query()
                    ->where('organization_id', $order->organization_id)
                    ->where('status', 'active')
                    ->where('currency_code', $order->currency_code)
                    ->orderBy('name')
                    ->get(['id', 'name', 'code', 'type', 'currency_code', 'accepted_methods'])
                : [],
            'documents' => [
                'invoices' => $invoices,
                'deliveryNotes' => $order->deliveryNotes()->latest('id')->get(['id', 'delivery_note_number', 'delivery_date', 'status', 'scope']),
                // CP-03: per-line documented / remaining quantities and whether partial notes are allowed.
                'deliveryQuantities' => app(DeliveryQuantityLedger::class)->rows($order),
                'partialDeliveryNotes' => app(CommercialPolicyResolver::class)->partialDeliveryNotesForOrder($order)['allowed'],
                // CP-04: delivered / invoiced / available per line, policy, and issued notes still to invoice.
                'invoiceQuantities' => array_values(app(InvoicedQuantityLedger::class)->rows($order)),
                'invoicingModes' => app(CommercialPolicyResolver::class)->invoicingModes($order->organization, $order->customer),
                'hasFullInvoice' => app(InvoicedQuantityLedger::class)->hasActiveFullInvoice($order),
                // UAT-FIX-01: per issued note, delivered / invoiced through it / still invoiceable (bounded by the order line).
                'deliveryNoteInvoicing' => app(InvoicedQuantityLedger::class)->deliveryNoteInvoiceable((int) $order->organization_id,
                    $order->deliveryNotes()->where('status', 'issued')->whereNull('sandbox_id')->pluck('id')->map(fn ($id) => (int) $id)->all(), shared: false),
            ],
            'activeCorrection' => $activeCorrection,
            'pendingReplacementInvoice' => $pendingReplacementInvoice,
            // FC033-D01: why a full invoice cannot be created for this order (same rule as the invoicing actions).
            // UAT-FIX-02 T09: plus the invoice-timing policy CreateFullInvoiceFromSalesOrderAction enforces (e.g. after complete
            // delivery); without it the button was offered and the refusal came back as an error the page never showed.
            // UAT-FIX-03 FIX-08: plus the timing refusal as data (worded in the user's language by the page), and what
            // refuses a partial invoice (CreateSourcedInvoiceAction: open exchange, then timing), so it is not offered blindly.
            ...$this->invoiceBlockers($order),
            // UAT-FIX-01 T05-T07: the customer's effective invoicing condition and whether ISSUING would be accepted now, from the
            // resolver IssueInvoiceAction enforces (drafting is never payment-gated). The page never derives it from the balance.
            'invoicePolicy' => $order->status === SalesOrderStatus::Confirmed && $order->sandbox_id === null ? (function () use ($order) {
                $resolver = app(CommercialPolicyResolver::class);
                $policy = $resolver->invoicingForOrder($order);

                $refusal = $resolver->invoiceRefusalDetail($order, issuing: true);

                return ['requirement' => $policy['requirement']->value, 'requirement_source' => $policy['requirement_source'],
                    'deposit_percent' => $policy['deposit_percent'], 'timing' => $policy['timing']->value,
                    'issue_refusal' => $refusal === null ? null : CommercialPolicyResolver::refusalMessage($refusal), 'issue_refusal_detail' => $refusal];
            })() : null,
            'invoiceStaleAfterCompletion' => $invoiceStaleAfterCompletion,
            'customerReturns' => $returns,
            'returnState' => $returnState,
            'customerExchanges' => $order->customerExchanges()->with(['customerReturn:id,return_number', 'salesOrderAddendum:id,sequence'])
                ->latest('id')->get()->map(fn ($exchange) => [
                    ...$exchange->only(['id', 'exchange_number', 'status', 'settlement_status', 'returned_total', 'new_items_total', 'difference_amount']),
                    'created_at' => $exchange->created_at?->toIso8601String(),
                    'return_number' => $exchange->customerReturn?->return_number,
                    'addendum_sequence' => $exchange->salesOrderAddendum?->sequence,
                ]),
            'returnPolicy' => $order->fulfilled_at || $returnState !== null ? $returnPolicies->evaluate($order) : null,
            'commercialSummary' => $returnSummary,
            'marginSummary' => $canViewMargin ? $margins->forOrder($order) : null,
            'salespersons' => $canReassignSalesperson ? $salespersons->choices($order->organization_id) : [],
            'completionEligibility' => $completion,
            'awaitingReplenishment' => $order->awaitingReplenishment(),
            'fulfillmentRouting' => $this->fulfillmentRouting($order),
            'procurement' => $this->procurementPayload($order, $stock),
            // Expédition & Livraison (F1.1): shipments of a confirmed order, for fulfillment viewers only.
            'fulfillment' => $fulfillmentPayload,
            // Procurement readiness (separate from the commercial status) for the "Approvisionnement" card.
            'procurementPlan' => [
                ...($plan = $procurementPlanner->plan($order)),
                // B2: read-only supplier price hints for lines still to order (never written into the PO).
                'price_hints' => $this->procurementPriceHints($order, $plan['lines']),
                // P-22: why the purchase order cannot be created by this user (null = can). Line reasons are on the lines.
                'create_blocked_reason' => $createBlocked = $this->purchaseOrderBlockedReason($order),
                'can' => [
                    'createPurchaseOrder' => $createBlocked === null,
                    'confirm' => request()->user()->can('confirm', $order),
                ],
            ],
            'transferRequests' => $order->transferRequests()
                ->with(['sourceWarehouse:id,name', 'destinationWarehouse:id,name', 'lines'])
                ->latest('id')->get()
                ->map(fn ($req) => [
                    'id' => $req->id,
                    'request_number' => $req->request_number,
                    'status' => $req->status->value,
                    'source' => $req->sourceWarehouse?->name,
                    'destination' => $req->destinationWarehouse?->name,
                    'unit_count' => $req->lines->reduce(fn ($c, $l) => $c + (float) $l->quantity, 0.0),
                ]),
            'revisions' => $order->revisions()->with(['initiatedBy:id,name', 'completedBy:id,name'])
                ->orderBy('revision_number')->get()->map(fn ($revision) => [
                    'id' => $revision->id,
                    'revision_number' => $revision->revision_number,
                    'status' => $revision->status,
                    'reason' => $revision->reason,
                    'initiated_at' => $revision->initiated_at?->toIso8601String(),
                    'initiated_by' => $revision->initiatedBy?->name,
                    'completed_at' => $revision->completed_at?->toIso8601String(),
                    'completed_by' => $revision->completedBy?->name,
                    'before_total' => data_get($revision->before_snapshot, 'totals.total_incl_tax'),
                    'after_total' => data_get($revision->after_snapshot, 'totals.total_incl_tax'),
                ]),
            'addenda' => $order->addenda()->with(['createdBy:id,name', 'lines:id,sales_order_addendum_id,product_name,variant_name,quantity,total_incl_tax'])
                ->get()->map(fn ($addendum) => [
                    'id' => $addendum->id,
                    'sequence' => $addendum->sequence,
                    'before_total' => $addendum->before_total,
                    'added_total' => $addendum->added_total,
                    'after_total' => $addendum->after_total,
                    'fulfilled_at' => $addendum->fulfilled_at?->toIso8601String(),
                    'created_at' => $addendum->created_at?->toIso8601String(),
                    'created_by' => $addendum->createdBy?->name,
                    'lines' => $addendum->lines,
                ]),
            'can' => [
                ...$this->abilities(request(), $order),
                'recordPayment' => $canRecordPayment,
                'backdatePayment' => request()->user()->hasPermission($order->organization_id, 'payments.backdate'),
                'createInvoice' => request()->user()->can('create', [Invoice::class, $order]),
                'createDeliveryNote' => request()->user()->can('create', [DeliveryNote::class, $order]),
                'correct' => request()->user()->can('correct', $order),
                'completePos' => $completion['allowed'],
                'createReturn' => $returnState === ReturnableQuantities::AVAILABLE
                    && request()->user()->hasPermission($order->organization_id, 'sales_returns.create'),
                'createExchange' => $returnState === ReturnableQuantities::AVAILABLE
                    && $order->fulfillment_status === SalesOrderFulfillmentStatus::Fulfilled
                    && $exchangeBlockedReason === null
                    && request()->user()->can('create', [CustomerExchange::class, $order]),
                'viewMargin' => $canViewMargin,
                'reassignSalesperson' => $canReassignSalesperson,
            ],
        ]);
    }

    /** @return array{gross:string,returns:string,net:string,state:string,fully_returned:bool} */
    private function returnSummary(SalesOrder $order, Collection $receivedReturns): array
    {
        $returnedTotal = $receivedReturns->reduce(
            fn (string $sum, $return) => Decimal::add($sum, $return->total_incl_tax),
            '0.0000',
        );
        $catalogLines = $order->lines->whereNotNull('product_variant_id');
        $fullyReturned = $receivedReturns->isNotEmpty() && $catalogLines->isNotEmpty()
            && $catalogLines->every(function ($line) use ($receivedReturns) {
                $quantity = $receivedReturns->flatMap(fn ($return) => $return->lines->where('sales_order_line_id', $line->id))
                    ->reduce(fn (string $sum, $returnLine) => Decimal::add($sum, $returnLine->quantity), '0.0000');

                return Decimal::compare((string) $quantity, $line->quantity) >= 0;
            });
        $net = Decimal::subtract($order->total_incl_tax, $returnedTotal);
        if (Decimal::compare($net, '0.0000') < 0) {
            $net = '0.0000';
        }

        return [
            'gross' => $order->total_incl_tax,
            'returns' => $returnedTotal,
            'net' => $net,
            'state' => $fullyReturned ? 'full' : ($receivedReturns->isNotEmpty() ? 'partial' : 'none'),
            'fully_returned' => $fullyReturned,
        ];
    }

    public function correct(Request $request, SalesOrder $order, StartSalesOrderCorrectionAction $action): RedirectResponse
    {
        $this->authorize('correct', $order);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $action->execute($request->user(), $order, $data['reason']);

        return redirect()->route('sales.orders.edit', $order);
    }

    public function edit(Request $request, SalesOrder $order, PosStockAllocator $stock, SalespersonEligibilityService $salespersons): Response
    {
        $this->authorize('update', $order);

        $order = $this->loadOrder($order);
        $underCovered = 0;
        if ($order->status === SalesOrderStatus::Draft && $request->user()->hasPermission($order->organization_id, 'procurement.manage')
            && $order->source !== SalesOrderSource::Pos) {
            foreach ($order->lines as $line) {
                if ($line->line_type !== SalesOrderLineType::Catalog || ! $line->productVariant) {
                    continue;
                }
                $procured = $order->procurements->where('sales_order_line_id', $line->id)
                    ->reject(fn ($p) => in_array($p->status->value, ['cancelled', 'unavailable'], true))
                    ->reduce(fn (string $c, $p) => Decimal::add($c, $p->quantity), '0.0000');
                $covered = Decimal::add($stock->availableForLine($order, $line->productVariant, $line), $procured);
                if (Decimal::compare($covered, $line->quantity) < 0) {
                    $underCovered++;
                }
            }
        }

        $originatingQuotation = Quotation::query()
            ->where('organization_id', $order->organization_id)
            ->where('converted_sales_order_id', $order->getKey())
            ->first(['id', 'quotation_number', 'status', 'revision_number']);

        return Inertia::render('Sales/Orders/Edit', [
            'order' => $order,
            'taxRates' => $order->organization->taxRates()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'rate']),
            'lineSearchUrl' => route('sales.orders.line-search', $order),
            'customerSearchUrl' => route('sales.orders.customer-search', $order),
            'isEditable' => $order->isCommerciallyEditable(),
            'correction' => $order->hasActiveCorrection() ? [
                'revision_number' => $order->currentRevision->revision_number,
                'reason' => $order->currentRevision->reason,
                'initiated_at' => $order->currentRevision->initiated_at?->toIso8601String(),
            ] : null,
            'procurementUnderCovered' => $underCovered,
            'originatingQuotation' => $originatingQuotation ? [
                'id' => $originatingQuotation->id,
                'number' => $originatingQuotation->quotation_number,
                'status' => $originatingQuotation->status->value,
                'revision_number' => (int) $originatingQuotation->revision_number,
            ] : null,
            'salespersons' => $request->user()->hasPermission($order->organization_id, 'sales_orders.assign_salesperson')
                ? $salespersons->choices($order->organization_id)
                : [],
            'can' => $this->abilities($request, $order),
        ]);
    }

    public function update(Request $request, SalesOrder $order, UpdateSalesOrderAction $action): RedirectResponse
    {
        $this->authorize('update', $order);
        $action->execute($request->user(), $order, $request->validate($this->headerRules($order->organization_id)));

        return back();
    }

    public function reassignSalesperson(Request $request, SalesOrder $order, ReassignSalesOrderSalespersonAction $action): RedirectResponse
    {
        $data = $request->validate([
            'salesperson_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $action->execute($request->user(), $order, $data['salesperson_id'] ?? null, $data['reason']);

        return back()->with('success', 'Commercial réattribué avec succès.');
    }

    /**
     * Unified server-side catalogue search for the modern line editor: matches a
     * ProductVariant by name / SKU / reference / barcode / brand, same
     * organisation only. Zero-stock variants are still returned (visibility is
     * not the same as fulfilment eligibility).
     */
    public function lineSearch(Request $request, SalesOrder $order, ProductPriceResolver $priceResolver): JsonResponse
    {
        $this->authorize('update', $order);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = trim((string) ($filters['search'] ?? ''));

        $variants = ProductVariant::query()
            ->where('organization_id', $order->organization_id)
            ->where('status', CatalogStatus::Active->value)
            ->whereHas('product', fn ($query) => $query->where('status', CatalogStatus::Active->value))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('sku', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhere('barcode', 'like', "%{$search}%")
                ->orWhere('label', 'like', "%{$search}%")
                ->orWhereHas('product', fn ($product) => $product->where('name', 'like', "%{$search}%")
                    ->orWhereHas('brand', fn ($brand) => $brand->where('name', 'like', "%{$search}%")))))
            ->with(['product:id,name,brand_id,default_unit_id', 'product.brand:id,name', 'product.defaultUnit:id,name,symbol', 'taxRate:id,name,rate'])
            ->orderBy('product_id')->orderBy('sku')
            ->limit(15)
            ->get(['id', 'organization_id', 'product_id', 'label', 'sku', 'reference', 'barcode', 'default_sale_price', 'public_price_ttc', 'unit_price_ht', 'tax_rate_id']);

        $defaultTax = $priceResolver->defaultTaxRate($order->store, (int) $order->organization_id);
        $availability = InventoryBalance::query()
            ->where('organization_id', $order->organization_id)
            ->whereIn('product_variant_id', $variants->pluck('id'))
            ->whereHas('warehouse', fn ($query) => $query->where('status', WarehouseStatus::Active->value))
            ->get()
            ->groupBy('product_variant_id')
            ->map(fn ($rows) => $rows->reduce(fn (string $carry, InventoryBalance $balance) => Decimal::add($carry, $balance->available), '0.0000'));

        $data = $variants->map(function (ProductVariant $variant) use ($priceResolver, $defaultTax, $availability) {
            $price = $priceResolver->resolveWith($variant, $defaultTax);

            return [
                'id' => $variant->getKey(),
                'product_name' => $variant->product->name,
                'variant_name' => $variant->label,
                'sku' => $variant->sku,
                'reference' => $variant->reference,
                'barcode' => $variant->barcode,
                'brand' => $variant->product->brand?->name,
                'unit_label' => $variant->product->defaultUnit?->symbol ?? $variant->product->defaultUnit?->name,
                'unit_price_excl_tax' => $price['unit_price_ht'],
                'unit_price_incl_tax' => $price['unit_price_ttc'] ?? $variant->default_sale_price,
                'tax_rate' => $price['tax_rate_value'],
                'tax_name' => $price['tax_name'],
                // No exploitable HT/tax split. The row stays SELECTABLE — the
                // line is added with an explicit unresolved-tax marker and the
                // employee picks the rate on the line (never a silent 0%).
                'tax_unresolved' => $price['config_missing'],
                'stock_available' => $availability->get($variant->getKey(), '0.0000'),
            ];
        });

        return response()->json(['data' => $data->values()]);
    }

    /** Lightweight active-customer typeahead for the order editor's client picker. */
    public function customerSearch(Request $request, SalesOrder $order): JsonResponse
    {
        $this->authorize('update', $order);
        $search = trim((string) $request->query('search', ''));

        $customers = Customer::query()
            ->where('organization_id', $order->organization_id)
            ->where('status', 'active')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('display_name', 'like', "%{$search}%")
                ->orWhere('company_name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->orderBy('display_name')
            ->limit(15)
            ->get(['id', 'display_name', 'company_name', 'phone', 'email']);

        return response()->json(['data' => $customers]);
    }

    /** @return array<string, mixed> */
    private function headerRules(int $organizationId): array
    {
        return SalesOrderRules::header($organizationId);
    }

    /**
     * Everything the "APPROVISIONNEMENT FOURNISSEUR" panel on the order needs:
     * the procurement rows themselves, plus — for a still-draft order — a
     * per-catalogue-line coverage breakdown (Demandé / Stock société / À
     * approvisionner) and the pickers used to raise one.
     *
     * @return array<string, mixed>
     */
    /**
     * POS orders only: how the customer receives the order (pickup / delivery),
     * where the goods leave from (Showroom / direct) and where each customer
     * unit is allocated and still reserved, per warehouse.
     *
     * @return array<string, mixed>|null
     */
    private function fulfillmentRouting(SalesOrder $order): ?array
    {
        $origin = $order->fulfillmentOrigin();
        if ($origin === null) {
            return null;
        }

        // Phase 4: routed tables (Test inventory ledger in Test Mode).
        $a = SalesOrderInventoryAllocation::environmentTable();
        $rows = SalesOrderInventoryAllocation::query()
            ->join('sales_order_lines as l', 'l.id', '=', $a.'.sales_order_line_id')
            ->join('warehouses as w', 'w.id', '=', $a.'.warehouse_id')
            ->leftJoin(InventoryReservation::environmentTable().' as r', 'r.id', '=', $a.'.inventory_reservation_id')
            ->where($a.'.organization_id', $order->organization_id)
            ->where('l.sales_order_id', $order->getKey())
            ->orderBy('w.id')
            ->get(['w.id', 'w.name', $a.'.quantity', 'r.status as reservation_status'])
            ->toBase();
        // UAT-FIX-03 FIX-05: units shipped by a partial hand-over left the allocation row but were allocated to the order.
        $split = [];
        foreach (app(SplitShipmentLedger::class)->byLineAndWarehouse((int) $order->organization_id, $order->lines->modelKeys()) as $byWarehouse) {
            foreach ($byWarehouse as $warehouseId => $quantity) {
                $split[$warehouseId] = Decimal::add($split[$warehouseId] ?? '0.0000', $quantity);
            }
        }
        foreach (Warehouse::query()->where('organization_id', $order->organization_id)->whereKey(array_keys($split))->get(['id', 'name']) as $warehouse) {
            $rows->push((object) ['id' => $warehouse->id, 'name' => $warehouse->name, 'quantity' => $split[$warehouse->id], 'reservation_status' => 'consumed']);
        }
        $warehouses = $rows->sortBy('id')->groupBy('id')
            ->map(fn ($rows) => [
                'id' => (int) $rows->first()->id,
                'name' => $rows->first()->name,
                'is_showroom' => (int) $rows->first()->id === (int) $order->pos_warehouse_id,
                'allocated' => $rows->reduce(fn (string $c, $r) => Decimal::add($c, (string) $r->quantity), '0.0000'),
                'reserved' => $rows->where('reservation_status', 'active')->reduce(fn (string $c, $r) => Decimal::add($c, (string) $r->quantity), '0.0000'),
            ])->values()->all();

        return [
            'mode' => $order->pos_fulfillment_mode ?? 'pickup',
            'origin' => $origin->value,
            // false = legacy order: origin derived from the delivery method.
            'explicit' => $order->pos_fulfillment_origin !== null,
            'showroom' => $order->posWarehouse?->only(['id', 'name']),
            'warehouses' => $warehouses,
            'reserved_outside_showroom' => $order->reservedOutsideShowroom(),
        ];
    }

    private function procurementPayload(SalesOrder $order, PosStockAllocator $stock): array
    {
        $user = request()->user();
        // POS special orders and manual customer Orders share the same
        // procurement domain — the Show page manages both.
        $canManage = $user->hasPermission($order->organization_id, 'procurement.manage');
        $canReceive = $user->hasPermission($order->organization_id, 'procurement.receive');

        $rows = $order->procurements()
            ->with([
                'supplier:id,name',
                'productVariant:id,label,sku,reference',
                'receivingWarehouse:id,name',
                'transferRequest:id,request_number,status',
                'salesOrderLine:id,product_name',
            ])
            ->latest('id')->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'procurement_number' => $p->procurement_number,
                'status' => $p->status->value,
                'status_label' => $p->status->label(),
                'supplier_availability_status' => $p->supplier_availability_status->value,
                'supplier_availability_label' => $p->supplier_availability_status->label(),
                'supplier' => $p->supplier?->only(['id', 'name']),
                'sales_order_line_id' => $p->sales_order_line_id,
                'product' => trim(($p->salesOrderLine?->product_name ?? '').' '.($p->productVariant?->label ?? '')),
                'quantity' => $p->quantity,
                'supplier_reference' => $p->supplier_reference,
                'expected_at' => $p->expected_at?->toDateString(),
                'ordered_at' => $p->ordered_at?->toIso8601String(),
                'received_at' => $p->received_at?->toIso8601String(),
                'receiving_warehouse' => $p->receivingWarehouse?->only(['id', 'name']),
                'transfer_request' => $p->transferRequest?->only(['id', 'request_number', 'status']),
                'notes' => $p->notes,
                'cancellation_reason' => $p->cancellation_reason,
            ]);

        $lines = [];
        if ($order->status === SalesOrderStatus::Draft && $canManage) {
            foreach ($order->lines as $line) {
                if ($line->line_type !== SalesOrderLineType::Catalog || ! $line->productVariant) {
                    continue;
                }
                $procured = $order->procurements
                    ->where('sales_order_line_id', $line->id)
                    ->reject(fn ($p) => in_array($p->status->value, ['cancelled', 'unavailable'], true))
                    ->reduce(fn (string $c, $p) => Decimal::add($c, $p->quantity), '0.0000');
                $companyAvailable = $stock->availableForLine($order, $line->productVariant, $line);
                $needed = Decimal::compare(Decimal::add($companyAvailable, $procured), $line->quantity) < 0
                    ? Decimal::subtract($line->quantity, Decimal::add($companyAvailable, $procured))
                    : '0.0000';
                $lines[] = [
                    'id' => $line->id,
                    'product' => trim($line->product_name.' '.($line->variant_name ?? '')),
                    'requested' => $line->quantity,
                    'company_available' => $companyAvailable,
                    'procured' => $procured,
                    'to_procure' => $needed,
                ];
            }
        }

        return [
            'rows' => $rows->values(),
            'awaiting' => $order->awaitingSupplierProcurement(),
            'can' => ['manage' => $canManage, 'receive' => $canReceive],
            'lines' => $lines,
            'suppliers' => $canManage
                ? Supplier::query()->where('organization_id', $order->organization_id)
                    ->where('active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'warehouses' => $canReceive
                ? Warehouse::query()->where('organization_id', $order->organization_id)
                    ->where('status', WarehouseStatus::Active->value)->orderBy('name')->get(['id', 'name', 'code'])
                : [],
        ];
    }

    private function loadOrder(SalesOrder $order): SalesOrder
    {
        return $order->load([
            'store:id,name,code',
            'customer:id,type,display_name,company_name,email,phone,tax_identifier,billing_address',
            'createdBy:id,name',
            'salesperson:id,name',
            'cancelledBy:id,name',
            'lines.productVariant:id,organization_id,label,sku,status',
            'lines.addendum:id,sequence',
            'lines.allocations.warehouse:id,name,code',
            'lines.allocations.inventoryReservation:id,status',
            'lines.outOfStockArticle',
            'procurements',
            'currentRevision:id,organization_id,store_id,sales_order_id,revision_number,status,reason,initiated_at',
            'addenda',
        ]);
    }

    /**
     * What each line was allocated per warehouse: the live allocation rows plus the units that left them by a partial
     * hand-over (a display attribute only; the allocation rows keep "allocation = active reservation").
     */
    private function attachAllocationSummaries(SalesOrder $order): void
    {
        $split = app(SplitShipmentLedger::class)->byLineAndWarehouse((int) $order->organization_id, $order->lines->modelKeys());
        $warehouses = $split === [] ? collect() : Warehouse::query()->where('organization_id', $order->organization_id)
            ->whereKey(collect($split)->flatMap(fn (array $byWarehouse) => array_keys($byWarehouse))->unique()->values()->all())
            ->get(['id', 'name', 'code'])->keyBy('id');
        foreach ($order->lines as $line) {
            $summary = [];
            foreach ($line->allocations as $allocation) {
                $id = (int) $allocation->warehouse_id;
                $summary[$id] = ['quantity' => Decimal::normalize((string) $allocation->quantity), 'warehouse' => $allocation->warehouse?->only(['name', 'code'])];
            }
            foreach ($split[(int) $line->id] ?? [] as $id => $quantity) {
                $summary[$id] ??= ['quantity' => '0.0000', 'warehouse' => $warehouses->get($id)?->only(['name', 'code'])];
                $summary[$id]['quantity'] = Decimal::add($summary[$id]['quantity'], $quantity);
            }
            $line->setAttribute('allocation_summary', array_values($summary));
        }
    }

    /** @return array<string, bool> */
    private function abilities(Request $request, SalesOrder $order): array
    {
        return [
            'update' => $request->user()->can('update', $order), 'confirm' => $request->user()->can('confirm', $order),
            'cancel' => $request->user()->can('cancel', $order), 'fulfill' => $request->user()->can('fulfill', $order),
            'overridePrice' => $request->user()->hasPermission($order->organization_id, 'sales_orders.override_price'),
            'applyDiscount' => $request->user()->hasPermission($order->organization_id, 'sales_orders.apply_discount'),
            'assignSalesperson' => $request->user()->hasPermission($order->organization_id, 'sales_orders.assign_salesperson'),
            'reportOutOfStockArticle' => $request->user()->hasPermission($order->organization_id, 'procurement.manage'),
        ];
    }

    /** @return array{invoiceBlockedReason: ?string, invoiceBlockedDetail: ?array<string, string>, partialInvoiceBlocked: ?array{reason: string, detail: ?array<string, string>}} */
    private function invoiceBlockers(SalesOrder $order): array
    {
        $eligibility = app(InvoiceEligibility::class)->refusalReason($order);
        $timing = $order->status === SalesOrderStatus::Confirmed && $order->sandbox_id === null
            ? app(CommercialPolicyResolver::class)->invoiceRefusalDetail($order, issuing: false) : null;
        $timingReason = $timing === null ? null : CommercialPolicyResolver::refusalMessage($timing);
        $exchange = $eligibility !== null && $eligibility === __('invoices.exchange_in_progress');

        return [
            'invoiceBlockedReason' => $eligibility ?? $timingReason,
            'invoiceBlockedDetail' => $eligibility === null ? $timing : null,
            'partialInvoiceBlocked' => $exchange ? ['reason' => $eligibility, 'detail' => null]
                : ($timing === null ? null : ['reason' => $timingReason, 'detail' => $timing]),
        ];
    }
}
