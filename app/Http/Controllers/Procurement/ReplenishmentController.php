<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\CancelPurchaseRequestAction;
use App\Actions\Procurement\ConvertPurchaseRequestAction;
use App\Actions\Procurement\CreatePurchaseRequestAction;
use App\Actions\Procurement\DeleteReplenishmentRuleAction;
use App\Actions\Procurement\SaveReplenishmentRuleAction;
use App\Enums\PurchaseRequestSource;
use App\Enums\PurchaseRequestStatus;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Models\InventoryReplenishmentRule;
use App\Models\Organization;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Policies\PurchaseOrderPolicy;
use App\Services\ActiveTenantContext;
use App\Services\Procurement\ProcurementAttachmentLister;
use App\Services\Replenishment\ReplenishmentPlanner;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** PUR-03 T05: replenishment rules, proposals and purchase requests (live-only). */
class ReplenishmentController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context, ReplenishmentPlanner $planner): Response
    {
        $organization = $this->organization($request, $context);
        $filters = $request->validate(['warehouse_id' => ['nullable', 'integer']]);
        $warehouseId = isset($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;

        $rules = InventoryReplenishmentRule::query()->where('organization_id', $organization->getKey())
            ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->with(['warehouse:id,name,code', 'productVariant:id,product_id,sku,label', 'productVariant.product:id,name', 'preferredSupplier:id,name'])
            ->orderBy('warehouse_id')->orderBy('id')->paginate(50)->withQueryString()
            ->through(fn (InventoryReplenishmentRule $rule) => [
                'id' => $rule->id, 'warehouse' => $rule->warehouse?->only(['id', 'name', 'code']),
                'variant' => ['id' => $rule->productVariant?->id, 'sku' => $rule->productVariant?->sku, 'label' => $rule->productVariant?->label, 'product_name' => $rule->productVariant?->product?->name],
                'min_quantity' => Decimal::normalize((string) $rule->min_quantity), 'max_quantity' => Decimal::normalize((string) $rule->max_quantity),
                'preferred_supplier' => $rule->preferredSupplier?->only(['id', 'name']), 'active' => (bool) $rule->active,
            ]);

        return Inertia::render('Procurement/Replenishment/Index', [
            'rules' => $rules,
            'proposals' => $planner->proposals($organization, $warehouseId)->all(),
            'filters' => $filters,
            'warehouses' => Warehouse::query()->where('organization_id', $organization->getKey())->where('status', WarehouseStatus::Active->value)->orderBy('name')->get(['id', 'name', 'code']),
            'suppliers' => Supplier::query()->where('organization_id', $organization->getKey())->where('active', true)->orderBy('name')->get(['id', 'name']),
            'store_id' => $context->store()?->getKey(),
            'can' => [
                'manage_rules' => $request->user()->hasPermission($organization, 'procurement.replenishment.manage'),
                'create_requests' => $request->user()->hasPermission($organization, 'procurement.replenishment.manage') || $request->user()->hasPermission($organization, 'procurement.orders.create'),
            ],
        ]);
    }

    public function storeRule(Request $request, ActiveTenantContext $context, SaveReplenishmentRuleAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        $action->execute($request->user(), $organization, $request->validate($this->ruleRules()));

        return back()->with('success', 'Règle de réapprovisionnement enregistrée.');
    }

    public function updateRule(Request $request, ActiveTenantContext $context, InventoryReplenishmentRule $rule, SaveReplenishmentRuleAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        $action->execute($request->user(), $organization, $request->validate($this->ruleRules()), $rule);

        return back()->with('success', 'Règle de réapprovisionnement enregistrée.');
    }

    public function destroyRule(Request $request, ActiveTenantContext $context, InventoryReplenishmentRule $rule, DeleteReplenishmentRuleAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        abort_unless((int) $rule->organization_id === (int) $organization->getKey(), 404);
        $deleted = $action->execute($request->user(), $rule);

        return back()->with('success', $deleted ? 'Règle supprimée.' : 'Règle utilisée par une demande d’achat : elle a été désactivée.');
    }

    public function requests(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $this->organization($request, $context);
        $filters = $request->validate(['status' => ['nullable', Rule::enum(PurchaseRequestStatus::class)]]);
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);

        $requests = PurchaseRequest::query()->where('organization_id', $organization->getKey())
            ->when($storeIds !== null, fn ($query) => $query->whereIn('store_id', $storeIds))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->with(['store:id,name', 'requestedBy:id,name'])->withCount('lines')->latest('id')->paginate(20)->withQueryString()
            ->through(fn (PurchaseRequest $pr) => [
                'id' => $pr->id, 'request_number' => $pr->request_number, 'source' => $pr->source->value, 'status' => $pr->status->value,
                'store' => $pr->store?->only(['id', 'name']), 'requested_by' => $pr->requestedBy?->name, 'line_count' => $pr->lines_count,
                'created_at' => $pr->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Procurement/PurchaseRequests/Index', ['purchaseRequests' => $requests, 'filters' => $filters]);
    }

    public function showRequest(Request $request, ActiveTenantContext $context, PurchaseRequest $purchaseRequest): Response
    {
        $organization = $this->organization($request, $context);
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);
        abort_unless((int) $purchaseRequest->organization_id === (int) $organization->getKey()
            && ($storeIds === null || in_array((int) $purchaseRequest->store_id, $storeIds, true)), 404);
        $purchaseRequest->load(['store:id,name', 'requestedBy:id,name', 'lines.productVariant:id,product_id,sku,label', 'lines.productVariant.product:id,name',
            'lines.warehouse:id,name,code', 'lines.suggestedSupplier:id,name', 'lines.purchaseOrderLine:id,purchase_order_id', 'lines.purchaseOrderLine.purchaseOrder:id,purchase_order_number,status']);
        $canConvert = $request->user()->hasPermission($organization, 'procurement.orders.create');

        return Inertia::render('Procurement/PurchaseRequests/Show', [
            'purchaseRequest' => [
                'id' => $purchaseRequest->id, 'request_number' => $purchaseRequest->request_number, 'source' => $purchaseRequest->source->value,
                'status' => $purchaseRequest->status->value, 'notes' => $purchaseRequest->notes, 'store' => $purchaseRequest->store?->only(['id', 'name']),
                'requested_by' => $purchaseRequest->requestedBy?->name, 'created_at' => $purchaseRequest->created_at?->toIso8601String(),
                'cancelled_at' => $purchaseRequest->cancelled_at?->toIso8601String(), 'cancellation_reason' => $purchaseRequest->cancellation_reason,
                'lines' => $purchaseRequest->lines->map(fn (PurchaseRequestLine $line) => [
                    'id' => $line->id, 'quantity' => Decimal::normalize((string) $line->quantity),
                    'variant' => ['id' => $line->productVariant?->id, 'sku' => $line->productVariant?->sku, 'label' => $line->productVariant?->label, 'product_name' => $line->productVariant?->product?->name],
                    'warehouse' => $line->warehouse?->only(['id', 'name', 'code']), 'suggested_supplier' => $line->suggestedSupplier?->only(['id', 'name']),
                    'purchase_order' => $line->purchaseOrderLine?->purchaseOrder ? $line->purchaseOrderLine->purchaseOrder->only(['id', 'purchase_order_number']) + ['status' => $line->purchaseOrderLine->purchaseOrder->status->value] : null,
                ])->values(),
            ],
            // PUR-04 T06: purchasing attachments (live-only); writes need procurement.attachments.manage and the document's store.
            'attachments' => app(SandboxContext::class)->isSandbox() ? ['items' => [], 'can_manage' => false] : [
                'items' => app(ProcurementAttachmentLister::class)->for($organization, 'purchase_request', (int) $purchaseRequest->id),
                'can_manage' => $request->user()->hasPermission($organization, 'procurement.attachments.manage')
                    && (int) $request->user()->active_store_id === (int) $purchaseRequest->store_id
                    && $request->user()->storeMemberships()->where('store_id', $purchaseRequest->store_id)->exists(),
                'upload_url' => '/procurement/attachments/purchase_request/'.$purchaseRequest->id,
            ],
            'suppliers' => $canConvert ? Supplier::query()->where('organization_id', $organization->getKey())->where('active', true)->orderBy('name')->get(['id', 'name']) : [],
            'can' => [
                // Conversion acts in the request's store (D-A2): it must be the active store.
                'convert' => $canConvert && (int) $request->user()->active_store_id === (int) $purchaseRequest->store_id
                    && $request->user()->storeMemberships()->where('store_id', $purchaseRequest->store_id)->exists()
                    && $purchaseRequest->status !== PurchaseRequestStatus::Cancelled && $purchaseRequest->lines->contains(fn ($line) => $line->purchase_order_line_id === null),
                'cancel' => $purchaseRequest->status === PurchaseRequestStatus::Open && $purchaseRequest->lines->every(fn ($line) => $line->purchase_order_line_id === null),
            ],
        ]);
    }

    public function storeRequest(Request $request, ActiveTenantContext $context, CreatePurchaseRequestAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        $data = $request->validate([
            'source' => ['required', Rule::enum(PurchaseRequestSource::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_variant_id' => ['required', 'integer'],
            'lines.*.warehouse_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999999'],
            'lines.*.suggested_supplier_id' => ['nullable', 'integer'],
            'lines.*.replenishment_rule_id' => ['nullable', 'integer'],
        ]);
        $purchaseRequest = $action->execute($request->user(), $organization, [...$data, 'store_id' => (int) $context->store()?->getKey()]);

        return redirect()->route('procurement.purchase-requests.show', $purchaseRequest)->with('success', "Demande d’achat {$purchaseRequest->request_number} créée.");
    }

    public function convertRequest(Request $request, ActiveTenantContext $context, PurchaseRequest $purchaseRequest, ConvertPurchaseRequestAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        abort_unless((int) $purchaseRequest->organization_id === (int) $organization->getKey(), 404);
        $data = $request->validate(['suppliers' => ['nullable', 'array'], 'suppliers.*' => ['nullable', 'integer'], 'expected_delivery_date' => ['nullable', 'date_format:Y-m-d']]);
        $created = $action->execute($request->user(), $purchaseRequest, $data);

        if ($created->count() === 1) {
            return redirect()->route('procurement.purchase-orders.show', $created->first())->with('success', 'Brouillon de commande fournisseur créé.');
        }

        return back()->with('success', $created->isEmpty() ? 'Demande déjà convertie.' : "{$created->count()} brouillons de commande fournisseur créés (un par fournisseur).");
    }

    public function cancelRequest(Request $request, ActiveTenantContext $context, PurchaseRequest $purchaseRequest, CancelPurchaseRequestAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        abort_unless((int) $purchaseRequest->organization_id === (int) $organization->getKey(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $action->execute($request->user(), $purchaseRequest, $data['reason']);

        return back()->with('success', 'Demande d’achat annulée.');
    }

    private function organization(Request $request, ActiveTenantContext $context): Organization
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        $user = $request->user();
        abort_unless($user->hasPermission($organization, 'procurement.view')
            && ($user->hasPermission($organization, 'procurement.replenishment.manage') || $user->hasPermission($organization, 'procurement.orders.create')), 403);

        return $organization;
    }

    /** @return array<string, list<mixed>> */
    private function ruleRules(): array
    {
        $quantity = ['required', 'numeric', 'min:0', 'max:999999999999999'];

        return [
            'warehouse_id' => ['required', 'integer'], 'product_variant_id' => ['required', 'integer'],
            'min_quantity' => $quantity, 'max_quantity' => $quantity,
            'preferred_supplier_id' => ['nullable', 'integer'], 'active' => ['nullable', 'boolean'],
        ];
    }
}
