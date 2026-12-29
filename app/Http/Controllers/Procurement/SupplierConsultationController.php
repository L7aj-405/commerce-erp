<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\Consultations\AwardSupplierConsultationAction;
use App\Actions\Procurement\Consultations\RecordSupplierQuotationAction;
use App\Actions\Procurement\Consultations\SaveSupplierConsultationAction;
use App\Actions\Procurement\Consultations\TransitionSupplierConsultationAction;
use App\Enums\SupplierConsultationStatus;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationLine;
use App\Models\SupplierQuotation;
use App\Models\SupplierQuotationLine;
use App\Policies\PurchaseOrderPolicy;
use App\Services\ActiveTenantContext;
use App\Services\Procurement\ProcurementAttachmentLister;
use App\Services\Procurement\SupplierCommunicationLog;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PUR-04 T02/T03/T07: Achats › Consultations — list, draft form, answers, comparison grid, award and conversion.
 * Reading needs procurement.view and the store visibility of D-A2; every write goes through an action that checks
 * procurement.consultations.manage and the consultation's store.
 */
class SupplierConsultationController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $this->organization($request, $context);
        $filters = $request->validate(['status' => ['nullable', Rule::enum(SupplierConsultationStatus::class)]]);
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);

        $consultations = SupplierConsultation::query()->where('organization_id', $organization->getKey())
            ->when($storeIds !== null, fn ($query) => $query->whereIn('store_id', $storeIds))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->with(['store:id,name', 'createdBy:id,name'])->withCount(['lines', 'suppliers', 'quotations'])->latest('id')->paginate(20)->withQueryString()
            ->through(fn (SupplierConsultation $consultation) => [
                'id' => $consultation->id, 'consultation_number' => $consultation->consultation_number, 'status' => $consultation->status->value,
                'currency_code' => $consultation->currency_code, 'reply_by' => $consultation->reply_by?->toDateString(),
                'store' => $consultation->store?->only(['id', 'name']), 'created_by' => $consultation->createdBy?->name,
                'line_count' => $consultation->lines_count, 'supplier_count' => $consultation->suppliers_count, 'answer_count' => $consultation->quotations_count,
                'created_at' => $consultation->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Procurement/Consultations/Index', [
            'consultations' => $consultations, 'filters' => $filters,
            'can' => ['create' => $this->canManage($request, $organization) && $context->store() !== null],
        ]);
    }

    public function create(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $this->organization($request, $context);
        abort_unless($this->canManage($request, $organization) && $context->store() !== null, 403);

        return Inertia::render('Procurement/Consultations/Form', ['consultation' => null, ...$this->formProps($organization)]);
    }

    public function store(Request $request, ActiveTenantContext $context, SaveSupplierConsultationAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        $consultation = $action->execute($request->user(), $organization, null, [...$request->validate($this->draftRules()), 'store_id' => (int) $context->store()?->getKey()]);

        return redirect()->route('procurement.consultations.show', $consultation)->with('success', "Consultation {$consultation->consultation_number} créée.");
    }

    public function edit(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation): Response
    {
        $organization = $this->organization($request, $context);
        $this->assertVisible($request, $organization, $consultation);
        abort_unless($this->canManage($request, $organization) && $consultation->status->isOpen(), 403);

        return Inertia::render('Procurement/Consultations/Form', ['consultation' => $this->detail($consultation, withAnswers: false), ...$this->formProps($organization)]);
    }

    public function update(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, SaveSupplierConsultationAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        $this->assertVisible($request, $organization, $consultation);
        $action->execute($request->user(), $organization, $consultation, $request->validate([...$this->draftRules(), 'expected_updated_at' => ['nullable', 'string', 'max:64']]));

        return redirect()->route('procurement.consultations.show', $consultation)->with('success', 'Consultation enregistrée.');
    }

    public function show(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation): Response
    {
        $organization = $this->organization($request, $context);
        $this->assertVisible($request, $organization, $consultation);
        $user = $request->user();
        $manage = $this->canManage($request, $organization) && (int) $user->active_store_id === (int) $consultation->store_id
            && $user->storeMemberships()->where('store_id', $consultation->store_id)->exists();
        $status = $consultation->status;

        return Inertia::render('Procurement/Consultations/Show', [
            'consultation' => $this->detail($consultation, withAnswers: true),
            'suppliers' => $manage ? Supplier::query()->where('organization_id', $organization->getKey())->where('active', true)->orderBy('name')->get(['id', 'name', 'default_currency_code']) : [],
            'today' => BusinessTime::today($organization),
            // PUR-04 T06: purchasing attachments (live-only); writes need procurement.attachments.manage and the document's store.
            'attachments' => app(SandboxContext::class)->isSandbox() ? ['items' => [], 'can_manage' => false] : [
                'items' => app(ProcurementAttachmentLister::class)->for($organization, 'supplier_consultation', (int) $consultation->id),
                'can_manage' => $request->user()->hasPermission($organization, 'procurement.attachments.manage')
                    && (int) $request->user()->active_store_id === (int) $consultation->store_id
                    && $request->user()->storeMemberships()->where('store_id', $consultation->store_id)->exists(),
                'upload_url' => '/procurement/attachments/supplier_consultation/'.$consultation->id,
            ],
            'communications' => app(SupplierCommunicationLog::class)->forDocument($organization, 'supplier_consultation', (int) $consultation->id),
            'can' => [
                'edit' => $manage && $status->isOpen(),
                'send' => $manage && $status === SupplierConsultationStatus::Draft,
                'record' => $manage && $status === SupplierConsultationStatus::Sent,
                'award' => $manage && in_array($status, [SupplierConsultationStatus::Sent, SupplierConsultationStatus::Closed], true),
                'convert' => $manage && $user->hasPermission($organization, 'procurement.orders.create')
                    && in_array($status, [SupplierConsultationStatus::Sent, SupplierConsultationStatus::Closed], true),
                'close' => $manage && $status === SupplierConsultationStatus::Sent,
                'cancel' => $manage && $status->isOpen(),
                'send_documents' => $manage && $user->hasPermission($organization, 'procurement.documents.send') && in_array($status, [SupplierConsultationStatus::Draft, SupplierConsultationStatus::Sent], true),
            ],
        ]);
    }

    public function send(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, TransitionSupplierConsultationAction $action): RedirectResponse
    {
        $this->assertVisible($request, $this->organization($request, $context), $consultation);
        $action->send($request->user(), $consultation);

        return back()->with('success', 'Consultation marquée envoyée.');
    }

    public function close(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, TransitionSupplierConsultationAction $action): RedirectResponse
    {
        $this->assertVisible($request, $this->organization($request, $context), $consultation);
        $action->close($request->user(), $consultation);

        return back()->with('success', 'Consultation clôturée.');
    }

    public function cancel(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, TransitionSupplierConsultationAction $action): RedirectResponse
    {
        $this->assertVisible($request, $this->organization($request, $context), $consultation);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $action->cancel($request->user(), $consultation, $data['reason']);

        return back()->with('success', 'Consultation annulée.');
    }

    public function recordQuotation(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, RecordSupplierQuotationAction $action): RedirectResponse
    {
        $this->assertVisible($request, $this->organization($request, $context), $consultation);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'supplier_reference' => ['nullable', 'string', 'max:100'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'freight_ht' => ['nullable', 'numeric', 'min:0', 'max:999999999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.supplier_consultation_line_id' => ['required', 'integer'],
            'lines.*.available' => ['required', 'boolean'],
            'lines.*.offered_quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999999999'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999999'],
            'lines.*.discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.supplier_sku' => ['nullable', 'string', 'max:100'],
        ]);
        $quotation = $action->execute($request->user(), $consultation, $data);

        return back()->with('success', $quotation->supersedes_quotation_id ? 'Nouvelle réponse enregistrée : elle remplace la précédente.' : 'Réponse fournisseur enregistrée.');
    }

    public function rejectQuotation(Request $request, ActiveTenantContext $context, SupplierQuotation $quotation, RecordSupplierQuotationAction $action): RedirectResponse
    {
        $organization = $this->organization($request, $context);
        abort_unless((int) $quotation->organization_id === (int) $organization->getKey(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $action->reject($request->user(), $quotation, $data['reason']);

        return back()->with('success', 'Réponse rejetée.');
    }

    public function award(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, AwardSupplierConsultationAction $action): RedirectResponse
    {
        $this->assertVisible($request, $this->organization($request, $context), $consultation);
        $data = $request->validate([
            'awards' => ['required', 'array', 'min:1', 'max:200'],
            'awards.*.supplier_consultation_line_id' => ['required', 'integer'],
            'awards.*.supplier_quotation_line_id' => ['nullable', 'integer'],
        ]);
        $action->award($request->user(), $consultation, $data['awards']);

        return back()->with('success', 'Attribution enregistrée.');
    }

    public function convert(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, AwardSupplierConsultationAction $action): RedirectResponse
    {
        $this->assertVisible($request, $this->organization($request, $context), $consultation);
        $data = $request->validate(['expected_delivery_date' => ['nullable', 'date_format:Y-m-d']]);
        $created = $action->convert($request->user(), $consultation, $data);

        if ($created->count() === 1) {
            return redirect()->route('procurement.purchase-orders.show', $created->first())->with('success', 'Brouillon de commande fournisseur créé.');
        }

        return back()->with('success', $created->isEmpty() ? 'Consultation déjà convertie.' : "{$created->count()} brouillons de commande fournisseur créés (un par fournisseur).");
    }

    /** @return array<string, mixed> */
    private function detail(SupplierConsultation $consultation, bool $withAnswers): array
    {
        $consultation->load(['store:id,name', 'createdBy:id,name', 'lines.productVariant:id,product_id,sku,label,status', 'lines.productVariant.product:id,name',
            'suppliers.supplier:id,name,email,phone,default_currency_code']);
        $data = [
            'id' => $consultation->id, 'consultation_number' => $consultation->consultation_number, 'status' => $consultation->status->value,
            'currency_code' => $consultation->currency_code, 'reply_by' => $consultation->reply_by?->toDateString(), 'notes' => $consultation->notes,
            'store' => $consultation->store?->only(['id', 'name']), 'created_by' => $consultation->createdBy?->name,
            'sent_at' => $consultation->sent_at?->toIso8601String(), 'closed_at' => $consultation->closed_at?->toIso8601String(),
            'cancelled_at' => $consultation->cancelled_at?->toIso8601String(), 'cancellation_reason' => $consultation->cancellation_reason,
            'updated_at' => $consultation->updated_at?->toIso8601String(),
            'lines' => $consultation->lines->sortBy('position')->map(fn (SupplierConsultationLine $line) => [
                'id' => $line->id, 'position' => $line->position, 'quantity' => Decimal::normalize((string) $line->quantity), 'note' => $line->note,
                'purchase_request_line_id' => $line->purchase_request_line_id,
                'variant' => ['id' => $line->productVariant?->id, 'sku' => $line->productVariant?->sku, 'label' => $line->productVariant?->label,
                    'product_name' => $line->productVariant?->product?->name, 'active' => $line->productVariant?->status?->value === 'active'],
            ])->values()->all(),
            'suppliers' => $consultation->suppliers->map(fn ($row) => [
                'id' => $row->supplier_id, 'name' => $row->supplier?->name, 'email' => $row->supplier?->email, 'phone' => $row->supplier?->phone,
                'currency_code' => $row->supplier?->default_currency_code, 'sent_at' => $row->sent_at?->toIso8601String(),
            ])->values()->all(),
        ];
        if (! $withAnswers) {
            return $data;
        }

        $quotations = SupplierQuotation::query()->where('organization_id', $consultation->organization_id)->where('supplier_consultation_id', $consultation->getKey())
            ->with(['supplier:id,name', 'recordedBy:id,name', 'lines'])->orderBy('id')->get();
        $quotationLineIds = $quotations->flatMap(fn (SupplierQuotation $q) => $q->lines->modelKeys())->all();
        $converted = $quotationLineIds === [] ? collect() : PurchaseOrderLine::query()->where('organization_id', $consultation->organization_id)
            ->whereIn('supplier_quotation_line_id', $quotationLineIds)->with('purchaseOrder:id,purchase_order_number,status')->get()
            ->filter(fn (PurchaseOrderLine $line) => $line->purchaseOrder?->status?->value !== 'cancelled')->keyBy('supplier_quotation_line_id');

        $data['quotations'] = $quotations->map(fn (SupplierQuotation $q) => [
            'id' => $q->id, 'status' => $q->status->value, 'live' => $q->status->isLive(),
            'supplier' => $q->supplier?->only(['id', 'name']), 'supplier_reference' => $q->supplier_reference,
            'received_on' => $q->received_on?->toDateString(), 'valid_until' => $q->valid_until?->toDateString(), 'currency_code' => $q->currency_code,
            'lead_time_days' => $q->lead_time_days, 'freight_ht' => $q->freight_ht === null ? null : (string) $q->freight_ht, 'notes' => $q->notes,
            'supersedes_quotation_id' => $q->supersedes_quotation_id, 'recorded_by' => $q->recordedBy?->name, 'rejection_reason' => $q->rejection_reason,
            'lines' => $q->lines->map(function (SupplierQuotationLine $line) use ($consultation, $converted) {
                $consultationLine = $consultation->lines->firstWhere('id', $line->supplier_consultation_line_id);
                $quantity = (string) ($line->offered_quantity ?? $consultationLine?->quantity ?? '0');
                $po = $converted->get($line->id)?->purchaseOrder;

                return [
                    'id' => $line->id, 'supplier_consultation_line_id' => $line->supplier_consultation_line_id, 'available' => $line->available,
                    'offered_quantity' => $line->offered_quantity === null ? null : Decimal::normalize((string) $line->offered_quantity),
                    'unit_price' => $line->unit_price === null ? null : (string) $line->unit_price, 'discount_rate' => (string) $line->discount_rate,
                    'tax_rate' => $line->tax_rate === null ? null : (string) $line->tax_rate, 'supplier_sku' => $line->supplier_sku, 'awarded' => $line->awarded,
                    // Net line amount (after discount, before VAT) on the quantity that would be ordered, for the comparison grid.
                    'net_amount' => $line->unit_price === null ? null : (function () use ($quantity, $line) {
                        $gross = Decimal::multiply($quantity, (string) $line->unit_price);

                        return Decimal::subtract($gross, Decimal::percentage($gross, (string) $line->discount_rate)); // same formula as PurchaseOrderTotals::line
                    })(),
                    'purchase_order' => $po ? ['id' => $po->id, 'purchase_order_number' => $po->purchase_order_number] : null,
                ];
            })->values()->all(),
        ])->values()->all();

        return $data;
    }

    /** @return array<string, mixed> */
    private function formProps(Organization $organization): array
    {
        return [
            'suppliers' => Supplier::query()->where('organization_id', $organization->getKey())->where('active', true)->orderBy('name')->get(['id', 'name', 'default_currency_code']),
            'defaultCurrency' => strtoupper((string) config('platform.currency_code', 'MAD')),
        ];
    }

    /** @return array<string, list<mixed>> */
    private function draftRules(): array
    {
        return [
            'currency_code' => ['nullable', 'string', 'size:3'],
            'reply_by' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'supplier_ids' => ['nullable', 'array', 'max:20'],
            'supplier_ids.*' => ['integer'],
            'lines' => ['nullable', 'array', 'max:200'],
            'lines.*.product_variant_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999999'],
            'lines.*.purchase_request_line_id' => ['nullable', 'integer'],
            'lines.*.note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function assertVisible(Request $request, Organization $organization, SupplierConsultation $consultation): void
    {
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);
        abort_unless((int) $consultation->organization_id === (int) $organization->getKey()
            && ($storeIds === null || in_array((int) $consultation->store_id, $storeIds, true)), 404);
    }

    private function canManage(Request $request, Organization $organization): bool
    {
        return $request->user()->hasPermission($organization, 'procurement.consultations.manage');
    }

    private function organization(Request $request, ActiveTenantContext $context): Organization
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        abort_unless($request->user()->hasPermission($organization, 'procurement.view'), 403);

        return $organization;
    }
}
