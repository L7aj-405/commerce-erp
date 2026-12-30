<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\Returns\CancelSupplierReturnAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierReturnResolution;
use App\Enums\SupplierReturnStatus;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceiptLine;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\DocumentPdfService;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** PUR-07 T05/T06: supplier returns (RF-). Live only; reading needs procurement.view and membership of the return's store. */
class SupplierReturnController extends Controller implements HasMiddleware
{
    private const ORDER_STATUSES = [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received];

    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            abort_if(app(SandboxContext::class)->isSandbox(), 404);

            return $next($request);
        }];
    }

    public function __construct(
        private readonly ActiveTenantContext $context,
        private readonly SupplierInvoiceStoreAccess $stores,
    ) {}

    public function index(Request $request): Response
    {
        $organization = $this->viewableOrganization($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(SupplierReturnStatus::class)],
            'supplier_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $returns = SupplierReturn::query()->where('organization_id', $organization->getKey())
            ->whereIn('store_id', $this->stores->visibleStoreIds($request->user(), $organization))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, $id) => $query->where('supplier_id', $id))
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';
                $query->where(fn (Builder $q) => $q->where('return_number', 'like', $like)
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', $like))
                    ->orWhereHas('purchaseOrder', fn (Builder $p) => $p->where('purchase_order_number', 'like', $like)));
            })
            ->with(['supplier:id,name', 'store:id,name', 'warehouse:id,name', 'purchaseOrder:id,purchase_order_number'])
            ->withCount('lines')
            ->orderByDesc('id')
            ->paginate(20)->withQueryString();
        $returns->through(fn (SupplierReturn $return) => [
            'id' => $return->id, 'return_number' => $return->return_number, 'status' => $return->status->value,
            'return_date' => $return->return_date?->toDateString(), 'supplier' => $return->supplier?->name, 'store' => $return->store?->name,
            'warehouse' => $return->warehouse?->name, 'lines_count' => $return->lines_count,
            'purchase_order' => ['id' => $return->purchase_order_id, 'number' => $return->purchaseOrder?->purchase_order_number],
        ]);

        return Inertia::render('Procurement/SupplierReturns/Index', [
            'returns' => $returns,
            'filters' => ['status' => $filters['status'] ?? null, 'supplier_id' => $filters['supplier_id'] ?? null, 'search' => $filters['search'] ?? null],
            'suppliers' => Supplier::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $organization = $this->viewableOrganization($request);
        $orderId = (int) $request->query('purchase_order', 0);
        if ($orderId <= 0) {
            return redirect()->route('procurement.purchase-orders.index');
        }
        $order = PurchaseOrder::query()->where('organization_id', $organization->getKey())->whereKey($orderId)->firstOrFail();
        abort_unless(in_array($order->status, self::ORDER_STATUSES, true), 404);

        return $this->form($request, $organization, $order, null);
    }

    public function edit(Request $request, int $supplierReturn): Response
    {
        $return = $this->find($request, $supplierReturn);
        abort_unless($return->status === SupplierReturnStatus::Draft, 404);

        return $this->form($request, $return->organization, $return->purchaseOrder, $return);
    }

    public function store(Request $request, SaveSupplierReturnDraftAction $action): RedirectResponse
    {
        $return = $action->execute($request->user(), $this->context->organizationOrFail(), $this->input($request));

        return redirect()->route('procurement.supplier-returns.show', $return->id)->with('success', "Retour {$return->return_number} enregistré en brouillon.");
    }

    public function update(Request $request, int $supplierReturn, SaveSupplierReturnDraftAction $action): RedirectResponse
    {
        $existing = $this->find($request, $supplierReturn);
        $return = $action->execute($request->user(), $existing->organization, $this->input($request), $existing);

        return redirect()->route('procurement.supplier-returns.show', $return->id)->with('success', 'Brouillon mis à jour.');
    }

    public function ship(Request $request, int $supplierReturn, ShipSupplierReturnAction $action): RedirectResponse
    {
        $return = $action->execute($request->user(), $this->find($request, $supplierReturn));

        return back()->with('success', "Retour {$return->return_number} expédié.");
    }

    public function cancel(Request $request, int $supplierReturn, CancelSupplierReturnAction $action): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $return = $action->execute($request->user(), $this->find($request, $supplierReturn), $data['reason'] ?? null);

        return back()->with('success', "Retour {$return->return_number} abandonné.");
    }

    public function show(Request $request, int $supplierReturn): Response
    {
        $return = $this->find($request, $supplierReturn);
        $return->load(['supplier:id,name', 'store', 'warehouse:id,name', 'createdBy:id,name', 'shippedBy:id,name',
            'lines.productVariant:id,product_id,sku,label', 'lines.productVariant.product:id,name', 'lines.purchaseOrderLine:id,position',
            'lines.goodsReceiptLine:id,goods_receipt_id', 'lines.goodsReceiptLine.goodsReceipt:id,receipt_number', 'lines.movement']);
        $user = $request->user();
        $orgId = (int) $return->organization_id;
        $lineIds = $return->lines->modelKeys();
        $creditNotes = $user->hasPermission($return->organization, 'supplier_invoices.view')
            ? SupplierCreditNote::query()->where('organization_id', $orgId)
                ->whereIn('store_id', $this->stores->visibleStoreIds($user, $return->organization))
                ->where(fn (Builder $q) => $q->where('supplier_return_id', $return->getKey())
                    ->orWhereHas('lines', fn (Builder $l) => $l->whereIn('supplier_return_line_id', $lineIds)))
                ->orderBy('id')->get()
            : collect();
        $draft = $return->status === SupplierReturnStatus::Draft;
        $act = $this->activeStoreId($user) === (int) $return->store_id;
        $manage = $act && $user->hasPermission($return->organization, 'procurement.returns.manage');
        $openCredit = $return->lines->contains(fn (SupplierReturnLine $line) => $line->resolution === SupplierReturnResolution::Credit
            && Decimal::compare((string) $line->quantity, (string) $line->credited_quantity) > 0);

        return Inertia::render('Procurement/SupplierReturns/Show', [
            'supplierReturn' => [
                'id' => $return->id, 'return_number' => $return->return_number, 'status' => $return->status->value,
                'return_date' => $return->return_date?->toDateString(), 'reason' => $return->reason,
                'carrier_reference' => $return->carrier_reference, 'notes' => $return->notes,
                'supplier' => $return->supplier?->name, 'store' => $return->store?->name, 'warehouse' => $return->warehouse?->name,
                'purchase_order' => ['id' => $return->purchase_order_id, 'number' => $return->purchaseOrder->purchase_order_number],
                'created_by' => $return->createdBy?->name, 'shipped_by' => $return->shippedBy?->name,
                'shipped_at' => $return->shipped_at?->toIso8601String(), 'cancelled_at' => $return->cancelled_at?->toIso8601String(),
                'lines' => $return->lines->map(fn (SupplierReturnLine $line) => [
                    'id' => $line->id, 'position' => $line->position, 'order_line_position' => $line->purchaseOrderLine?->position,
                    'article' => $this->article($line->productVariant), 'sku' => $line->productVariant?->sku,
                    'source' => $line->source->value, 'resolution' => $line->resolution->value, 'reason' => $line->reason,
                    'quantity' => InventoryQuantity::normalize((string) $line->quantity),
                    'credited_quantity' => InventoryQuantity::normalize((string) $line->credited_quantity),
                    'receipt' => $line->goodsReceiptLine?->goodsReceipt
                        ? ['id' => $line->goodsReceiptLine->goods_receipt_id, 'number' => $line->goodsReceiptLine->goodsReceipt->receipt_number] : null,
                    'movement_url' => $line->movement ? '/inventory/movements?product='.$line->productVariant?->product_id : null,
                ])->values(),
            ],
            'creditNotes' => $creditNotes->map(fn (SupplierCreditNote $note) => [
                'id' => $note->id, 'internal_number' => $note->internal_number, 'credit_note_number' => $note->credit_note_number,
                'status' => $note->status->value, 'total_ttc' => (string) $note->total_ttc, 'currency_code' => $note->currency_code,
            ])->values(),
            'can' => [
                'edit' => $draft && $manage,
                'ship' => $draft && $manage,
                'cancel' => $draft && $manage,
                'create_credit_note' => $return->status === SupplierReturnStatus::Shipped && $openCredit && $act
                    && $user->hasPermission($return->organization, 'supplier_credit_notes.manage'),
                'view_movements' => $user->hasPermission($return->organization, 'inventory.view'),
                'view_credit_notes' => $user->hasPermission($return->organization, 'supplier_invoices.view'),
            ],
        ]);
    }

    public function pdf(Request $request, int $supplierReturn, DocumentPdfService $documents): HttpResponse
    {
        $return = $this->find($request, $supplierReturn);
        try {
            $document = $documents->supplierReturn($return);
        } catch (Throwable $exception) {
            report($exception);
            abort(503, 'Document rendering is temporarily unavailable.');
        }

        return response($document['bytes'], 200, [
            'Content-Type' => $document['mime'],
            'Content-Disposition' => 'inline; filename="'.$document['filename'].'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function viewableOrganization(Request $request): Organization
    {
        $organization = $this->context->organizationOrFail();
        abort_unless($request->user()->hasPermission($organization, 'procurement.view'), 403);

        return $organization;
    }

    private function find(Request $request, int $id): SupplierReturn
    {
        $organization = $this->viewableOrganization($request);
        $return = SupplierReturn::query()->where('organization_id', $organization->getKey())->whereKey($id)->with(['organization', 'store', 'purchaseOrder'])->firstOrFail();
        abort_unless(in_array((int) $return->store_id, $this->stores->visibleStoreIds($request->user(), $organization), true), 403);

        return $return;
    }

    /** The store the user may write supplier documents in: the active one, when they are a member of it. */
    private function activeStoreId(User $user): ?int
    {
        $storeId = (int) $user->active_store_id;

        return $storeId > 0 && $user->storeMemberships()->where('store_id', $storeId)->exists() ? $storeId : null;
    }

    private function input(Request $request): array
    {
        return $request->only(['purchase_order_id', 'warehouse_id', 'return_date', 'reason', 'carrier_reference', 'notes', 'row_version', 'lines']);
    }

    private function article(?ProductVariant $variant): string
    {
        if ($variant === null) {
            return '—';
        }

        return implode(' · ', array_filter([$variant->product?->name, $variant->label])) ?: '#'.$variant->id;
    }

    private function form(Request $request, Organization $organization, PurchaseOrder $order, ?SupplierReturn $return): Response
    {
        $user = $request->user();
        abort_unless($this->activeStoreId($user) === (int) $order->store_id && $user->hasPermission($organization, 'procurement.returns.manage'), 403);
        $orgId = (int) $organization->getKey();
        $order->load(['supplier:id,name', 'store:id,name', 'lines']);
        $lineIds = $order->lines->modelKeys();

        $receiptLines = GoodsReceiptLine::query()->where('goods_receipt_lines.organization_id', $orgId)
            ->join('goods_receipts as r', fn ($join) => $join->on('r.id', '=', 'goods_receipt_lines.goods_receipt_id')->on('r.organization_id', '=', 'goods_receipt_lines.organization_id'))
            ->where('r.purchase_order_id', $order->getKey())->where('r.status', GoodsReceiptStatus::Posted->value)
            ->orderBy('goods_receipt_lines.id')
            ->get(['goods_receipt_lines.*', 'r.warehouse_id as receipt_warehouse_id', 'r.receipt_number']);
        $held = DB::table('inventory_condition_movements')->where('organization_id', $orgId)
            ->whereIn('goods_receipt_line_id', $receiptLines->modelKeys())->groupBy('goods_receipt_line_id')
            ->selectRaw('goods_receipt_line_id, SUM(quantity) as qty')->pluck('qty', 'goods_receipt_line_id');
        $returned = DB::table('supplier_return_lines as l')
            ->join('supplier_returns as r', fn ($join) => $join->on('r.id', '=', 'l.supplier_return_id')->on('r.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $orgId)->whereIn('l.purchase_order_line_id', $lineIds)
            ->where('r.status', SupplierReturnStatus::Shipped->value)->where('l.resolution', SupplierReturnResolution::Credit->value)
            ->get(['l.purchase_order_line_id', 'l.quantity'])
            ->groupBy('purchase_order_line_id')->map(fn ($rows) => $rows->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->quantity), '0'));
        $variants = ProductVariant::query()->where('organization_id', $orgId)
            ->whereKey($order->lines->pluck('product_variant_id')->merge($receiptLines->pluck('received_variant_id'))->filter()->unique()->values()->all())
            ->with('product:id,name')->get(['id', 'product_id', 'sku', 'label'])->keyBy('id');

        $lines = $order->lines->map(function (PurchaseOrderLine $line) use ($receiptLines, $held, $returned, $variants) {
            $receipts = $receiptLines->where('purchase_order_line_id', $line->id);
            $received = InventoryQuantity::normalize((string) ($line->received_quantity ?? '0'));
            $creditReturned = InventoryQuantity::normalize((string) ($returned[$line->id] ?? '0'));
            $returnable = Decimal::subtract($received, $creditReturned);

            return [
                'id' => $line->id, 'position' => $line->position,
                'ordered_variant_id' => $line->product_variant_id,
                'variants' => collect([$line->product_variant_id])->merge($receipts->pluck('received_variant_id'))->filter()->unique()->values()
                    ->map(fn ($id) => ['id' => (int) $id, 'name' => $this->article($variants->get($id)), 'sku' => $variants->get($id)?->sku])->values(),
                'ordered_quantity' => InventoryQuantity::normalize((string) $line->quantity),
                'received_quantity' => $received,
                'returned_quantity' => $creditReturned,
                'returnable_quantity' => Decimal::compare($returnable, '0') > 0 ? $returnable : '0.0000',
                'quarantine' => $receipts->filter(fn ($row) => Decimal::compare((string) ($held[$row->id] ?? '0'), '0') > 0)
                    ->map(fn ($row) => [
                        'goods_receipt_line_id' => (int) $row->id, 'receipt_number' => $row->receipt_number,
                        'warehouse_id' => (int) $row->receipt_warehouse_id, 'variant_id' => (int) $row->received_variant_id,
                        'held' => InventoryQuantity::normalize((string) $held[$row->id]),
                    ])->values(),
            ];
        })->filter(fn (array $line) => Decimal::compare($line['received_quantity'], '0') > 0 || $line['quarantine']->isNotEmpty())->values();

        return Inertia::render('Procurement/SupplierReturns/Form', [
            'order' => [
                'id' => $order->id, 'number' => $order->purchase_order_number, 'supplier' => $order->supplier?->name,
                'store' => $order->store?->name, 'lines' => $lines,
            ],
            'warehouses' => Warehouse::query()->where('organization_id', $orgId)->where('status', WarehouseStatus::Active->value)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'today' => BusinessTime::today($organization),
            'grnLineId' => $return === null ? ((int) $request->query('grn_line', 0) ?: null) : null,
            'supplierReturn' => $return === null ? null : [
                'id' => $return->id, 'return_number' => $return->return_number, 'warehouse_id' => (int) $return->warehouse_id,
                'return_date' => $return->return_date?->toDateString(), 'reason' => $return->reason,
                'carrier_reference' => $return->carrier_reference, 'notes' => $return->notes, 'row_version' => $return->row_version,
                'lines' => $return->lines()->get()->map(fn (SupplierReturnLine $line) => [
                    'purchase_order_line_id' => (int) $line->purchase_order_line_id, 'product_variant_id' => (int) $line->product_variant_id,
                    'source' => $line->source->value, 'goods_receipt_line_id' => $line->goods_receipt_line_id,
                    'quantity' => InventoryQuantity::normalize((string) $line->quantity), 'resolution' => $line->resolution->value,
                    'reason' => $line->reason,
                ])->values(),
            ],
        ]);
    }
}
