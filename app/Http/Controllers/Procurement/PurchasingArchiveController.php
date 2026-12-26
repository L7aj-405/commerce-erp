<?php

namespace App\Http\Controllers\Procurement;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\Supplier;
use App\Models\SupplierCommunication;
use App\Models\SupplierConsultation;
use App\Policies\PurchaseOrderPolicy;
use App\Services\ActiveTenantContext;
use App\Services\Procurement\SupplierCommunicationLog;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** PUR-04 T05/T07: Achats › Archive — issued purchase-order revisions and sendings, within the D-A2 store scope. Live-only. */
class PurchasingArchiveController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context, SupplierCommunicationLog $log): Response
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        abort_unless($request->user()->hasPermission($organization, 'procurement.view'), 403);
        $filters = $request->validate([
            'kind' => ['nullable', Rule::in(['revisions', 'communications'])],
            'supplier_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $kind = $filters['kind'] ?? 'revisions';
        $organizationId = $organization->getKey();
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);
        $supplierId = $filters['supplier_id'] ?? null;
        // The dates are calendar days of the organisation's timezone; instants are stored in UTC.
        $from = isset($filters['from']) ? BusinessTime::localToUtc($organization, $filters['from']) : null;
        $until = isset($filters['to']) ? BusinessTime::localToUtc($organization, $filters['to'])->addDay() : null;

        $orders = fn () => PurchaseOrder::query()->where('organization_id', $organizationId)
            ->when($storeIds !== null, fn ($query) => $query->whereIn('store_id', $storeIds));

        if ($kind === 'revisions') {
            $rows = PurchaseOrderRevision::query()->where('organization_id', $organizationId)
                ->whereIn('purchase_order_id', $orders()->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))->select('id'))
                ->when($from, fn ($query) => $query->where('issued_at', '>=', $from))
                ->when($until, fn ($query) => $query->where('issued_at', '<', $until))
                ->with(['purchaseOrder.supplier:id,name', 'purchaseOrder.store:id,name', 'issuedBy:id,name'])
                ->orderByDesc('issued_at')->orderByDesc('id')->paginate(25)->withQueryString()
                ->through(fn (PurchaseOrderRevision $revision) => [
                    'id' => $revision->id,
                    'purchase_order_id' => $revision->purchase_order_id,
                    'purchase_order_number' => $revision->purchaseOrder?->purchase_order_number,
                    'revision_number' => $revision->revision_number,
                    'issued_at' => $revision->issued_at?->toIso8601String(),
                    'issued_by' => $revision->issuedBy?->name,
                    'supplier' => $revision->purchaseOrder?->supplier?->name,
                    'store' => $revision->purchaseOrder?->store?->name,
                    'pdf_url' => route('procurement.purchase-orders.revisions.pdf', [$revision->purchase_order_id, $revision->revision_number]),
                ]);
        } else {
            $consultations = SupplierConsultation::query()->where('organization_id', $organizationId)
                ->when($storeIds !== null, fn ($query) => $query->whereIn('store_id', $storeIds));
            $rows = SupplierCommunication::query()->where('organization_id', $organizationId)
                ->where(fn ($query) => $query
                    ->where(fn ($group) => $group->where('document_type', 'purchase_order')->whereIn('document_id', $orders()->select('id')))
                    ->orWhere(fn ($group) => $group->where('document_type', 'supplier_consultation')->whereIn('document_id', (clone $consultations)->select('id'))))
                ->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))
                ->when($from, fn ($query) => $query->where('occurred_at', '>=', $from))
                ->when($until, fn ($query) => $query->where('occurred_at', '<', $until))
                ->with(['sentBy:id,name', 'supplier:id,name'])
                ->orderByDesc('occurred_at')->orderByDesc('id')->paginate(25)->withQueryString();

            $ids = fn (string $type) => collect($rows->items())->where('document_type', $type)->pluck('document_id')->unique()->all();
            $orderRows = $orders()->whereKey($ids('purchase_order'))->with('store:id,name')->get()->keyBy('id');
            $consultationRows = (clone $consultations)->whereKey($ids('supplier_consultation'))->with('store:id,name')->get()->keyBy('id');

            $rows->through(function (SupplierCommunication $row) use ($log, $orderRows, $consultationRows) {
                $isOrder = $row->document_type === 'purchase_order';
                $document = $isOrder ? $orderRows->get($row->document_id) : $consultationRows->get($row->document_id);

                return [
                    ...$log->row($row),
                    'document_type' => $row->document_type,
                    'document_id' => (int) $row->document_id,
                    'document_number' => $isOrder ? $document?->purchase_order_number : $document?->consultation_number,
                    'store' => $document?->store?->name,
                    'pdf_url' => $isOrder
                        ? ($row->revision_number === null ? null : route('procurement.purchase-orders.revisions.pdf', [$row->document_id, $row->revision_number]))
                        : route('procurement.consultations.pdf', array_filter(['consultation' => $row->document_id, 'supplier_id' => $row->supplier_id])),
                ];
            });
        }

        return Inertia::render('Procurement/Archive/Index', [
            'rows' => $rows,
            'kind' => $kind,
            'filters' => $filters,
            'suppliers' => Supplier::query()->where('organization_id', $organizationId)->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
