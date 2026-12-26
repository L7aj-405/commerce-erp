<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Finance\SendSupplierCreditNoteDocumentAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\Procurement\Returns\DecideSupplierCreditNoteAction;
use App\Actions\Procurement\Returns\SaveSupplierCreditNoteDraftAction;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierCreditNoteStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SupplierReturnResolution;
use App\Enums\SupplierReturnStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Finance\Concerns\SendsSupplierDocumentEmail;
use App\Models\FinanceObligation;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditAllocation;
use App\Models\SupplierCreditNote;
use App\Models\SupplierCreditNoteLine;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\ActiveTenantContext;
use App\Services\DocumentPdfService;
use App\Services\Finance\FinanceInstrumentCommitmentService;
use App\Services\Finance\FinanceObligationCalculator;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\OrganizationOutboundMailService;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoices\SupplierInvoiceSettings;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** PUR-07 T05/T06: supplier credit notes (AVF-). Live only; reading needs supplier_invoices.view and membership of the store. */
class SupplierCreditNoteController extends Controller implements HasMiddleware
{
    use SendsSupplierDocumentEmail;

    /** Σ active allocations of the outer credit note. */
    private const ALLOCATED_SQL = '(select coalesce(sum(a.amount), 0) from supplier_credit_allocations a where a.organization_id = supplier_credit_notes.organization_id and a.supplier_credit_note_id = supplier_credit_notes.id and a.reversed_at is null)';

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
            'status' => ['nullable', Rule::enum(SupplierCreditNoteStatus::class)],
            'supplier_id' => ['nullable', 'integer'],
            'allocation' => ['nullable', Rule::in(['none', 'partial', 'full'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $notes = SupplierCreditNote::query()->where('organization_id', $organization->getKey())
            ->whereIn('store_id', $this->stores->visibleStoreIds($request->user(), $organization))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, $id) => $query->where('supplier_id', $id))
            // The allocation state only means something for an approved credit.
            ->when($filters['allocation'] ?? null, function (Builder $query, string $state) {
                $query->where('status', SupplierCreditNoteStatus::Approved->value)->whereRaw(match ($state) {
                    'none' => self::ALLOCATED_SQL.' = 0',
                    'partial' => self::ALLOCATED_SQL.' > 0 and '.self::ALLOCATED_SQL.' < supplier_credit_notes.total_ttc',
                    'full' => self::ALLOCATED_SQL.' >= supplier_credit_notes.total_ttc',
                });
            })
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';
                $query->where(fn (Builder $q) => $q->where('internal_number', 'like', $like)->orWhere('credit_note_number', 'like', $like)
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', $like)));
            })
            ->with(['supplier:id,name', 'store:id,name'])
            ->orderByDesc('credit_note_date')->orderByDesc('id')
            ->paginate(20)->withQueryString();
        $allocated = DB::table('supplier_credit_allocations')->where('organization_id', $organization->getKey())
            ->whereIn('supplier_credit_note_id', collect($notes->items())->map->getKey()->all())->whereNull('reversed_at')
            ->get(['supplier_credit_note_id', 'amount'])->groupBy('supplier_credit_note_id')
            ->map(fn (Collection $rows) => $rows->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->amount), '0'));
        $notes->through(function (SupplierCreditNote $note) use ($allocated) {
            $used = Decimal::normalize($allocated[$note->id] ?? '0');

            return [
                'id' => $note->id, 'internal_number' => $note->internal_number, 'credit_note_number' => $note->credit_note_number,
                'credit_note_date' => $note->credit_note_date?->toDateString(), 'supplier' => $note->supplier?->name, 'store' => $note->store?->name,
                'status' => $note->status->value, 'currency_code' => $note->currency_code, 'total_ttc' => (string) $note->total_ttc,
                'allocated' => $used, 'allocation_state' => $this->allocationState($note, $used),
            ];
        });
        $user = $request->user();

        return Inertia::render('Finance/SupplierCreditNotes/Index', [
            'creditNotes' => $notes,
            'filters' => ['status' => $filters['status'] ?? null, 'supplier_id' => $filters['supplier_id'] ?? null, 'allocation' => $filters['allocation'] ?? null, 'search' => $filters['search'] ?? null],
            'suppliers' => Supplier::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']),
            'can' => ['create' => $this->activeStoreId($user) !== null && $user->hasPermission($organization, 'supplier_credit_notes.manage')
                && app(SupplierInvoiceSettings::class)->enabledFor($organization)],
        ]);
    }

    public function create(Request $request): Response
    {
        // Creation follows the supplier-invoice activation policy (Block C closure of Block B).
        abort_unless(app(SupplierInvoiceSettings::class)->enabledFor($this->viewableOrganization($request)), 404);

        return $this->form($request, null);
    }

    public function edit(Request $request, int $supplierCreditNote): Response
    {
        $note = $this->find($request, $supplierCreditNote);
        abort_unless($note->status === SupplierCreditNoteStatus::Draft, 404);
        abort_unless(app(SupplierInvoiceSettings::class)->enabledFor($this->context->organizationOrFail()), 404);

        return $this->form($request, $note);
    }

    public function store(Request $request, SaveSupplierCreditNoteDraftAction $action): RedirectResponse
    {
        $note = $action->execute($request->user(), $this->context->organizationOrFail(), $this->input($request));

        return redirect()->route('finance.supplier-credit-notes.show', $note->id)->with('success', "Avoir {$note->internal_number} enregistré en brouillon.");
    }

    public function update(Request $request, int $supplierCreditNote, SaveSupplierCreditNoteDraftAction $action): RedirectResponse
    {
        $existing = $this->find($request, $supplierCreditNote);
        $note = $action->execute($request->user(), $existing->organization, $this->input($request), $existing);

        return redirect()->route('finance.supplier-credit-notes.show', $note->id)->with('success', 'Brouillon mis à jour.');
    }

    public function approve(Request $request, int $supplierCreditNote, DecideSupplierCreditNoteAction $action): RedirectResponse
    {
        $data = $request->validate(['row_version' => ['required', 'integer']]);
        $action->approve($request->user(), $this->find($request, $supplierCreditNote), (int) $data['row_version']);

        return back()->with('success', 'Avoir approuvé.');
    }

    public function void(Request $request, int $supplierCreditNote, DecideSupplierCreditNoteAction $action): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $action->void($request->user(), $this->find($request, $supplierCreditNote), $data['reason']);

        return back()->with('success', 'Avoir annulé.');
    }

    public function allocate(Request $request, int $supplierCreditNote, AllocateSupplierCreditAction $action): RedirectResponse
    {
        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1', 'max:100'],
            'allocations.*.obligation_id' => ['required', 'integer'],
            'allocations.*.amount' => ['required', 'string', 'max:30'],
        ]);
        $action->allocate($request->user(), $this->find($request, $supplierCreditNote), array_values($data['allocations']));

        return back()->with('success', 'Avoir imputé.');
    }

    public function reverseAllocation(Request $request, int $supplierCreditNote, int $allocation, AllocateSupplierCreditAction $action): RedirectResponse
    {
        $note = $this->find($request, $supplierCreditNote);
        $row = SupplierCreditAllocation::query()->where('organization_id', $note->organization_id)->where('supplier_credit_note_id', $note->getKey())->whereKey($allocation)->firstOrFail();
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $action->reverse($request->user(), $row, $data['reason']);

        return back()->with('success', 'Imputation annulée.');
    }

    /** Historical access: stays available when supplier invoices are disabled. */
    public function pdf(Request $request, int $supplierCreditNote, DocumentPdfService $documents): HttpResponse
    {
        $note = $this->find($request, $supplierCreditNote);
        try {
            $document = $documents->supplierCreditNote($note);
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

    public function send(Request $request, int $supplierCreditNote, SendSupplierCreditNoteDocumentAction $action): RedirectResponse
    {
        $note = $this->find($request, $supplierCreditNote);
        $data = $request->validate($this->emailRules());

        return $this->sendDocumentEmail(fn () => $action->execute($request->user(), $note, $data, $data['subject'] ?? null, $data['message'] ?? null));
    }

    public function show(
        Request $request,
        int $supplierCreditNote,
        AllocateSupplierCreditAction $allocations,
        FinanceObligationCalculator $calculator,
        FinanceInstrumentCommitmentService $commitments,
        SupplierInvoiceSettings $settings,
    ): Response {
        $note = $this->find($request, $supplierCreditNote);
        $note->load(['supplier:id,name,email', 'store', 'purchaseOrder:id,purchase_order_number', 'supplierReturn:id,return_number', 'supplierInvoice:id,internal_number',
            'createdBy:id,name', 'approvedBy:id,name', 'lines.productVariant:id,product_id,sku,label', 'lines.productVariant.product:id,name',
            'allocations.obligation:id,obligation_number,due_date,store_id']);
        $user = $request->user();
        $organization = $note->organization;
        $orgId = (int) $organization->getKey();
        $allocated = $allocations->allocated($orgId, (int) $note->getKey());
        $available = Decimal::subtract((string) $note->total_ttc, $allocated);
        $act = $this->activeStoreId($user) === (int) $note->store_id;
        $approved = $note->status === SupplierCreditNoteStatus::Approved;
        $canAllocate = $act && $user->hasPermission($organization, 'supplier_credit_notes.allocate');
        $ownEntry = $settings->requireDistinctApprover()
            && in_array((int) $user->getKey(), [(int) $note->created_by_user_id, (int) $note->last_saved_by_user_id], true);
        $mayApprove = $note->status === SupplierCreditNoteStatus::Draft && $act && $user->hasPermission($organization, 'supplier_credit_notes.approve');

        $open = collect();
        if ($approved && $canAllocate && Decimal::compare($available, '0') > 0) {
            $today = Carbon::parse(BusinessTime::today($organization));
            $open = FinanceObligation::query()->where('organization_id', $orgId)->where('supplier_id', $note->supplier_id)
                ->where('currency_code', $note->currency_code)->whereNull('cancelled_at')
                ->where(fn (Builder $q) => $q->whereNull('store_id')->orWhere('store_id', $note->store_id))
                ->orderBy('due_date')->orderBy('id')->get()
                ->map(function (FinanceObligation $obligation) use ($calculator, $commitments, $today) {
                    $remaining = Decimal::subtract($calculator->values($obligation, $today)['remaining'], $commitments->committed($obligation));

                    return ['id' => $obligation->id, 'number' => $obligation->obligation_number, 'due_date' => $obligation->due_date?->toDateString(), 'open' => $remaining];
                })
                ->filter(fn (array $row) => Decimal::compare($row['open'], '0') > 0)->values();
        }

        return Inertia::render('Finance/SupplierCreditNotes/Show', [
            'creditNote' => [
                'id' => $note->id, 'internal_number' => $note->internal_number, 'credit_note_number' => $note->credit_note_number,
                'status' => $note->status->value, 'credit_note_date' => $note->credit_note_date?->toDateString(),
                'supplier' => $note->supplier?->name, 'store' => $note->store?->name,
                'currency_code' => $note->currency_code, 'base_currency' => InventoryCostEngine::baseCurrency(),
                'exchange_rate' => $note->exchange_rate === null ? null : (string) $note->exchange_rate,
                'subtotal_ht' => (string) $note->subtotal_ht, 'total_tva' => (string) $note->total_tva, 'total_ttc' => (string) $note->total_ttc,
                'notes' => $note->notes, 'row_version' => $note->row_version,
                'created_by' => $note->createdBy?->name, 'approved_by' => $note->approvedBy?->name,
                'approved_at' => $note->approved_at?->toIso8601String(), 'voided_at' => $note->voided_at?->toIso8601String(), 'void_reason' => $note->void_reason,
                'purchase_order' => $note->purchaseOrder ? ['id' => $note->purchaseOrder->id, 'number' => $note->purchaseOrder->purchase_order_number] : null,
                'supplier_return' => $note->supplierReturn ? ['id' => $note->supplierReturn->id, 'number' => $note->supplierReturn->return_number] : null,
                'supplier_invoice' => $note->supplierInvoice ? ['id' => $note->supplierInvoice->id, 'number' => $note->supplierInvoice->internal_number] : null,
                'lines' => $note->lines->map(fn (SupplierCreditNoteLine $line) => [
                    'id' => $line->id, 'position' => $line->position, 'kind' => $line->kind->value, 'description' => $line->description,
                    'sku' => $line->productVariant?->sku,
                    'quantity' => (string) $line->quantity, 'unit_price_ht' => (string) $line->unit_price_ht, 'tax_rate_percent' => (string) $line->tax_rate_percent,
                    'line_ht' => (string) $line->line_ht, 'line_ttc' => (string) $line->line_ttc,
                ])->values(),
                'allocations' => $note->allocations->sortBy('id')->map(fn (SupplierCreditAllocation $row) => [
                    'id' => $row->id, 'obligation_number' => $row->obligation?->obligation_number, 'due_date' => $row->obligation?->due_date?->toDateString(),
                    'amount' => (string) $row->amount, 'allocated_on' => $row->allocated_on?->toDateString(),
                    'reversed_at' => $row->reversed_at?->toIso8601String(), 'reversal_reason' => $row->reversal_reason,
                ])->values(),
                'allocated' => $allocated,
                'available' => Decimal::compare($available, '0') > 0 ? $available : '0.0000',
            ],
            'obligations' => $open,
            'email' => [
                'to' => $note->supplier?->email,
                'mail_configured' => app(OrganizationOutboundMailService::class)->isConfigured($organization),
            ],
            'can' => [
                'edit' => $note->status === SupplierCreditNoteStatus::Draft && $act && $user->hasPermission($organization, 'supplier_credit_notes.manage') && $settings->enabledFor($organization),
                'approve' => $mayApprove && ! $ownEntry && $settings->enabledFor($organization),
                'approve_blocked_four_eyes' => $mayApprove && $ownEntry,
                'void' => $note->status !== SupplierCreditNoteStatus::Void && $act && $user->hasPermission($organization, 'supplier_credit_notes.manage'),
                'allocate' => $approved && $canAllocate,
                'send' => $note->approved_at !== null && $user->hasPermission($organization, 'supplier_credit_notes.manage')
                    && $user->storeMemberships()->where('store_id', $note->store_id)->exists(),
            ],
        ]);
    }

    private function viewableOrganization(Request $request): Organization
    {
        $organization = $this->context->organizationOrFail();
        abort_unless($request->user()->hasPermission($organization, 'supplier_invoices.view'), 403);

        return $organization;
    }

    private function find(Request $request, int $id): SupplierCreditNote
    {
        $organization = $this->viewableOrganization($request);
        $note = SupplierCreditNote::query()->where('organization_id', $organization->getKey())->whereKey($id)->with(['organization', 'store'])->firstOrFail();
        abort_unless(in_array((int) $note->store_id, $this->stores->visibleStoreIds($request->user(), $organization), true), 403);

        return $note;
    }

    /** The store the user may write supplier documents in: the active one, when they are a member of it. */
    private function activeStoreId(User $user): ?int
    {
        $storeId = (int) $user->active_store_id;

        return $storeId > 0 && $user->storeMemberships()->where('store_id', $storeId)->exists() ? $storeId : null;
    }

    private function allocationState(SupplierCreditNote $note, string $allocated): ?string
    {
        if ($note->status !== SupplierCreditNoteStatus::Approved) {
            return null;
        }
        if (Decimal::compare($allocated, '0') <= 0) {
            return 'none';
        }

        return Decimal::compare($allocated, (string) $note->total_ttc) >= 0 ? 'full' : 'partial';
    }

    private function input(Request $request): array
    {
        return $request->only(['supplier_id', 'store_id', 'supplier_return_id', 'purchase_order_id', 'supplier_invoice_id', 'credit_note_number',
            'credit_note_date', 'currency_code', 'exchange_rate', 'exchange_rate_date', 'notes', 'row_version', 'lines']);
    }

    /** Net unit price of an order line: unit price less its discount. */
    private function netPrice(?PurchaseOrderLine $line): string
    {
        if ($line === null || $line->unit_price === null) {
            return '';
        }
        $price = (string) $line->unit_price;

        return Decimal::subtract($price, Decimal::percentage($price, (string) ($line->discount_rate ?? '0')));
    }

    private function form(Request $request, ?SupplierCreditNote $note): Response
    {
        $organization = $this->context->organizationOrFail();
        $user = $request->user();
        $storeId = $this->activeStoreId($user);
        abort_unless($storeId !== null && $user->hasPermission($organization, 'supplier_credit_notes.manage'), 403);
        abort_if($note !== null && (int) $note->store_id !== $storeId, 403);
        $orgId = (int) $organization->getKey();

        // Every document offered belongs to the active store: the action refuses any other one.
        $returns = SupplierReturn::query()->where('organization_id', $orgId)->where('store_id', $storeId)
            ->where('status', SupplierReturnStatus::Shipped->value)
            ->with(['purchaseOrder:id,currency_code', 'lines.purchaseOrderLine', 'lines.productVariant:id,product_id,sku,label', 'lines.productVariant.product:id,name'])
            ->orderByDesc('id')->limit(250)->get()
            ->map(fn (SupplierReturn $return) => [
                'id' => $return->id, 'number' => $return->return_number, 'supplier_id' => $return->supplier_id,
                'purchase_order_id' => $return->purchase_order_id, 'currency_code' => $return->purchaseOrder?->currency_code,
                'lines' => $return->lines
                    ->filter(fn (SupplierReturnLine $line) => $line->resolution === SupplierReturnResolution::Credit
                        && Decimal::compare((string) $line->quantity, (string) $line->credited_quantity) > 0)
                    ->map(fn (SupplierReturnLine $line) => [
                        'id' => $line->id, 'purchase_order_line_id' => $line->purchase_order_line_id,
                        'description' => mb_substr(trim(($line->productVariant?->product?->name ?? '').' '.($line->productVariant?->sku ?? '')), 0, 255),
                        'open' => Decimal::subtract((string) $line->quantity, (string) $line->credited_quantity),
                        'unit_price' => $this->netPrice($line->purchaseOrderLine),
                        'tax_rate' => (string) ($line->purchaseOrderLine?->tax_rate ?? '0'),
                    ])->values(),
            ])->filter(fn (array $return) => $return['lines']->isNotEmpty())->values();

        $orders = PurchaseOrder::query()->where('organization_id', $orgId)->where('store_id', $storeId)
            ->whereNotIn('status', [PurchaseOrderStatus::Cancelled->value, PurchaseOrderStatus::Draft->value])
            ->with(['lines.productVariant:id,product_id,sku,label', 'lines.productVariant.product:id,name'])
            ->orderByDesc('id')->limit(250)->get()
            ->map(fn (PurchaseOrder $order) => [
                'id' => $order->id, 'number' => $order->purchase_order_number, 'supplier_id' => $order->supplier_id, 'currency_code' => $order->currency_code,
                'lines' => $order->lines->map(fn (PurchaseOrderLine $line) => [
                    'id' => $line->id, 'product_variant_id' => $line->product_variant_id,
                    'label' => trim($line->position.'. '.($line->productVariant?->product?->name ?? '').' '.($line->productVariant?->sku ?? '')),
                    'quantity' => InventoryQuantity::normalize((string) $line->quantity),
                    'unit_price' => $this->netPrice($line), 'tax_rate' => (string) ($line->tax_rate ?? '0'),
                ])->values(),
            ])->values();

        return Inertia::render('Finance/SupplierCreditNotes/Form', [
            'creditNote' => $note === null ? null : [
                'id' => $note->id, 'internal_number' => $note->internal_number, 'supplier_id' => $note->supplier_id,
                'supplier_return_id' => $note->supplier_return_id, 'purchase_order_id' => $note->purchase_order_id,
                'supplier_invoice_id' => $note->supplier_invoice_id, 'credit_note_number' => $note->credit_note_number,
                'credit_note_date' => $note->credit_note_date?->toDateString(), 'currency_code' => $note->currency_code,
                'exchange_rate' => $note->exchange_rate === null ? null : (string) $note->exchange_rate,
                'exchange_rate_date' => $note->exchange_rate_date?->toDateString(), 'notes' => $note->notes, 'row_version' => $note->row_version,
                'lines' => $note->lines->map(fn (SupplierCreditNoteLine $line) => [
                    'kind' => $line->kind->value, 'description' => $line->description, 'supplier_return_line_id' => $line->supplier_return_line_id,
                    'purchase_order_line_id' => $line->purchase_order_line_id, 'product_variant_id' => $line->product_variant_id,
                    'quantity' => (string) $line->quantity, 'unit_price_ht' => (string) $line->unit_price_ht, 'tax_rate_percent' => (string) $line->tax_rate_percent,
                ])->values(),
            ],
            'prefill' => $note === null ? $this->prefill($request, $organization, $storeId) : null,
            'suppliers' => Supplier::query()->where('organization_id', $orgId)->where('active', true)->orderBy('name')->get(['id', 'name', 'default_currency_code']),
            'store' => Store::query()->where('organization_id', $orgId)->whereKey($storeId)->first(['id', 'name']),
            'returns' => $returns,
            'orders' => $orders,
            'taxRates' => TaxRate::query()->where('organization_id', $orgId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'rate'])
                ->map(fn (TaxRate $rate) => ['id' => $rate->id, 'name' => $rate->name, 'rate' => (string) $rate->rate])->values(),
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'today' => BusinessTime::today($organization),
        ]);
    }

    /** @return array<string, int|string|null> header defaults from ?supplier_return= / ?purchase_order= / ?supplier_invoice= */
    private function prefill(Request $request, Organization $organization, int $storeId): array
    {
        $prefill = ['supplier_id' => null, 'supplier_return_id' => null, 'purchase_order_id' => null, 'supplier_invoice_id' => null, 'currency_code' => null];
        $find = function (string $model, string $key) use ($request, $organization, $storeId) {
            $id = (int) $request->query($key, 0);

            return $id > 0 ? $model::query()->where('organization_id', $organization->getKey())->where('store_id', $storeId)->whereKey($id)->firstOrFail() : null;
        };
        if ($return = $find(SupplierReturn::class, 'supplier_return')) {
            abort_unless($return->status === SupplierReturnStatus::Shipped, 404);

            return ['supplier_id' => $return->supplier_id, 'supplier_return_id' => $return->id, 'purchase_order_id' => $return->purchase_order_id,
                'currency_code' => $return->purchaseOrder?->currency_code] + $prefill;
        }
        if ($invoice = $find(SupplierInvoice::class, 'supplier_invoice')) {
            abort_unless($invoice->status === SupplierInvoiceStatus::Approved, 404);

            return ['supplier_id' => $invoice->supplier_id, 'supplier_invoice_id' => $invoice->id, 'purchase_order_id' => $invoice->purchase_order_id,
                'currency_code' => $invoice->currency_code] + $prefill;
        }
        if ($order = $find(PurchaseOrder::class, 'purchase_order')) {
            return ['supplier_id' => $order->supplier_id, 'purchase_order_id' => $order->id, 'currency_code' => $order->currency_code] + $prefill;
        }

        return $prefill;
    }
}
