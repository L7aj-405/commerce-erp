<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\Counts\CancelInventoryCountAction;
use App\Actions\Inventory\Counts\CloseInventoryCountAction;
use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryCountEntry;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\DocumentPdfService;
use App\Services\Inventory\Counts\InventoryCountApprovalPolicy;
use App\Services\Inventory\Counts\InventoryCountSpreadsheet;
use App\Services\Inventory\Counts\InventoryCountVisibility;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * INV-01: physical inventory count sessions (live only). Reading needs inventory.counts.view; every mutation goes through
 * a domain action which checks its own permission and state. C1-6: for a blind session, a member without
 * inventory.counts.manage / .approve never receives snapshot, expected, variance, approval or other counters' data.
 */
class InventoryCountController extends Controller
{
    private const TABS = ['lines', 'entry', 'variances', 'history'];

    public function index(Request $request, ActiveTenantContext $context): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(InventoryCountStatus::class)],
            'warehouse' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $organization->getKey())],
        ]);
        $rows = InventoryCountSession::query()->where('organization_id', $organization->getKey())
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['warehouse'] ?? null, fn (Builder $query, $warehouse) => $query->where('warehouse_id', (int) $warehouse))
            ->with('warehouse:id,name')->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (InventoryCountSession $session) => $this->summary($session));

        return Inertia::render('Inventory/Counts/Index', [
            'rows' => $rows,
            'filters' => $filters,
            'statuses' => array_column(InventoryCountStatus::cases(), 'value'),
            'warehouses' => Warehouse::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']),
            'can' => ['manage' => $user->hasPermission($organization, 'inventory.counts.manage')],
        ]);
    }

    public function create(Request $request, ActiveTenantContext $context): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        abort_unless($user->hasPermission($organization, 'inventory.counts.manage'), 403);

        return $this->form($request, $organization, null);
    }

    public function store(Request $request, ActiveTenantContext $context, SaveInventoryCountDraftAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context);
        $session = $action->execute($user, $organization, $this->draftInput($request));

        return redirect()->route('inventory.counts.show', $session)->with('success', 'Inventaire enregistré.');
    }

    public function edit(Request $request, ActiveTenantContext $context, InventoryCountSession $session): Response
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        abort_unless($user->hasPermission($organization, 'inventory.counts.manage'), 403);
        abort_unless($session->status === InventoryCountStatus::Draft, 404);

        return $this->form($request, $organization, $session);
    }

    public function update(Request $request, ActiveTenantContext $context, InventoryCountSession $session, SaveInventoryCountDraftAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        $action->execute($user, $organization, $this->draftInput($request), $session);

        return redirect()->route('inventory.counts.show', $session)->with('success', 'Inventaire mis à jour.');
    }

    public function show(Request $request, ActiveTenantContext $context, InventoryCountSession $session, InventoryCountApprovalPolicy $policy): Response
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        $session->load(['warehouse:id,name', 'createdBy:id,name', 'startedBy:id,name', 'submittedBy:id,name', 'postedBy:id,name', 'closedBy:id,name', 'cancelledBy:id,name']);
        $blind = InventoryCountVisibility::blind($user, $organization, $session);
        $costs = InventoryCountVisibility::costs($user, $organization);
        $can = $this->can($organization, $user, $session, $blind, $costs);

        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(self::TABS)],
            'line_search' => ['nullable', 'string', 'max:255'],
            'line_status' => ['nullable', Rule::enum(InventoryCountLineStatus::class)],
            'variance' => ['nullable', 'boolean'],
            'found_search' => ['nullable', 'string', 'max:255'],
        ]);
        $tab = $filters['tab'] ?? ($can['count'] && $blind ? 'entry' : 'lines');
        if (($tab === 'variances' && ! $can['variances']) || ($tab === 'entry' && ! $can['count'])) {
            $tab = 'lines';
        }
        // The variance filter would reveal which lines differ: never offered to a blind member.
        $varianceOnly = ! $blind && ($tab === 'variances' ? (bool) ($filters['variance'] ?? true) : (bool) ($filters['variance'] ?? false));

        $query = InventoryCountLine::query()->where('organization_id', $organization->getKey())->where('inventory_count_session_id', $session->getKey());
        $search = trim((string) ($filters['line_search'] ?? ''));
        if ($search !== '') {
            $query->whereHas('productVariant', fn (Builder $variant) => $this->matchVariant($variant, $search));
        }
        if (isset($filters['line_status'])) {
            $status = InventoryCountLineStatus::from($filters['line_status']);
            if ($blind && in_array($status, [InventoryCountLineStatus::Counted, InventoryCountLineStatus::Approved, InventoryCountLineStatus::Posted], true)) {
                // "approved" would reveal a variance: a blind member only distinguishes counted from not counted.
                $query->whereIn('status', ['counted', 'approved', 'posted']);
            } else {
                $query->where('status', $status->value);
            }
        }
        if ($varianceOnly) {
            $query->where(fn (Builder $q) => $q->where('variance_quantity', '!=', 0)->orWhere('status', InventoryCountLineStatus::RecountRequested->value));
        }
        $paginator = $query->with(['productVariant.product:id,name', 'entries.countedBy:id,name', 'approvals.approvedBy:id,name'])
            ->orderBy('id')->paginate($tab === 'entry' ? 20 : 50)->withQueryString();
        $paginator->through(fn (InventoryCountLine $line) => $this->lineRow($line, $session, $user, $blind, $costs, $can, $policy));

        $lines = InventoryCountLine::query()->where('organization_id', $organization->getKey())->where('inventory_count_session_id', $session->getKey());
        $progress = [
            'total' => (clone $lines)->count(),
            'counted' => (clone $lines)->whereNotIn('status', ['pending', 'recount_requested'])->count(),
        ];

        return Inertia::render('Inventory/Counts/Show', [
            'count' => $this->summary($session) + [
                'blind_restricted' => $blind,
                'notes' => $session->notes,
                'row_version' => (int) $session->row_version,
                'cancel_reason' => $session->cancel_reason,
                'archive_sha256' => $can['archive'] ? $session->archive_sha256 : null,
                'warehouse_id' => (int) $session->warehouse_id,
                'history' => $this->history($session),
            ],
            'tab' => $tab,
            'filters' => [
                'line_search' => $search,
                'line_status' => $filters['line_status'] ?? '',
                'variance' => $varianceOnly,
                'found_search' => $filters['found_search'] ?? '',
            ],
            'lines' => $paginator,
            'progress' => $progress,
            'summary' => $blind || $session->status === InventoryCountStatus::Draft || $session->status === InventoryCountStatus::Counting
                ? null : $this->varianceSummary($session, $costs),
            'own_entries' => $tab === 'entry' ? $this->ownEntries($session, $user) : [],
            'found_results' => $tab === 'entry' ? $this->foundResults($organization, $session, trim((string) ($filters['found_search'] ?? ''))) : [],
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'can' => $can,
        ]);
    }

    public function start(Request $request, ActiveTenantContext $context, InventoryCountSession $session, StartInventoryCountAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $action->execute($user, $session, $this->rowVersion($request));

        return $this->back($session, 'Comptage démarré.');
    }

    public function storeEntry(Request $request, ActiveTenantContext $context, InventoryCountSession $session, RecordInventoryCountEntryAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'quantity' => ['required'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $line = $this->line($session, (int) $data['line_id']);
        $action->record($user, $line, (string) $data['quantity'], $data['note'] ?? null);

        return back()->with('success', 'Comptage enregistré.');
    }

    public function voidEntry(Request $request, ActiveTenantContext $context, InventoryCountSession $session, int $entry, RecordInventoryCountEntryAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        $model = InventoryCountEntry::query()->where('organization_id', $organization->getKey())->whereKey($entry)
            ->whereHas('line', fn (Builder $line) => $line->where('inventory_count_session_id', $session->getKey()))->firstOrFail();
        $action->void($user, $model, (string) $request->input('reason', ''));

        return back()->with('success', 'Comptage annulé.');
    }

    public function addFound(Request $request, ActiveTenantContext $context, InventoryCountSession $session, RecordInventoryCountEntryAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $data = $request->validate(['product_variant_id' => ['required', 'integer']]);
        $action->addFoundVariant($user, $session, (int) $data['product_variant_id']);

        return back()->with('success', 'Article ajouté à l’inventaire.');
    }

    public function submit(Request $request, ActiveTenantContext $context, InventoryCountSession $session, SubmitInventoryCountAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $action->execute($user, $session, $this->rowVersion($request));

        return $this->back($session, 'Comptage soumis pour revue.');
    }

    public function recount(Request $request, ActiveTenantContext $context, InventoryCountSession $session, ReviewInventoryCountAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $data = $request->validate(['line_ids' => ['required', 'array'], 'line_ids.*' => ['integer'], 'reason' => ['required', 'string', 'max:500']]);
        $action->requestRecount($user, $session, array_map('intval', $data['line_ids']), $data['reason']);

        return $this->back($session, 'Recomptage demandé.');
    }

    public function approve(Request $request, ActiveTenantContext $context, InventoryCountSession $session, ReviewInventoryCountAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $data = $request->validate(['line_ids' => ['nullable', 'array'], 'line_ids.*' => ['integer'], 'note' => ['nullable', 'string', 'max:500']]);
        $result = $action->approve($user, $session, isset($data['line_ids']) ? array_map('intval', $data['line_ids']) : null, $data['note'] ?? null, $this->rowVersion($request));
        if ($result['approved'] === []) {
            return back()->withErrors(['lines' => 'Aucune ligne ne peut être approuvée par vous (vous les avez comptées ou déjà approuvées).']);
        }

        return back()->with('success', 'Écarts approuvés.');
    }

    public function post(Request $request, ActiveTenantContext $context, InventoryCountSession $session, PostInventoryCountAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        try {
            $action->execute($user, $session, $this->rowVersion($request));
        } catch (ValidationException $e) {
            // The domain message quotes variances: a blind member gets a generic one.
            if (InventoryCountVisibility::blind($user, $organization, $session) && array_key_exists('lines', $e->errors())) {
                throw ValidationException::withMessages(['lines' => 'Comptabilisation impossible. Demandez à un responsable de l’inventaire de vérifier les lignes.']);
            }

            throw $e;
        }

        return $this->back($session, 'Inventaire comptabilisé.');
    }

    public function cancel(Request $request, ActiveTenantContext $context, InventoryCountSession $session, CancelInventoryCountAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $action->execute($user, $session, (string) $request->input('reason', ''));

        return $this->back($session, 'Inventaire annulé.');
    }

    public function close(Request $request, ActiveTenantContext $context, InventoryCountSession $session, CloseInventoryCountAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context, $session);
        $action->execute($user, $session, $this->rowVersion($request));

        return $this->back($session, 'Inventaire clôturé et archivé.');
    }

    /** The archived final report carries variances and cost values: not for blind members nor without product_cost.view. */
    public function archive(Request $request, ActiveTenantContext $context, InventoryCountSession $session): StreamedResponse
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        abort_if(InventoryCountVisibility::blind($user, $organization, $session) || ! InventoryCountVisibility::costs($user, $organization), 403);
        abort_unless($session->status === InventoryCountStatus::Closed && $session->archive_path !== null, 404);
        $disk = Storage::disk(CloseInventoryCountAction::disk());
        abort_unless($disk->exists($session->archive_path), 404);

        return $disk->download($session->archive_path, 'Rapport-inventaire-'.$session->session_number.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function sheet(Request $request, ActiveTenantContext $context, InventoryCountSession $session, string $format, DocumentPdfService $pdf, InventoryCountSpreadsheet $xlsx): HttpResponse|BinaryFileResponse
    {
        [$organization] = $this->guard($request, $context, $session);
        abort_if(in_array($session->status, [InventoryCountStatus::Draft, InventoryCountStatus::Cancelled], true), 404);
        $session->setRelation('organization', $organization);
        $session->load('warehouse');

        return $format === 'xlsx' ? $this->xlsxResponse($xlsx->sheet($session)) : $this->pdfResponse($pdf->inventoryCountSheet($session));
    }

    public function variance(Request $request, ActiveTenantContext $context, InventoryCountSession $session, string $format, DocumentPdfService $pdf, InventoryCountSpreadsheet $xlsx): HttpResponse|BinaryFileResponse
    {
        [$organization, $user] = $this->guard($request, $context, $session);
        abort_if(InventoryCountVisibility::blind($user, $organization, $session), 403);
        abort_if(in_array($session->status, [InventoryCountStatus::Draft, InventoryCountStatus::Cancelled, InventoryCountStatus::Counting], true), 404);
        $costs = InventoryCountVisibility::costs($user, $organization);
        $session->setRelation('organization', $organization);
        $session->load('warehouse');

        return $format === 'xlsx' ? $this->xlsxResponse($xlsx->variance($session, $costs)) : $this->pdfResponse($pdf->inventoryCountVarianceReport($session, $costs));
    }

    /** @return array{0: Organization, 1: User} */
    private function guard(Request $request, ActiveTenantContext $context, ?InventoryCountSession $session = null): array
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission($organization, 'inventory.counts.view'), 403);
        abort_if($session !== null && (int) $session->organization_id !== (int) $organization->getKey(), 404);

        return [$organization, $user];
    }

    private function line(InventoryCountSession $session, int $lineId): InventoryCountLine
    {
        return InventoryCountLine::query()->where('organization_id', $session->organization_id)
            ->where('inventory_count_session_id', $session->getKey())->whereKey($lineId)->firstOrFail();
    }

    private function back(InventoryCountSession $session, string $message): RedirectResponse
    {
        return redirect()->route('inventory.counts.show', $session)->with('success', $message);
    }

    private function rowVersion(Request $request): ?int
    {
        return is_numeric($request->input('row_version')) ? (int) $request->input('row_version') : null;
    }

    private function draftInput(Request $request): array
    {
        $input = $request->only(['warehouse_id', 'mode', 'blind', 'count_date', 'title', 'notes', 'scope', 'row_version']);
        // An emptied title or note arrives as null (ConvertEmptyStringsToNull) and must clear the stored value.
        foreach (['title', 'notes'] as $key) {
            if (array_key_exists($key, $input)) {
                $input[$key] = (string) $input[$key];
            }
        }

        return $input;
    }

    private function form(Request $request, Organization $organization, ?InventoryCountSession $session): Response
    {
        $productSearch = trim((string) $request->query('product_search', ''));
        $selectedProducts = array_values(array_filter(array_map('intval', (array) ($session?->scope['product_ids'] ?? []))));
        $products = fn () => Product::query()->where('organization_id', $organization->getKey())->select(['id', 'name']);

        return Inertia::render('Inventory/Counts/Form', [
            'count' => $session === null ? null : [
                'id' => (int) $session->getKey(),
                'number' => $session->session_number,
                'warehouse_id' => (int) $session->warehouse_id,
                'mode' => $session->mode->value,
                'blind' => (bool) $session->blind,
                'count_date' => $session->count_date->toDateString(),
                'title' => $session->title,
                'notes' => $session->notes,
                'scope' => $session->scope ?? [],
                'row_version' => (int) $session->row_version,
                'products' => $selectedProducts === [] ? [] : $products()->whereIn('id', $selectedProducts)->orderBy('name')->get(),
            ],
            'warehouses' => Warehouse::query()->where('organization_id', $organization->getKey())->where('status', WarehouseStatus::Active->value)->orderBy('name')->get(['id', 'name']),
            'categories' => Category::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']),
            'product_results' => mb_strlen($productSearch) < 2 ? [] : $products()->where('name', 'like', $this->like($productSearch))->orderBy('name')->limit(20)->get(),
            'modes' => array_column(InventoryCountMode::cases(), 'value'),
            'today' => now()->toDateString(),
        ]);
    }

    private function summary(InventoryCountSession $session): array
    {
        return [
            'id' => (int) $session->getKey(),
            'number' => $session->session_number,
            'title' => $session->title,
            'warehouse' => $session->warehouse?->name,
            'mode' => $session->mode->value,
            'blind' => (bool) $session->blind,
            'status' => $session->status->value,
            'count_date' => $session->count_date->toDateString(),
            'line_count' => (int) $session->line_count,
        ];
    }

    private function can(Organization $organization, User $user, InventoryCountSession $session, bool $blind, bool $costs): array
    {
        $has = fn (string $permission) => $user->hasPermission($organization, $permission);
        $status = $session->status;
        $manage = $has('inventory.counts.manage');
        $computed = in_array($status, [InventoryCountStatus::Review, InventoryCountStatus::Approved, InventoryCountStatus::Posted, InventoryCountStatus::Closed], true);

        return [
            'edit' => $manage && $status === InventoryCountStatus::Draft,
            'start' => $manage && $status === InventoryCountStatus::Draft,
            'count' => $has('inventory.counts.count') && $status === InventoryCountStatus::Counting,
            'submit' => $manage && $status === InventoryCountStatus::Counting,
            'recount' => $manage && in_array($status, [InventoryCountStatus::Review, InventoryCountStatus::Approved], true),
            'approve' => $has('inventory.counts.approve') && $status === InventoryCountStatus::Review,
            'post' => $has('inventory.counts.post') && $status === InventoryCountStatus::Approved,
            'cancel' => $manage && in_array($status, [InventoryCountStatus::Draft, InventoryCountStatus::Counting, InventoryCountStatus::Review, InventoryCountStatus::Approved], true),
            'close' => $manage && $status === InventoryCountStatus::Posted,
            'sheet' => ! in_array($status, [InventoryCountStatus::Draft, InventoryCountStatus::Cancelled], true),
            // After a recount request the session is counting again: the reviewer still sees the grid.
            'variances' => ! $blind && ($computed || ($status === InventoryCountStatus::Counting && $session->submitted_at !== null)),
            'reports' => ! $blind && $computed,
            'archive' => $status === InventoryCountStatus::Closed && $session->archive_path !== null && ! $blind && $costs,
            'costs' => $costs && ! $blind,
            'adjust' => in_array($status, [InventoryCountStatus::Posted, InventoryCountStatus::Closed], true) && $has('inventory.adjust'),
        ];
    }

    private function lineRow(InventoryCountLine $line, InventoryCountSession $session, User $user, bool $blind, bool $costs, array $can, InventoryCountApprovalPolicy $policy): array
    {
        $variant = $line->productVariant;
        $round = $line->entries->where('round', $line->round);
        $voided = $round->pluck('voids_entry_id')->filter()->map(fn ($id) => (int) $id)->all();
        $live = $round->whereNull('voids_entry_id')->reject(fn (InventoryCountEntry $entry) => in_array((int) $entry->getKey(), $voided, true));
        $own = $live->filter(fn (InventoryCountEntry $entry) => (int) $entry->counted_by_user_id === (int) $user->getKey());

        $row = [
            'id' => (int) $line->getKey(),
            'sku' => $variant?->sku,
            'reference' => $variant?->reference,
            'barcode' => $variant?->barcode,
            'product' => $variant?->product?->name,
            'variant' => $variant?->label,
            'round' => (int) $line->round,
            'added_during_count' => (bool) $line->added_during_count,
            'status' => $blind && in_array($line->status, [InventoryCountLineStatus::Approved, InventoryCountLineStatus::Posted], true)
                ? InventoryCountLineStatus::Counted->value : $line->status->value,
            'own_quantity' => $own->isEmpty() ? null : $own->reduce(fn (string $sum, InventoryCountEntry $entry) => InventoryQuantity::add($sum, $entry->quantity), InventoryQuantity::ZERO),
        ];
        if ($blind) {
            return $row;
        }

        $approvals = $line->approvals->where('round', $line->round);
        $row += [
            'snapshot_on_hand' => (string) $line->snapshot_on_hand,
            'snapshot_reserved' => (string) $line->snapshot_reserved,
            'snapshot_in_transit' => (string) $line->snapshot_in_transit,
            'snapshot_quarantine' => (string) $line->snapshot_quarantine,
            'expected_quantity' => $line->expected_quantity === null ? null : (string) $line->expected_quantity,
            'counted_quantity' => $line->counted_quantity === null ? null : (string) $line->counted_quantity,
            'variance_quantity' => $line->variance_quantity === null ? null : (string) $line->variance_quantity,
            'approvals_required' => (int) $line->approvals_required,
            'approvers' => $approvals->map(fn ($approval) => $approval->approvedBy?->name ?? '—')->values()->all(),
            'counters' => $live->map(fn (InventoryCountEntry $entry) => $entry->countedBy?->name ?? '—')->unique()->values()->all(),
            'posted_movement_id' => $line->posted_movement_id === null ? null : (int) $line->posted_movement_id,
            'can_approve' => false,
            'refusal' => null,
        ];
        if ($costs) {
            $row['variance_unit_cost'] = $line->variance_unit_cost === null ? null : (string) $line->variance_unit_cost;
            // Null stays null: shown as "unknown", never zero (D-C7d).
            $row['variance_value'] = $line->variance_value === null ? null : (string) $line->variance_value;
        }
        if ($can['approve'] && $line->approvals_required > 0 && $line->status === InventoryCountLineStatus::Counted) {
            $line->setRelation('session', $session);
            $approverIds = $approvals->pluck('approved_by_user_id')->map(fn ($id) => (int) $id)->values()->all();
            $row['refusal'] = $policy->refusal($line, (int) $user->getKey(), $approverIds);
            $row['can_approve'] = $row['refusal'] === null;
        }

        return $row;
    }

    private function varianceSummary(InventoryCountSession $session, bool $costs): array
    {
        $rows = InventoryCountLine::query()->where('organization_id', $session->organization_id)->where('inventory_count_session_id', $session->getKey())
            ->where('variance_quantity', '!=', 0)->get(['variance_quantity', 'variance_value', 'approvals_required', 'status']);
        $summary = [
            'variance_lines' => $rows->count(),
            'pending_approval' => $rows->filter(fn (InventoryCountLine $line) => $line->status === InventoryCountLineStatus::Counted)->count(),
            'two_level_lines' => $rows->where('approvals_required', 2)->count(),
            'net_quantity' => $rows->reduce(fn (string $sum, InventoryCountLine $line) => InventoryQuantity::add($sum, $line->variance_quantity), InventoryQuantity::ZERO),
        ];
        if ($costs) {
            $summary['known_value'] = $rows->whereNotNull('variance_value')->reduce(fn (string $sum, InventoryCountLine $line) => ValuationMath::add($sum, (string) $line->variance_value), ValuationMath::ZERO);
            $summary['unknown_value_lines'] = $rows->whereNull('variance_value')->count();
        }

        return $summary;
    }

    /** The member's own latest entries (never another counter's). */
    private function ownEntries(InventoryCountSession $session, User $user): array
    {
        $entries = InventoryCountEntry::query()->where('organization_id', $session->organization_id)
            ->where('counted_by_user_id', $user->getKey())->whereNull('voids_entry_id')
            ->whereHas('line', fn (Builder $line) => $line->where('inventory_count_session_id', $session->getKey()))
            ->with('line.productVariant.product:id,name')->orderByDesc('id')->limit(50)->get();
        $voided = DB::table('inventory_count_entries')->where('organization_id', $session->organization_id)
            ->whereIn('voids_entry_id', $entries->modelKeys())->pluck('voids_entry_id')->map(fn ($id) => (int) $id)->all();

        return $entries->map(function (InventoryCountEntry $entry) use ($voided) {
            $variant = $entry->line?->productVariant;
            $isVoided = in_array((int) $entry->getKey(), $voided, true);

            return [
                'id' => (int) $entry->getKey(),
                'product' => $variant?->product?->name,
                'variant' => $variant?->label,
                'sku' => $variant?->sku,
                'quantity' => (string) $entry->quantity,
                'note' => $entry->note,
                'created_at' => $entry->created_at?->toIso8601String(),
                'voided' => $isVoided,
                'can_void' => ! $isVoided && (int) $entry->round === (int) $entry->line?->round,
            ];
        })->all();
    }

    /** Variants of the organisation not yet in the session: identity only, no stock figure. */
    private function foundResults(Organization $organization, InventoryCountSession $session, string $search): array
    {
        if (mb_strlen($search) < 2) {
            return [];
        }
        $variants = ProductVariant::query()->where('organization_id', $organization->getKey())
            ->whereNotIn('id', DB::table('inventory_count_lines')->where('organization_id', $organization->getKey())
                ->where('inventory_count_session_id', $session->getKey())->select('product_variant_id'));
        $this->matchVariant($variants, $search);

        return $variants->with('product:id,name')->orderBy('id')->limit(10)->get()->map(fn (ProductVariant $variant) => [
            'id' => (int) $variant->getKey(),
            'product' => $variant->product?->name,
            'variant' => $variant->label,
            'sku' => $variant->sku,
            'barcode' => $variant->barcode,
        ])->all();
    }

    private function matchVariant(Builder $query, string $search): void
    {
        $like = $this->like($search);
        $query->where(fn (Builder $where) => $where->where('sku', 'like', $like)->orWhere('reference', 'like', $like)
            ->orWhere('barcode', 'like', $like)->orWhere('label', 'like', $like)
            ->orWhereHas('product', fn (Builder $product) => $product->where('name', 'like', $like)));
    }

    private function like(string $search): string
    {
        return '%'.addcslashes($search, '%_\\').'%';
    }

    private function history(InventoryCountSession $session): array
    {
        $events = [
            ['created', $session->created_at, $session->createdBy?->name],
            ['started', $session->started_at, $session->startedBy?->name],
            ['submitted', $session->submitted_at, $session->submittedBy?->name],
            ['approved', $session->approved_at, null],
            ['posted', $session->posted_at, $session->postedBy?->name],
            ['closed', $session->closed_at, $session->closedBy?->name],
            ['cancelled', $session->cancelled_at, $session->cancelledBy?->name],
        ];

        return array_values(array_map(
            fn (array $event) => ['event' => $event[0], 'at' => $event[1]->toIso8601String(), 'by' => $event[2]],
            array_filter($events, fn (array $event) => $event[1] !== null),
        ));
    }

    /** @param  array{bytes: string, filename: string, mime: string}  $file */
    private function pdfResponse(array $file): HttpResponse
    {
        return response($file['bytes'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"']);
    }

    /** @param  array{path: string, filename: string}  $file */
    private function xlsxResponse(array $file): BinaryFileResponse
    {
        return response()->download($file['path'], $file['filename'], ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }
}
