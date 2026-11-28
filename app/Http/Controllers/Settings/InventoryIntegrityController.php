<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\AuditLogger;
use App\Services\Inventory\Integrity\AnomalyType;
use App\Services\Inventory\Integrity\InventoryIntegrityMonitor;
use App\Services\Inventory\Integrity\InventoryIntegrityRecords;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use App\Services\Inventory\Integrity\InventoryReconciliationService;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Inventory Integrity Center. Everything is scoped to the ACTIVE organization:
 * no request can name another one.
 */
class InventoryIntegrityController extends Controller
{
    private const PER_PAGE = 25;

    private const MAX_SELECTION = 100;

    public function __construct(private readonly ActiveTenantContext $context) {}

    public function index(Request $request, InventoryIntegrityScanner $scanner, InventoryIntegrityMonitor $monitor): Response
    {
        $organization = $this->organization($request, 'inventory.integrity.view');
        $filters = $request->validate([
            'warehouse' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(AnomalyType::values())],
            'repairable' => ['nullable', Rule::in(['yes', 'no'])],
            'product' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'history_page' => ['nullable', 'integer', 'min:1'],
            'organization_id' => ['prohibited'],
        ]);
        $warehouses = Warehouse::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']);
        $warehouseId = isset($filters['warehouse']) ? (int) $filters['warehouse'] : null;
        abort_if($warehouseId !== null && ! $warehouses->contains('id', $warehouseId), 404);

        $variantIds = isset($filters['product'])
            ? DB::table('product_variants')->where('organization_id', $organization->getKey())->where('product_id', $filters['product'])->pluck('id')->all()
            : null;
        $scoped = $scanner->scan((int) $organization->getKey(), $warehouseId, $variantIds);
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '') {
            $scoped = $scoped->filter(fn (array $anomaly) => str_contains(mb_strtolower(implode(' ', [
                $anomaly['sku'], $anomaly['product'], $anomaly['details']['order_number'] ?? '', $anomaly['details']['return_number'] ?? '',
            ])), $search))->values();
        }
        // Counters describe the warehouse / product scope; type and repairability only narrow the list.
        $listed = $scoped
            ->when(isset($filters['type']), fn (Collection $rows) => $rows->where('type', $filters['type']))
            ->when(($filters['repairable'] ?? null) === 'yes', fn (Collection $rows) => $rows->whereNotNull('repair'))
            ->when(($filters['repairable'] ?? null) === 'no', fn (Collection $rows) => $rows->whereNull('repair'))
            ->values();
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($listed->count() / self::PER_PAGE)));
        $anomalies = (new LengthAwarePaginator($listed->forPage($page, self::PER_PAGE)->values(), $listed->count(), self::PER_PAGE, $page, [
            'path' => InventoryIntegrityMonitor::URL,
        ]))->withQueryString();

        $user = $request->user();
        $can = fn (string $permission) => $user->hasPermission($organization, "inventory.integrity.{$permission}");

        return Inertia::render('Settings/InventoryIntegrity', [
            'organization' => ['name' => $organization->name],
            'anomalies' => $anomalies,
            'summary' => [
                'total' => $scoped->count(),
                'repairable' => $scoped->whereNotNull('repair')->count(),
                'by_type' => $scoped->groupBy('type')->map(fn (Collection $rows, string $type) => [
                    'type' => $type, 'count' => $rows->count(),
                    'quantity' => $rows->reduce(fn (string $sum, array $row) => InventoryQuantity::add($sum, $row['quantity']), InventoryQuantity::ZERO),
                ])->values(),
            ],
            'filters' => [
                'warehouse' => $warehouseId === null ? null : (string) $warehouseId,
                'search' => $filters['search'] ?? null,
                'type' => $filters['type'] ?? null,
                'repairable' => $filters['repairable'] ?? null,
                'product' => isset($filters['product']) ? (string) $filters['product'] : null,
            ],
            'warehouses' => $warehouses,
            'types' => AnomalyType::values(),
            'lastScan' => $monitor->lastScan($organization),
            'schedule' => $monitor->schedule($organization),
            'history' => $can('history') ? $this->history($organization) : null,
            'can' => ['preview' => $can('preview'), 'apply' => $can('apply'), 'history' => $can('history')],
        ]);
    }

    public function scan(Request $request, InventoryIntegrityMonitor $monitor): RedirectResponse
    {
        $organization = $this->organization($request, 'inventory.integrity.view');
        $monitor->run($organization, scheduled: false);

        return back();
    }

    public function records(Request $request, InventoryIntegrityRecords $records): JsonResponse
    {
        $organization = $this->organization($request, 'inventory.integrity.view');
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $organization->getKey())],
            'product_variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organization->getKey())],
            'organization_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $records->for($organization, (int) $data['warehouse_id'], (int) $data['product_variant_id'])]);
    }

    public function preview(Request $request, InventoryReconciliationService $service): JsonResponse
    {
        $organization = $this->organization($request, 'inventory.integrity.preview');
        $data = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:'.self::MAX_SELECTION],
            'keys.*' => ['required', 'string', 'max:100'],
            'organization_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $service->preview($request->user(), $organization, $data['keys'])]);
    }

    public function apply(Request $request, InventoryReconciliationService $service): JsonResponse
    {
        $organization = $this->organization($request, 'inventory.integrity.apply');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_SELECTION],
            'items.*.key' => ['required', 'string', 'max:100', 'distinct'],
            'items.*.fingerprint' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'confirmed' => ['accepted'],
            'organization_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $service->apply($request->user(), $organization, $data['items'], $data['reason'])]);
    }

    public function schedule(Request $request, InventoryIntegrityMonitor $monitor, AuditLogger $audit): RedirectResponse
    {
        $organization = $this->organization($request, 'inventory.integrity.apply');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'frequency' => ['required', Rule::in(InventoryIntegrityMonitor::FREQUENCIES)],
            'organization_id' => ['prohibited'],
        ]);
        DB::transaction(function () use ($request, $organization, $data, $monitor, $audit) {
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $before = $monitor->schedule($locked);
            $after = ['enabled' => (bool) $data['enabled'], 'frequency' => $data['frequency']];
            $locked->settings = array_replace($locked->settings ?? [], ['inventory_integrity' => $after]);
            $locked->save();
            $audit->record('inventory.integrity.schedule_updated', $request->user(), $locked, auditable: $locked, oldValues: $before, newValues: $after);
        });

        return back()->with('success', __('inventory_integrity.schedule_saved'));
    }

    private function organization(Request $request, string $permission): Organization
    {
        $organization = $this->context->organizationOrFail();
        abort_unless($request->user()->hasPermission($organization, $permission), 403);
        abort_if(app(SandboxContext::class)->isSandbox(), 403, __('inventory_integrity.sandbox_unavailable'));

        return $organization;
    }

    private function history(Organization $organization): mixed
    {
        $page = AuditLog::query()->where('organization_id', $organization->getKey())
            ->whereIn('event', ['inventory.balance.reserved_reconciled', 'inventory.reservation.orphan_released'])
            ->with('actor:id,name')->latest('id')
            ->paginate(10, ['*'], 'history_page')->withQueryString();
        $variantIds = $page->getCollection()->map(fn (AuditLog $log) => $log->new_values['product_variant_id'] ?? null)->filter()->unique()->all();
        $skus = DB::table('product_variants')->where('organization_id', $organization->getKey())->whereIn('id', $variantIds)->pluck('sku', 'id');
        $warehouses = DB::table('warehouses')->where('organization_id', $organization->getKey())->pluck('name', 'id');

        return $page->through(fn (AuditLog $log) => [
            'id' => $log->getKey(),
            'created_at' => $log->created_at?->toIso8601String(),
            'actor' => $log->actor?->name,
            'anomaly_type' => $log->new_values['anomaly_type'] ?? 'orphan_reservation',
            'sku' => $skus[$log->new_values['product_variant_id'] ?? 0] ?? null,
            'warehouse' => $warehouses[$log->new_values['warehouse_id'] ?? 0] ?? null,
            'reason' => $log->new_values['reason'] ?? null,
            'before' => $log->old_values ?: null,
            'after' => isset($log->new_values['reserved']) ? $log->new_values : null,
        ]);
    }
}
