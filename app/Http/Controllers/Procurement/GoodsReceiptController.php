<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\Receipts\ResolveSupplierQuarantineAction;
use App\Actions\Procurement\Receipts\ReverseGoodsReceiptAction;
use App\Enums\GoodsReceiptStatus;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\DocumentPdfService;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** PUR-05 T02/T07: goods receipts (one delivery, several lines) of a purchase order. Live-only. */
class GoodsReceiptController extends Controller
{
    public function store(Request $request, PurchaseOrder $purchaseOrder, PostGoodsReceiptAction $action): RedirectResponse
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $this->authorize('receive', $purchaseOrder);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'supplier_delivery_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'client_operation_id' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:'.PostGoodsReceiptAction::MAX_LINES],
            'lines.*.purchase_order_line_id' => ['required', 'integer'],
            'lines.*.accepted_quantity' => ['nullable', 'numeric', 'gte:0', 'max:999999999999999'],
            'lines.*.quarantine_quantity' => ['nullable', 'numeric', 'gte:0', 'max:999999999999999'],
            'lines.*.rejected_quantity' => ['nullable', 'numeric', 'gte:0', 'max:999999999999999'],
            'lines.*.rejection_reason' => ['nullable', 'string', 'max:1000'],
            'lines.*.note' => ['nullable', 'string', 'max:1000'],
            'lines.*.expected_received_quantity' => ['nullable', 'numeric', 'gte:0'],
            'lines.*.purchase_substitution_id' => ['nullable', 'integer'],
        ]);
        $warehouse = Warehouse::query()->where('organization_id', $purchaseOrder->organization_id)->whereKey($data['warehouse_id'])->firstOrFail();
        $receipt = $action->execute($request->user(), $purchaseOrder, $warehouse, $data);

        return redirect()->route('procurement.goods-receipts.show', $receipt)->with('success', "Réception {$receipt->receipt_number} enregistrée.");
    }

    public function show(Request $request, ActiveTenantContext $context, int $goodsReceipt): Response
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        $receipt = GoodsReceipt::query()->where('organization_id', $organization->getKey())->whereKey($goodsReceipt)
            ->with(['purchaseOrder.supplier:id,name', 'warehouse:id,name,code', 'store:id,name', 'postedBy:id,name', 'reversedBy:id,name', 'createdBy:id,name',
                'lines.orderedVariant:id,product_id,sku,label', 'lines.orderedVariant.product:id,name',
                'lines.receivedVariant:id,product_id,sku,label', 'lines.receivedVariant.product:id,name', 'lines.purchaseOrderLine:id,position,quantity,received_quantity,closed_quantity'])
            ->firstOrFail();
        $this->authorize('view', $receipt->purchaseOrder);
        $user = $request->user();
        $held = DB::table('inventory_condition_movements')->where('organization_id', $organization->getKey())
            ->whereIn('goods_receipt_line_id', $receipt->lines->pluck('id')->all())->groupBy('goods_receipt_line_id')
            ->selectRaw('goods_receipt_line_id, SUM(quantity) as qty')->pluck('qty', 'goods_receipt_line_id');
        $member = (int) $user->active_store_id === (int) $receipt->store_id && $user->storeMemberships()->where('store_id', $receipt->store_id)->exists();
        $posted = $receipt->status === GoodsReceiptStatus::Posted;

        return Inertia::render('Procurement/GoodsReceipts/Show', [
            'receipt' => [
                'id' => $receipt->id, 'receipt_number' => $receipt->receipt_number, 'status' => $receipt->status->value,
                'received_on' => $receipt->received_on?->toDateString(), 'supplier_delivery_reference' => $receipt->supplier_delivery_reference,
                'notes' => $receipt->notes, 'store' => $receipt->store?->name,
                'warehouse' => $receipt->warehouse ? ['id' => $receipt->warehouse->id, 'name' => $receipt->warehouse->name, 'code' => $receipt->warehouse->code] : null,
                'purchase_order' => ['id' => $receipt->purchaseOrder->id, 'number' => $receipt->purchaseOrder->purchase_order_number, 'supplier' => $receipt->purchaseOrder->supplier?->name],
                'posted_at' => $receipt->posted_at?->toIso8601String(), 'posted_by' => $receipt->postedBy?->name,
                'reversed_at' => $receipt->reversed_at?->toIso8601String(), 'reversed_by' => $receipt->reversedBy?->name, 'reversal_reason' => $receipt->reversal_reason,
                'lines' => $receipt->lines->map(fn (GoodsReceiptLine $line) => [
                    'id' => $line->id, 'position' => $line->position, 'purchase_order_line_id' => $line->purchase_order_line_id,
                    'purchase_order_line_position' => $line->purchaseOrderLine?->position,
                    'ordered' => $this->variant($line->orderedVariant), 'received' => $this->variant($line->receivedVariant),
                    'substituted' => (int) $line->ordered_variant_id !== (int) $line->received_variant_id,
                    'accepted_quantity' => InventoryQuantity::normalize((string) $line->accepted_quantity),
                    'quarantine_quantity' => InventoryQuantity::normalize((string) $line->quarantine_quantity),
                    'rejected_quantity' => InventoryQuantity::normalize((string) $line->rejected_quantity),
                    'rejection_reason' => $line->rejection_reason, 'note' => $line->note,
                    'quarantine_held' => InventoryQuantity::normalize((string) ($held[$line->id] ?? '0')),
                ])->values(),
            ],
            'can' => [
                'reverse' => $posted && $member && $user->hasPermission($organization, 'procurement.receipts.reverse'),
                'resolve_quarantine' => $posted && $member && $user->hasPermission($organization, 'procurement.receive'),
                'write_off' => $posted && $member && $user->hasPermission($organization, 'procurement.receive') && $user->hasPermission($organization, 'inventory.adjust'),
                'download_pdf' => true,
                'create_return' => $posted && $member && $user->hasPermission($organization, 'procurement.returns.manage'),
            ],
        ]);
    }

    public function pdf(Request $request, ActiveTenantContext $context, int $goodsReceipt, DocumentPdfService $documents): HttpResponse
    {
        $receipt = $this->receiptOrFail($context, $goodsReceipt);
        try {
            $document = $documents->goodsReceipt($receipt);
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

    public function reverse(Request $request, ActiveTenantContext $context, int $goodsReceipt, ReverseGoodsReceiptAction $action): RedirectResponse
    {
        $receipt = $this->receiptOrFail($context, $goodsReceipt);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $action->execute($request->user(), $receipt, $data['reason']);

        return back()->with('success', "Réception {$receipt->receipt_number} annulée.");
    }

    public function resolveQuarantine(Request $request, ActiveTenantContext $context, int $goodsReceipt, int $line, ResolveSupplierQuarantineAction $action): RedirectResponse
    {
        $receipt = $this->receiptOrFail($context, $goodsReceipt);
        $receiptLine = GoodsReceiptLine::query()->where('organization_id', $receipt->organization_id)->where('goods_receipt_id', $receipt->getKey())->whereKey($line)->firstOrFail();
        $data = $request->validate([
            'decision' => ['required', Rule::in(ResolveSupplierQuarantineAction::DECISIONS)],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999999'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'operation_key' => ['required', 'uuid'],
        ]);
        $action->execute($request->user(), $receiptLine, $data['decision'], $data['quantity'], $data['reason'] ?? null, $data['operation_key']);

        return back()->with('success', 'Quarantaine mise à jour.');
    }

    private function receiptOrFail(ActiveTenantContext $context, int $goodsReceipt): GoodsReceipt
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $receipt = GoodsReceipt::query()->where('organization_id', $context->organizationOrFail()->getKey())->whereKey($goodsReceipt)->with('purchaseOrder')->firstOrFail();
        $this->authorize('view', $receipt->purchaseOrder);

        return $receipt;
    }

    /** @return array{id: int, sku: ?string, label: ?string, product: ?string}|null */
    private function variant($variant): ?array
    {
        return $variant === null ? null : ['id' => (int) $variant->id, 'sku' => $variant->sku, 'label' => $variant->label, 'product' => $variant->product?->name];
    }
}
