<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Catalog\CreateProductAction;
use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\ClosePurchaseOrderLineRemainderAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\DecidePurchaseOrderApprovalAction;
use App\Actions\Procurement\Receipts\ManagePurchaseSubstitutionAction;
use App\Actions\Procurement\ReceiveProcurementAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Procurement\UpdatePurchaseOrderDraftAction;
use App\Actions\Procurement\UpdatePurchaseOrderLinePriceAction;
use App\Enums\CatalogStatus;
use App\Enums\PurchaseOrderLineDemandType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseSubstitutionStatus;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\ProcurementReceipt;
use App\Models\ProductVariant;
use App\Models\ProductVariantSupplier;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderRevision;
use App\Models\PurchaseSubstitution;
use App\Models\QuotationSupplierAvailabilityRequest;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\Warehouse;
use App\Policies\PurchaseOrderPolicy;
use App\Services\ActiveTenantContext;
use App\Services\Catalog\CatalogProductDataValidator;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Procurement\ProcurementAttachmentLister;
use App\Services\Procurement\PurchaseOrderLinePriceResolver;
use App\Services\Procurement\PurchaseOrderSnapshot;
use App\Services\Procurement\SupplierCommunicationLog;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Supplier purchase orders (BCF): list, detail, creation from a Sales Order's requirements, cancellation. */
class PurchaseOrderController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewAny', [PurchaseOrder::class, $organization]);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(PurchaseOrderStatus::class)],
            'supplier_id' => ['nullable', 'integer'],
        ]);

        // PUR-03 T06 (D-A2): the user's stores unless organisation-wide purchasing access.
        $visibleStores = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);
        $orders = PurchaseOrder::query()
            ->where('organization_id', $organization->getKey())
            ->when($visibleStores !== null, fn ($query) => $query->whereIn('store_id', $visibleStores))
            ->with(['supplier:id,name', 'store:id,name'])
            ->withCount('lines')
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('purchase_order_number', 'like', '%'.addcslashes($search, '\\%_').'%')
                ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', '%'.addcslashes($search, '\\%_').'%'))))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            // PUR-UAT-FIX-01: "Commandes fournisseur" from the supplier page.
            ->when($filters['supplier_id'] ?? null, fn ($query, $supplierId) => $query->where('supplier_id', (int) $supplierId))
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (PurchaseOrder $po) => [
                'id' => $po->id,
                'purchase_order_number' => $po->purchase_order_number,
                'status' => $po->status->value,
                'supplier' => $po->supplier?->only(['id', 'name']),
                'store' => $po->store?->only(['id', 'name']),
                'order_date' => $po->order_date?->toDateString(),
                'expected_delivery_date' => $po->expected_delivery_date?->toDateString(),
                'line_count' => $po->lines_count,
                'total_ttc' => $po->total_ttc === null ? null : (string) $po->total_ttc,
                'currency_code' => $po->currency_code,
            ]);

        // PUR-03 T03 approval inbox: the index filtered on pending_approval; approvers see how many wait.
        $canApprove = $request->user()->hasPermission($organization, 'procurement.approve');

        return Inertia::render('Procurement/PurchaseOrders/Index', [
            'purchaseOrders' => $orders, 'filters' => $filters,
            'pendingApprovalCount' => $canApprove ? PurchaseOrder::query()->where('organization_id', $organization->getKey())
                ->when($visibleStores !== null, fn ($query) => $query->whereIn('store_id', $visibleStores))
                ->where('status', PurchaseOrderStatus::PendingApproval->value)->count() : null,
            'can' => ['create' => $request->user()->can('createIndependent', [PurchaseOrder::class, $organization]), 'approve' => $canApprove],
        ]);
    }

    public function show(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        $this->authorize('view', $purchaseOrder);
        $purchaseOrder->load([
            'supplier:id,name,phone,email', 'store:id,name', 'createdBy:id,name', 'cancelledBy:id,name',
            'lines.salesOrder:id,order_number', 'lines.salesOrderLine:id,product_name,variant_name,quantity', 'lines.productVariant:id,product_id,sku,reference,label,status', 'lines.productVariant.product:id,name,status',
            'lines.procurement:id,procurement_number,status,quantity,received_quantity,source_quotation_id,source_supplier_request_id',
            'lines.procurement.sourceQuotation:id,quotation_number',
            'lines.receipts.warehouse:id,name,code', 'lines.receipts.receivedBy:id,name',
            'lines.receipts.goodsReceiptLine:id,goods_receipt_id', 'lines.receipts.goodsReceiptLine.goodsReceipt:id,receipt_number',
        ]);
        $user = $request->user();
        $organizationId = (int) $purchaseOrder->organization_id;
        // PUR-UAT-FIX-01: is the order's supplier a known (catalogue) supplier of each line's variant?
        $canViewSuppliers = $user->hasPermission($organizationId, 'suppliers.view');
        $supplierRelations = $canViewSuppliers && $purchaseOrder->supplier_id !== null
            ? ProductVariantSupplier::query()->where('organization_id', $organizationId)->where('supplier_id', $purchaseOrder->supplier_id)
                ->whereIn('product_variant_id', $purchaseOrder->lines->pluck('product_variant_id')->filter()->unique()->all())
                ->pluck('status', 'product_variant_id')
            : null;
        $evidence = QuotationSupplierAvailabilityRequest::query()->where('organization_id', $purchaseOrder->organization_id)
            ->whereKey($purchaseOrder->lines->pluck('procurement.source_supplier_request_id')->filter()->unique()->all())
            ->with('supplier:id,name')->get(['id', 'supplier_id', 'status', 'confirmed_quantity', 'resolved_at'])->keyBy('id');
        $canReceive = $purchaseOrder->status->isReceivable() && $request->user()->can('receive', $purchaseOrder);
        // PUR-04: revisions are live-only.
        $live = ! app(SandboxContext::class)->isSandbox();
        $placed = in_array($purchaseOrder->status, [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received], true);
        $revisions = $live ? $purchaseOrder->revisions()->with('issuedBy:id,name')->get() : collect();
        $snapshots = app(PurchaseOrderSnapshot::class);
        $unissuedChanges = $live && $placed && ($revisions->isEmpty()
            || $revisions->last()->content_sha256 !== $snapshots->contentHash($snapshots->build($purchaseOrder)));

        return Inertia::render('Procurement/PurchaseOrders/Show', [
            'purchaseOrder' => [
                'id' => $purchaseOrder->id,
                'purchase_order_number' => $purchaseOrder->purchase_order_number,
                'status' => $purchaseOrder->status->value,
                'supplier' => $purchaseOrder->supplier?->only(['id', 'name', 'phone', 'email']),
                'store' => $purchaseOrder->store?->only(['id', 'name']),
                'currency_code' => $purchaseOrder->currency_code,
                ...$this->exchangeRateProps($purchaseOrder),
                'order_date' => $purchaseOrder->order_date?->toDateString(),
                'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString(),
                'notes' => $purchaseOrder->notes,
                'ordered_at' => $purchaseOrder->ordered_at?->toIso8601String(),
                'created_by' => $purchaseOrder->createdBy?->name,
                'cancelled_at' => $purchaseOrder->cancelled_at?->toIso8601String(),
                'closed_short_at' => $purchaseOrder->closed_short_at?->toIso8601String(),
                // PUR-03 T02: header totals (NULL while a line is unpriced) and the approval trail.
                'subtotal_ht' => $purchaseOrder->subtotal_ht === null ? null : (string) $purchaseOrder->subtotal_ht,
                'discount_total' => $purchaseOrder->discount_total === null ? null : (string) $purchaseOrder->discount_total,
                'freight_ht' => (string) ($purchaseOrder->freight_ht ?? '0.0000'),
                'tax_total' => $purchaseOrder->tax_total === null ? null : (string) $purchaseOrder->tax_total,
                'total_ttc' => $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc,
                'submitted_at' => $purchaseOrder->submitted_at?->toIso8601String(),
                'approved_at' => $purchaseOrder->approved_at?->toIso8601String(),
                'rejected_at' => $purchaseOrder->rejected_at?->toIso8601String(),
                'rejection_reason' => $purchaseOrder->rejection_reason,
                'updated_at' => $purchaseOrder->updated_at?->toIso8601String(),
                'cancelled_by' => $purchaseOrder->cancelledBy?->name,
                'cancellation_reason' => $purchaseOrder->cancellation_reason,
                'lines' => $purchaseOrder->lines->map(function (PurchaseOrderLine $line) use ($evidence, $supplierRelations) {
                    $source = $evidence->get($line->procurement?->source_supplier_request_id);

                    return [
                        'id' => $line->id,
                        'article' => $line->salesOrderLine
                            ? trim(($line->salesOrderLine->product_name ?? '').($line->salesOrderLine->variant_name ? ' — '.$line->salesOrderLine->variant_name : ''))
                            : trim(($line->productVariant?->product?->name ?? '').($line->productVariant?->label ? ' — '.$line->productVariant->label : '')),
                        'demand_type' => ($line->demand_type ?? PurchaseOrderLineDemandType::SalesOrder)->value,
                        'discount_rate' => (string) ($line->discount_rate ?? '0.0000'),
                        'tax_rate' => $line->tax_rate === null ? null : (string) $line->tax_rate,
                        'line_total_ht' => $line->line_total_ht === null ? null : (string) $line->line_total_ht,
                        'supplier_sku' => $line->supplier_sku,
                        // PUR-03 T04: a new-product line is receivable once its article is validated (variant and product active).
                        'article_active' => $line->productVariant?->status === CatalogStatus::Active
                            && ($line->productVariant->product === null || $line->productVariant->product->status === CatalogStatus::Active),
                        // PUR-UAT-FIX-01: which part of the article blocks receipt, and where to complete it.
                        'product_id' => $line->productVariant?->product_id,
                        'product_variant_id' => $line->product_variant_id,
                        'product_active' => $line->productVariant !== null && ($line->productVariant->product === null || $line->productVariant->product->status === CatalogStatus::Active),
                        'variant_active' => $line->productVariant?->status === CatalogStatus::Active,
                        // null: not visible to this user; 'none': no catalogue relation; else the relation status.
                        'supplier_relation' => $supplierRelations === null || $line->product_variant_id === null ? null : ($supplierRelations[$line->product_variant_id] ?? 'none'),
                        'reference' => $line->productVariant?->reference ?: $line->productVariant?->sku,
                        'quantity' => (string) $line->quantity,
                        'received_quantity' => (string) $line->received_quantity,
                        'closed_quantity' => (string) $line->closed_quantity,
                        'close_reason' => $line->close_reason,
                        'closed_at' => $line->closed_at?->toIso8601String(),
                        'remaining_quantity' => $line->openQuantity(),
                        'unit_price' => $line->unit_price === null ? null : (string) $line->unit_price,
                        'price_source' => $line->price_source,
                        'price_updated_at' => $line->price_updated_at?->toIso8601String(),
                        'sales_order' => $line->salesOrder?->only(['id', 'order_number']),
                        'sales_order_line' => $line->salesOrderLine ? ['id' => $line->salesOrderLine->id, 'quantity' => (string) $line->salesOrderLine->quantity] : null,
                        'requirement' => $line->procurement ? [
                            'id' => $line->procurement->id, 'number' => $line->procurement->procurement_number, 'status' => $line->procurement->status->value,
                            'received_quantity' => (string) $line->procurement->received_quantity,
                        ] : null,
                        'source_quotation' => $line->procurement?->sourceQuotation?->only(['id', 'quotation_number']),
                        'supplier_evidence' => $source ? [
                            'supplier' => $source->supplier?->name, 'status' => $source->status->value,
                            'confirmed_quantity' => $source->confirmed_quantity === null ? null : (string) $source->confirmed_quantity,
                            'confirmed_at' => $source->resolved_at?->toIso8601String(),
                        ] : null,
                        'receipts' => $line->receipts->map(fn (ProcurementReceipt $receipt) => [
                            'id' => $receipt->id,
                            'quantity' => (string) $receipt->quantity,
                            'received_on' => $receipt->received_on?->toDateString(),
                            'warehouse' => $receipt->warehouse?->only(['id', 'name', 'code']),
                            'supplier_delivery_reference' => $receipt->supplier_delivery_reference,
                            'notes' => $receipt->notes,
                            'received_by' => $receipt->receivedBy?->name,
                            // PUR-UAT-FIX-01: posted through a numbered goods receipt, or received directly on the line.
                            'goods_receipt' => $receipt->goodsReceiptLine?->goodsReceipt ? [
                                'id' => $receipt->goodsReceiptLine->goodsReceipt->id, 'receipt_number' => $receipt->goodsReceiptLine->goodsReceipt->receipt_number,
                            ] : null,
                        ])->values(),
                    ];
                })->values(),
            ],
            'warehouses' => $canReceive
                ? Warehouse::query()->where('organization_id', $purchaseOrder->organization_id)->where('status', WarehouseStatus::Active->value)
                    ->orderBy('name')->get(['id', 'name', 'code'])
                : [],
            'today' => BusinessTime::today($purchaseOrder->organization),
            'current_revision' => (int) $purchaseOrder->current_revision,
            'revisions' => $revisions->map(fn (PurchaseOrderRevision $revision) => [
                'number' => $revision->revision_number,
                'issued_at' => $revision->issued_at?->toIso8601String(),
                'issued_by' => $revision->issuedBy?->name,
                'reason' => $revision->reason,
                'content_sha256' => substr($revision->content_sha256, 0, 12),
            ])->values(),
            'has_unissued_changes' => $unissuedChanges,
            // PUR-04 T06: purchasing attachments (live-only); writes need procurement.attachments.manage and the document's store.
            'attachments' => app(SandboxContext::class)->isSandbox() ? ['items' => [], 'can_manage' => false] : [
                'items' => app(ProcurementAttachmentLister::class)->for($purchaseOrder->organization, 'purchase_order', (int) $purchaseOrder->id),
                'can_manage' => $request->user()->hasPermission($purchaseOrder->organization, 'procurement.attachments.manage')
                    && (int) $request->user()->active_store_id === (int) $purchaseOrder->store_id
                    && $request->user()->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists(),
                'upload_url' => '/procurement/attachments/purchase_order/'.$purchaseOrder->id,
            ],
            // PUR-05 T04: substitutions requested on this order's lines (with the quantity still usable when approved).
            'substitutions' => $live ? PurchaseSubstitution::query()->where('organization_id', $purchaseOrder->organization_id)
                ->where('purchase_order_id', $purchaseOrder->id)->with(['substituteVariant:id,product_id,sku,label', 'substituteVariant.product:id,name', 'requestedBy:id,name', 'decidedBy:id,name'])
                ->orderByDesc('id')->limit(200)->get()->map(fn ($substitution) => [
                    'id' => $substitution->id, 'purchase_order_line_id' => $substitution->purchase_order_line_id, 'status' => $substitution->status->value,
                    'substitute' => ['id' => $substitution->substitute_variant_id, 'sku' => $substitution->substituteVariant?->sku,
                        'label' => $substitution->substituteVariant?->label, 'product' => $substitution->substituteVariant?->product?->name],
                    'quantity' => InventoryQuantity::normalize((string) $substitution->quantity),
                    'remaining' => $substitution->status === PurchaseSubstitutionStatus::Approved ? ManagePurchaseSubstitutionAction::remaining($substitution) : null,
                    'reason' => $substitution->reason, 'requested_by' => $substitution->requestedBy?->name, 'requested_by_me' => (int) $substitution->requested_by_user_id === (int) $request->user()->id,
                    'decided_by' => $substitution->decidedBy?->name, 'decided_at' => $substitution->decided_at?->toIso8601String(), 'decision_note' => $substitution->decision_note,
                ])->values() : [],
            'can_approve_substitutions' => $live && $request->user()->hasPermission($purchaseOrder->organization, 'procurement.substitutions.approve'),
            // PUR-05: goods receipts (deliveries) of this order, newest first.
            'goods_receipts' => $live ? GoodsReceipt::query()->where('organization_id', $purchaseOrder->organization_id)
                ->where('purchase_order_id', $purchaseOrder->id)->with('postedBy:id,name')->orderByDesc('id')->limit(100)->get()
                ->map(fn ($receipt) => ['id' => $receipt->id, 'receipt_number' => $receipt->receipt_number, 'status' => $receipt->status->value,
                    'received_on' => $receipt->received_on?->toDateString(), 'supplier_delivery_reference' => $receipt->supplier_delivery_reference,
                    'posted_by' => $receipt->postedBy?->name, 'url' => '/procurement/goods-receipts/'.$receipt->id])->values() : [],
            'related' => $live ? $this->relatedDocuments($request, $purchaseOrder) : null,
            'communications' => $live ? app(SupplierCommunicationLog::class)->forDocument($purchaseOrder->organization, 'purchase_order', (int) $purchaseOrder->id) : [],
            'can' => [
                // Nothing received yet: once goods arrived, the purchase order stays as history.
                'cancel' => in_array($purchaseOrder->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Ordered], true)
                    && $purchaseOrder->lines->every(fn (PurchaseOrderLine $line) => Decimal::compare((string) $line->received_quantity, '0') === 0)
                    && $request->user()->can('manage', $purchaseOrder),
                'receive' => $canReceive,
                'issue_revision' => $live && $placed
                    && (int) $request->user()->active_store_id === (int) $purchaseOrder->store_id
                    && $request->user()->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
                    && $request->user()->hasPermission($purchaseOrder->organization_id, 'procurement.documents.send'),
                'download_pdf' => $live,
                // PUR-UAT-FIX-01: navigation to the supplier, the article and its catalogue relation.
                'view_supplier' => $canViewSuppliers,
                'view_products' => $user->hasPermission($organizationId, 'products.view'),
                'complete_article' => $user->hasPermission($organizationId, 'products.update'),
                'link_supplier' => $canViewSuppliers && $user->hasPermission($organizationId, 'supplier_catalog.manage'),
                'create_return' => $live && $placed
                    && (int) $request->user()->active_store_id === (int) $purchaseOrder->store_id
                    && $request->user()->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
                    && $request->user()->hasPermission($purchaseOrder->organization_id, 'procurement.view')
                    && $request->user()->hasPermission($purchaseOrder->organization_id, 'procurement.returns.manage'),
                'send_email' => $live && $placed
                    && (int) $request->user()->active_store_id === (int) $purchaseOrder->store_id
                    && $request->user()->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
                    && $request->user()->hasPermission($purchaseOrder->organization_id, 'procurement.documents.send'),
                // P-01: the buyer may set prices until the order is cancelled (approved invoices freeze a line: server-checked).
                'close_remainder' => $purchaseOrder->status->isReceivable() && $request->user()->can('manage', $purchaseOrder),
                'edit_prices' => $purchaseOrder->status !== PurchaseOrderStatus::Cancelled && $request->user()->can('manage', $purchaseOrder),
                'edit_draft' => $purchaseOrder->status->isEditable() && $request->user()->can('createIndependent', [PurchaseOrder::class, $purchaseOrder->organization]),
                // PUR-03 T03: submit a draft; approve / reject by another user than its creator or submitter.
                'submit' => $purchaseOrder->status === PurchaseOrderStatus::Draft && $purchaseOrder->lines->isNotEmpty()
                    && ($request->user()->can('createIndependent', [PurchaseOrder::class, $purchaseOrder->organization]) || $request->user()->can('manage', $purchaseOrder)),
                'approve' => $purchaseOrder->status === PurchaseOrderStatus::PendingApproval
                    && $request->user()->hasPermission($purchaseOrder->organization_id, 'procurement.approve')
                    && ! in_array((int) $request->user()->getKey(), [(int) $purchaseOrder->created_by_user_id, (int) $purchaseOrder->submitted_by_user_id], true),
            ],
        ]);
    }

    /** "Créer la commande fournisseur" from a Sales Order: the open requirements of one supplier on that order. */
    /** PUR-03 T02: "Nouvelle commande fournisseur" for stock or new products (draft). */
    public function create(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('createIndependent', [PurchaseOrder::class, $organization]);

        return Inertia::render('Procurement/PurchaseOrders/Form', $this->formProps($organization->getKey(), $context->store()?->getKey()) + ['purchaseOrder' => null]);
    }

    public function store(Request $request, ActiveTenantContext $context, CreatePurchaseOrderAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('createIndependent', [PurchaseOrder::class, $organization]);
        $data = $request->validate($this->draftRules() + ['client_operation_id' => ['nullable', 'uuid']]);
        $purchaseOrder = $action->execute($request->user(), $organization, [...$data, 'store_id' => (int) $context->store()?->getKey()], $data['client_operation_id'] ?? null);

        return redirect()->route('procurement.purchase-orders.show', $purchaseOrder)
            ->with('success', "Commande fournisseur {$purchaseOrder->purchase_order_number} enregistrée en brouillon.");
    }

    public function edit(Request $request, ActiveTenantContext $context, PurchaseOrder $purchaseOrder): Response|RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $this->authorize('createIndependent', [PurchaseOrder::class, $purchaseOrder->organization]);
        if (! $purchaseOrder->status->isEditable()) {
            return redirect()->route('procurement.purchase-orders.show', $purchaseOrder)->withErrors(['status' => 'Seule une commande fournisseur en brouillon peut être modifiée.']);
        }
        $purchaseOrder->load(['supplier:id,name', 'lines.productVariant:id,product_id,sku,label,tax_rate_id', 'lines.productVariant.product:id,name', 'lines.productVariant.taxRate:id,rate']);

        return Inertia::render('Procurement/PurchaseOrders/Form', $this->formProps($purchaseOrder->organization_id, $purchaseOrder->store_id) + ['purchaseOrder' => [
            'id' => $purchaseOrder->id, 'purchase_order_number' => $purchaseOrder->purchase_order_number,
            'supplier_id' => $purchaseOrder->supplier_id, 'supplier' => $purchaseOrder->supplier?->only(['id', 'name']), 'currency_code' => $purchaseOrder->currency_code,
            ...$this->exchangeRateProps($purchaseOrder),
            'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString(), 'notes' => $purchaseOrder->notes,
            'freight_ht' => (string) $purchaseOrder->freight_ht, 'updated_at' => $purchaseOrder->updated_at?->toIso8601String(),
            'rejection_reason' => $purchaseOrder->rejection_reason,
            'lines' => $purchaseOrder->lines->sortBy('position')->values()->map(fn (PurchaseOrderLine $line) => [
                'id' => $line->id, 'demand_type' => ($line->demand_type ?? PurchaseOrderLineDemandType::SalesOrder)->value,
                'locked' => $line->isForSalesOrder(), 'product_variant_id' => $line->product_variant_id,
                'variant' => ['id' => $line->productVariant?->id, 'sku' => $line->productVariant?->sku, 'label' => $line->productVariant?->label, 'product_name' => $line->productVariant?->product?->name,
                    'tax_rate' => $line->productVariant?->taxRate ? Decimal::normalize((string) $line->productVariant->taxRate->rate) : null],
                'quantity' => (string) $line->quantity, 'unit_price' => $line->unit_price === null ? null : (string) $line->unit_price,
                'price_source' => $line->price_source, 'discount_rate' => (string) $line->discount_rate,
                'tax_rate' => $line->tax_rate === null ? null : (string) $line->tax_rate, 'supplier_sku' => $line->supplier_sku,
                'line_total_ht' => $line->line_total_ht === null ? null : (string) $line->line_total_ht,
            ])->all(),
        ]]);
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder, UpdatePurchaseOrderDraftAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $data = $request->validate($this->draftRules() + ['expected_updated_at' => ['nullable', 'string', 'max:64'], 'lines.*.id' => ['nullable', 'integer']]);
        $action->execute($request->user(), $purchaseOrder, $data);

        return redirect()->route('procurement.purchase-orders.show', $purchaseOrder)->with('success', 'Brouillon enregistré.');
    }

    /** Variant picker for the purchase-order form; with a supplier, the catalogue term proposal for the quantity. */
    public function variantSearch(Request $request, ActiveTenantContext $context, PurchaseOrderLinePriceResolver $prices): JsonResponse
    {
        $organization = $context->organizationOrFail();
        // PUR-04/05: consultation lines and substitutions use the same catalogue search (no price is written from it).
        abort_unless($request->user()->can('createIndependent', [PurchaseOrder::class, $organization])
            || ($request->user()->hasPermission($organization, 'procurement.view') && ($request->user()->hasPermission($organization, 'procurement.consultations.manage')
                || $request->user()->hasPermission($organization, 'procurement.receive'))), 403); // PUR-05: substitute article search
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'supplier_id' => ['nullable', 'integer'], 'currency_code' => ['nullable', 'string', 'size:3'], 'include_inactive' => ['nullable', 'boolean'],
            'supplier_only' => ['nullable', 'boolean'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999999999']]);
        $term = trim((string) ($data['q'] ?? ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $supplierId = isset($data['supplier_id']) && Supplier::query()->where('organization_id', $organization->getKey())->whereKey($data['supplier_id'])->exists() ? (int) $data['supplier_id'] : null;

        $variants = ProductVariant::query()->where('product_variants.organization_id', $organization->getKey())
            ->when(! ($data['include_inactive'] ?? false), fn (Builder $query) => $query->where('product_variants.status', 'active'))
            // PUR-UAT-FIX-01: "Articles de ce fournisseur": variants with an active catalogue relation to the supplier.
            ->when(($data['supplier_only'] ?? false) && $supplierId !== null, fn (Builder $query) => $query->whereExists(fn ($relation) => $relation
                ->selectRaw('1')->from('product_variant_suppliers')->whereColumn('product_variant_suppliers.product_variant_id', 'product_variants.id')
                ->where('product_variant_suppliers.organization_id', $organization->getKey())->where('product_variant_suppliers.supplier_id', $supplierId)
                ->where('product_variant_suppliers.status', 'active')))
            ->where(function (Builder $query) use ($like) {
                foreach (['sku', 'reference', 'barcode', 'label'] as $column) {
                    $query->orWhereRaw("product_variants.{$column} LIKE ? ESCAPE '!'", [$like]);
                }
                $query->orWhereHas('product', fn (Builder $product) => $product->whereRaw("products.name LIKE ? ESCAPE '!'", [$like]));
            })
            ->with(['product:id,name', 'taxRate:id,rate'])->orderBy('product_variants.id')->limit(20)
            ->get(['product_variants.id', 'product_variants.product_id', 'product_variants.sku', 'product_variants.label', 'product_variants.status', 'product_variants.tax_rate_id']);
        $known = $supplierId === null ? [] : ProductVariantSupplier::query()->where('organization_id', $organization->getKey())->where('supplier_id', $supplierId)
            ->where('status', 'active')->whereIn('product_variant_id', $variants->pluck('id')->all())->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();

        return response()->json(['data' => $variants->map(fn (ProductVariant $variant) => [
            'id' => $variant->id, 'sku' => $variant->sku, 'label' => $variant->label, 'product_name' => $variant->product?->name,
            'status' => $variant->status->value, 'tax_rate' => $variant->taxRate ? Decimal::normalize((string) $variant->taxRate->rate) : null,
            'known_supplier' => $supplierId === null ? null : in_array((int) $variant->id, $known, true),
            // D-A5: the catalogue price is proposed only when the term is compatible (currency, MOQ, multiple); else a hint.
            'catalog' => $supplierId === null ? null : $prices->proposal((int) $organization->getKey(), $supplierId, (int) $variant->id,
                strtoupper((string) ($data['currency_code'] ?? config('platform.currency_code', 'MAD'))), Decimal::normalize((string) ($data['quantity'] ?? '1'))),
        ])->values()->all()]);
    }

    /**
     * PUR-03 T08: "Nouvel article" from the purchase-order form. The product and its variant are created INACTIVE (to be
     * validated in the catalogue before receipt, T04); same validation and audit as the catalogue (products.create).
     */
    public function newProduct(Request $request, ActiveTenantContext $context, CreateProductAction $action, CatalogProductDataValidator $validator): JsonResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('createIndependent', [PurchaseOrder::class, $organization]);
        abort_unless($request->user()->hasPermission($organization, 'products.create'), 403);
        $input = $request->only(['name', 'description', 'brand_id', 'category_id', 'unit_id', 'variant']);
        $input['status'] = CatalogStatus::Inactive->value;
        $input['variant'] = [...(is_array($input['variant'] ?? null) ? $input['variant'] : []), 'status' => CatalogStatus::Inactive->value];
        unset($input['variant']['purchase_price']);
        $product = $action->execute($request->user(), $organization, $validator->product($input, (int) $organization->getKey(), true, false));
        $variant = $product->variants->firstOrFail()->load('taxRate');

        return response()->json(['data' => [
            'id' => $variant->id, 'sku' => $variant->sku, 'label' => $variant->label, 'product_name' => $product->name,
            'status' => $variant->status->value, 'tax_rate' => $variant->taxRate ? Decimal::normalize((string) $variant->taxRate->rate) : null, 'catalog' => null,
        ]], 201);
    }

    /**
     * PUR-UAT-FIX-01: registered supplier invoices and supplier returns of this order (live only), each behind its own
     * permission and store visibility. Uploaded attachments stay in the attachments panel: they are not invoices.
     *
     * @return array<string, mixed>
     */
    private function relatedDocuments(Request $request, PurchaseOrder $purchaseOrder): array
    {
        $user = $request->user();
        $organization = $purchaseOrder->organization;
        $visible = app(SupplierInvoiceStoreAccess::class)->visibleStoreIds($user, $organization);
        $canViewInvoices = $user->hasPermission($organization, 'supplier_invoices.view');
        $canViewReturns = $user->hasPermission($organization, 'procurement.view');
        $invoiceable = ! in_array($purchaseOrder->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Cancelled], true);

        return [
            'supplier_invoices' => $canViewInvoices ? SupplierInvoice::query()->where('organization_id', $organization->getKey())
                ->where('purchase_order_id', $purchaseOrder->getKey())->whereIn('store_id', $visible)->orderByDesc('id')->limit(50)
                ->get(['id', 'internal_number', 'invoice_number', 'invoice_date', 'status', 'total_ttc', 'currency_code'])
                ->map(fn (SupplierInvoice $invoice) => [
                    'id' => $invoice->id, 'internal_number' => $invoice->internal_number, 'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => $invoice->invoice_date?->toDateString(), 'status' => $invoice->status->value,
                    'total_ttc' => $invoice->total_ttc === null ? null : (string) $invoice->total_ttc, 'currency_code' => $invoice->currency_code,
                    'url' => '/finance/factures-fournisseurs/'.$invoice->id,
                ])->values() : null,
            // The invoice form accepts the order of a visible store only (same rule as its order list).
            'can_create_invoice' => $invoiceable && $user->hasPermission($organization, 'supplier_invoices.manage')
                && in_array((int) $purchaseOrder->store_id, $visible, true),
            'supplier_returns' => $canViewReturns ? SupplierReturn::query()->where('organization_id', $organization->getKey())
                ->where('purchase_order_id', $purchaseOrder->getKey())->whereIn('store_id', $visible)->orderByDesc('id')->limit(50)
                ->get(['id', 'return_number', 'status', 'return_date'])
                ->map(fn (SupplierReturn $return) => [
                    'id' => $return->id, 'return_number' => $return->return_number, 'status' => $return->status->value,
                    'return_date' => $return->return_date?->toDateString(), 'url' => '/procurement/supplier-returns/'.$return->id,
                ])->values() : null,
        ];
    }

    /** @return array<string, mixed> */
    private function formProps(int $organizationId, ?int $storeId): array
    {
        return [
            'suppliers' => Supplier::query()->where('organization_id', $organizationId)->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'default_currency_code'])->map(fn (Supplier $s) => [
                    'id' => $s->id, 'name' => $s->name, 'currency_code' => strtoupper((string) ($s->default_currency_code ?: config('platform.currency_code', 'MAD'))),
                ])->all(),
            'store_id' => $storeId,
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'demand_types' => [PurchaseOrderLineDemandType::Stock->value, PurchaseOrderLineDemandType::NewProduct->value],
        ];
    }

    /** PUR-06 (D-C5): the rate snapshot, and whether a foreign-currency order still lacks it. @return array<string, mixed> */
    private function exchangeRateProps(PurchaseOrder $purchaseOrder): array
    {
        $base = InventoryCostEngine::baseCurrency();

        return [
            'exchange_rate' => $purchaseOrder->exchange_rate === null ? null : (string) $purchaseOrder->exchange_rate,
            'exchange_rate_date' => $purchaseOrder->exchange_rate_date?->toDateString(),
            'base_currency' => $base,
            'valuation_rate_missing' => strtoupper((string) $purchaseOrder->currency_code) !== $base && $purchaseOrder->exchange_rate === null,
        ];
    }

    /** @return array<string, list<mixed>> */
    private function draftRules(): array
    {
        $amount = ['nullable', 'numeric', 'min:0', 'max:999999999999999', 'regex:/^\d+(\.\d{1,4})?$/'];
        $rate = ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d+(\.\d{1,4})?$/'];

        return [
            'supplier_id' => ['required', 'integer'],
            'expected_delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'freight_ht' => $amount,
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'regex:/^\d{1,11}(\.\d{1,8})?$/'],
            'exchange_rate_date' => ['nullable', 'date_format:Y-m-d'],
            'lines' => ['present', 'array', 'max:200'],
            'lines.*.product_variant_id' => ['required', 'integer'],
            'lines.*.demand_type' => ['required', Rule::in([PurchaseOrderLineDemandType::Stock->value, PurchaseOrderLineDemandType::NewProduct->value])],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999999', 'regex:/^\d+(\.\d{1,4})?$/'],
            'lines.*.unit_price' => $amount,
            'lines.*.discount_rate' => $rate,
            'lines.*.tax_rate' => $rate,
            'lines.*.supplier_sku' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function storeFromSalesOrder(Request $request, SalesOrder $order, CreatePurchaseOrderFromProcurementRequirementsAction $action): RedirectResponse
    {
        $this->authorize('view', $order);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'expected_delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'client_operation_id' => ['nullable', 'uuid'],
            // P-01: optional negotiated unit price per requirement id; empty = catalogue proposal or "prix non renseigné".
            'unit_prices' => ['nullable', 'array'],
            'unit_prices.*' => ['nullable', 'numeric', 'min:0', 'max:999999999999999', 'regex:/^\d+(\.\d{1,4})?$/'],
        ]);

        $supplier = Supplier::query()->where('organization_id', $order->organization_id)->whereKey($data['supplier_id'])->firstOrFail();
        $purchaseOrder = $action->forSalesOrder($request->user(), $order, $supplier, [
            'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
            'notes' => $data['notes'] ?? null,
            'unit_prices' => array_filter($data['unit_prices'] ?? [], fn ($price) => $price !== null && $price !== ''),
            // The page shows each line's price and its source ("catalogue"), editable until an invoice is approved.
            'apply_catalog_prices' => true,
        ], $data['client_operation_id'] ?? null);

        return redirect()->route('procurement.purchase-orders.show', $purchaseOrder)
            ->with('success', "Commande fournisseur {$purchaseOrder->purchase_order_number} créée.");
    }

    /** "Réceptionner": a physical receipt against one purchase order line (ReceiveProcurementAction). */
    public function receive(Request $request, PurchaseOrder $purchaseOrder, int $line, ReceiveProcurementAction $action, ReceivePurchaseOrderStockLineAction $stockReceipt): RedirectResponse
    {
        $this->authorize('receive', $purchaseOrder);
        $poLine = PurchaseOrderLine::query()->where('organization_id', $purchaseOrder->organization_id)
            ->where('purchase_order_id', $purchaseOrder->getKey())->whereKey($line)->with('procurement')->firstOrFail();
        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0'],
            'warehouse_id' => ['required', 'integer'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'supplier_delivery_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'client_operation_id' => ['nullable', 'uuid'],
            'expected_received_quantity' => ['nullable', 'numeric', 'gte:0'],
        ]);
        $warehouse = Warehouse::query()->where('organization_id', $purchaseOrder->organization_id)->whereKey($data['warehouse_id'])->firstOrFail();
        if (! $purchaseOrder->status->isReceivable()) {
            throw ValidationException::withMessages(['purchase_order' => 'Cette commande fournisseur n’est pas ouverte à la réception.']);
        }

        if ($poLine->isForSalesOrder()) {
            $action->execute($request->user(), $poLine->procurement, $warehouse, [...$data, 'purchase_order_line_id' => $poLine->getKey()]);
        } else {
            // PUR-03 T04: stock / new-product line → free stock in the chosen warehouse, no reservation.
            $stockReceipt->execute($request->user(), $purchaseOrder, (int) $poLine->getKey(), $warehouse, $data);
        }

        return back()->with('success', 'Réception fournisseur enregistrée.');
    }

    /** P-01: set or correct a line's negotiated unit price (UpdatePurchaseOrderLinePriceAction). */
    public function updateLinePrice(Request $request, PurchaseOrder $purchaseOrder, int $line, UpdatePurchaseOrderLinePriceAction $action): RedirectResponse
    {
        $this->authorize('manage', $purchaseOrder);
        $data = $request->validate([
            'unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999999', 'regex:/^\d+(\.\d{1,4})?$/'],
            'expected_unit_price' => ['present', 'nullable', 'numeric', 'min:0'],
        ]);
        $action->execute($request->user(), $purchaseOrder, $line, $data);

        return back()->with('success', 'Prix d’achat enregistré.');
    }

    /** P-05: "Solder le reliquat" of one line (ClosePurchaseOrderLineRemainderAction). */
    public function closeLineRemainder(Request $request, PurchaseOrder $purchaseOrder, int $line, ClosePurchaseOrderLineRemainderAction $action): RedirectResponse
    {
        $this->authorize('manage', $purchaseOrder);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $action->execute($request->user(), $purchaseOrder, $line, $data['reason']);

        return back()->with('success', 'Reliquat soldé : la quantité restante n’est plus attendue.');
    }

    public function cancel(Request $request, PurchaseOrder $purchaseOrder, CancelPurchaseOrderAction $action): RedirectResponse
    {
        $this->authorize('manage', $purchaseOrder);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $action->execute($request->user(), $purchaseOrder, $data['reason']);

        return back()->with('success', 'Commande fournisseur annulée.');
    }

    /** PUR-03 T03: "Commander" a draft: ordered at once, or pending approval above the organisation threshold. */
    public function submit(Request $request, PurchaseOrder $purchaseOrder, SubmitPurchaseOrderAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $purchaseOrder = $action->execute($request->user(), $purchaseOrder);

        return back()->with('success', $purchaseOrder->status === PurchaseOrderStatus::PendingApproval
            ? 'Commande fournisseur soumise à approbation.' : 'Commande fournisseur passée au fournisseur.');
    }

    public function approve(Request $request, PurchaseOrder $purchaseOrder, DecidePurchaseOrderApprovalAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $data = $request->validate(['expected_updated_at' => ['nullable', 'string', 'max:64']]);
        $action->approve($request->user(), $purchaseOrder, $data['expected_updated_at'] ?? null);

        return back()->with('success', 'Commande fournisseur approuvée et passée au fournisseur.');
    }

    public function reject(Request $request, PurchaseOrder $purchaseOrder, DecidePurchaseOrderApprovalAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000'], 'expected_updated_at' => ['nullable', 'string', 'max:64']]);
        $action->reject($request->user(), $purchaseOrder, $data['reason'], $data['expected_updated_at'] ?? null);

        return back()->with('success', 'Commande fournisseur refusée : elle repasse en brouillon.');
    }
}
