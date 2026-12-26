<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\ManualStockAdjustmentAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Settings\UpdateOrganizationPoliciesAction;
use App\Enums\InventoryMovementType;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\Inventory\InventoryStockQuery;
use App\Services\Inventory\QuarantineQuantities;
use App\Services\Policies\PolicyResolver;
use App\Services\Procurement\IncomingPurchaseQuantities;
use App\Services\Sandbox\SandboxContext;
use App\Services\ShowroomReplenishmentPlanner;
use App\Support\InventoryQuantity;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InventoryStockController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewAny', [InventoryBalance::class, $organization]);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'warehouse' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $organization->getKey())],
            'brand' => ['nullable', 'integer', Rule::exists('brands', 'id')->where('organization_id', $organization->getKey())],
            'category' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('organization_id', $organization->getKey())],
            'availability' => ['nullable', Rule::in(['in_stock', 'out_of_stock', 'low_stock'])],
        ]);

        $warehouses = $organization->warehouses()
            ->where('status', WarehouseStatus::Active->value)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $selectedWarehouseId = $filters['warehouse'] ?? null;
        $variants = app(InventoryStockQuery::class)->variants($organization, $filters)
            ->with([
                'product:id,name,brand_id,default_category_id,image_url',
                'product.brand:id,name',
                'product.defaultCategory:id,name',
            ])
            ->orderBy('sku')
            ->paginate(20)
            ->withQueryString();

        $stockByVariant = $this->stockByVariant(
            $organization->getKey(),
            $variants,
            $selectedWarehouseId ? [$selectedWarehouseId] : $warehouses->pluck('id')->all(),
        );

        $canOpen = $request->user()->can('opening', [InventoryBalance::class, $organization])
            && ! app(SandboxContext::class)->isSandbox();
        $warehouseScope = $selectedWarehouseId ? [(int) $selectedWarehouseId] : $warehouses->pluck('id')->map(fn ($id) => (int) $id)->all();
        $movedByVariant = [];
        if ($canOpen && $variants->items() !== []) {
            InventoryMovement::query()
                ->where('organization_id', $organization->getKey())
                ->whereIn('product_variant_id', collect($variants->items())->pluck('id'))
                ->whereIn('warehouse_id', $warehouseScope)
                ->distinct()->get(['product_variant_id', 'warehouse_id'])
                ->each(function ($row) use (&$movedByVariant) {
                    $movedByVariant[$row->product_variant_id][] = (int) $row->warehouse_id;
                });
        }

        // PUR-03 T09: open remainder on placed purchase orders, per article (a purchase-order line has no warehouse).
        $incoming = app(IncomingPurchaseQuantities::class)->forVariants((int) $organization->getKey(), collect($variants->items())->pluck('id')->map(fn ($id) => (int) $id)->all());
        // PUR-05 P-28: quarantine held outside on_hand (supplier deliveries and customer returns).
        $quarantine = app(QuarantineQuantities::class)->forVariants((int) $organization->getKey(), collect($variants->items())->pluck('id')->map(fn ($id) => (int) $id)->all());
        $balances = $variants->through(function (ProductVariant $variant) use ($stockByVariant, $selectedWarehouseId, $canOpen, $warehouseScope, $movedByVariant, $incoming, $quarantine) {
            $warehouseStock = collect($stockByVariant[$variant->getKey()] ?? []);
            $summary = $warehouseStock->reduce(function (array $carry, array $warehouse) {
                $carry['on_hand'] = InventoryQuantity::add($carry['on_hand'], $warehouse['on_hand']);
                $carry['reserved'] = InventoryQuantity::add($carry['reserved'], $warehouse['reserved']);
                $carry['available'] = InventoryQuantity::add($carry['available'], $warehouse['available']);

                return $carry;
            }, [
                'on_hand' => InventoryQuantity::ZERO,
                'reserved' => InventoryQuantity::ZERO,
                'available' => InventoryQuantity::ZERO,
            ]);

            return [
                'id' => $variant->getKey(),
                'label' => $variant->label,
                'sku' => $variant->sku,
                'reference' => $variant->reference,
                'barcode' => $variant->barcode,
                'image_url' => $variant->image_url ?? $variant->product->image_url,
                'product' => [
                    'id' => $variant->product->getKey(),
                    'name' => $variant->product->name,
                    'image_url' => $variant->product->image_url,
                    'brand' => $variant->product->brand?->only(['id', 'name']),
                    'category' => $variant->product->defaultCategory?->only(['id', 'name']),
                ],
                'warehouses' => $warehouseStock->values()->all(),
                'incoming' => $incoming[$variant->getKey()] ?? InventoryQuantity::ZERO,
                'quarantine' => QuarantineQuantities::total($quarantine[$variant->getKey()] ?? [], $selectedWarehouseId === null ? null : (int) $selectedWarehouseId),
                // Active warehouses with no physical movement yet: the only places the
                // existing opening-stock rule accepts an initial quantity.
                'initial_warehouse_ids' => $canOpen
                    ? array_values(array_diff($warehouseScope, $movedByVariant[$variant->getKey()] ?? []))
                    : [],
                'summary' => $selectedWarehouseId && $warehouseStock->first()
                    ? $warehouseStock->first()
                    : $summary,
            ];
        });

        return Inertia::render('Inventory/Stock/Index', [
            'balances' => $balances,
            'filters' => $filters,
            'lowStockThreshold' => app(PolicyResolver::class)->inventoryLowStockThreshold($organization),
            'warehouses' => $warehouses,
            'brands' => $organization->brands()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'categories' => $organization->categories()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'can' => [
                // Opening stock is Production-only (the Test Mode guard blocks it).
                'opening' => $canOpen,
                'adjust' => $request->user()->can('adjust', [InventoryBalance::class, $organization]),
                'transfer' => $request->user()->hasPermission($organization, 'inventory.transfer'),
            ],
        ]);
    }

    /** Organization policy behind the "low stock" filter; an empty value restores the platform default. */
    public function updateLowStockThreshold(Request $request, ActiveTenantContext $context, UpdateOrganizationPoliciesAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('adjust', [InventoryBalance::class, $organization]);
        $data = $request->validate([
            'inventory_low_stock_threshold' => ['present', 'nullable', 'numeric'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $value = $data['inventory_low_stock_threshold'];

        $action->execute($request->user(), $organization, [
            'inventory_low_stock_threshold' => $value === null ? null : (string) $value,
        ], $data['reason']);

        return back()->with('success', 'Seuil de stock bas mis à jour.');
    }

    public function opening(Request $request, ActiveTenantContext $context, OpeningStockAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('opening', [InventoryBalance::class, $organization]);
        $data = $request->validate($this->openingRules($organization->getKey()));
        $action->execute($request->user(), $organization, $this->warehouse($organization->getKey(), $data['warehouse_id']), $this->variant($organization->getKey(), $data['product_variant_id']), $data['quantity'], $data['reason'] ?? null, $data['reference'] ?? null,
            isset($data['unit_cost']) ? (string) $data['unit_cost'] : null, (bool) ($data['zero_declared'] ?? false));

        return back();
    }

    public function adjustment(Request $request, ActiveTenantContext $context, ManualStockAdjustmentAction $manual, ShowroomReplenishmentPlanner $planner): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('adjust', [InventoryBalance::class, $organization]);
        $data = $request->validate($this->manualRules($organization->getKey(), true));
        $warehouse = $this->warehouse($organization->getKey(), $data['warehouse_id']);
        $variant = $this->variant($organization->getKey(), $data['product_variant_id']);
        $movement = $manual->execute($request->user(), $organization, $warehouse, $variant, $data['operation'], $data['quantity'], $data['reason'], $data['reference'] ?? null, $data['expected_on_hand']);

        // A stock-out adjustment records physical reality and is never blocked,
        // but it may leave open transfer requests promising more than remains.
        // Transfer requests are Production-only, so Test stock-outs have no promises to check.
        if ($movement->movement_type === InventoryMovementType::AdjustmentOut && ! app(SandboxContext::class)->isSandbox()) {
            $shortfall = $planner->promiseShortfalls($organization->getKey(), $warehouse->getKey(), [$variant->getKey()])[$variant->getKey()] ?? null;
            if ($shortfall !== null) {
                return back()->with('success', sprintf(
                    'Ajustement enregistré. Attention : il manque %s unité(s) pour honorer les demandes de transfert ouvertes %s — ajustez-les avant expédition.',
                    rtrim(rtrim($shortfall['short'], '0'), '.'),
                    implode(', ', $shortfall['requests']),
                ));
            }
        }

        return back()->with('success', 'Stock ajusté.');
    }

    /** Read-only dry run of the Set / Add / Remove dialog (no lock, no write). */
    public function previewAdjustment(Request $request, ActiveTenantContext $context, ManualStockAdjustmentAction $manual): JsonResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('adjust', [InventoryBalance::class, $organization]);
        $data = $request->validate($this->manualRules($organization->getKey(), false));

        return response()->json($manual->preview(
            $request->user(), $organization,
            $this->warehouse($organization->getKey(), $data['warehouse_id']),
            $this->variant($organization->getKey(), $data['product_variant_id']),
            $data['operation'], $data['quantity'], $data['reason'] ?? null,
        ));
    }

    /** @return array<string, mixed> */
    private function manualRules(int $organizationId, bool $apply): array
    {
        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($query) => $query->where('organization_id', $organizationId)->where('status', 'active'))],
            'product_variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where(fn ($query) => $query->where('organization_id', $organizationId)->where('status', 'active'))],
            'operation' => ['required', Rule::in(ManualStockAdjustmentAction::OPERATIONS)],
            'quantity' => ['required', 'decimal:0,4'],
            'reason' => $apply ? ['required', 'string', 'max:2000'] : ['nullable', 'string', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:255'],
            'expected_on_hand' => $apply ? ['required', 'decimal:0,4'] : ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    private function openingRules(int $organizationId): array
    {
        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($query) => $query->where('organization_id', $organizationId)->where('status', 'active'))],
            'product_variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where(fn ($query) => $query->where('organization_id', $organizationId)->where('status', 'active'))],
            'type' => ['prohibited'],
            'quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:255'],
            // PUR-06 (D-C4): optional declared cost; empty = unvalued. The action requires product_cost.manage.
            'unit_cost' => ['nullable', 'decimal:0,4', 'gte:0'],
            'zero_declared' => ['nullable', 'boolean'],
        ];
    }

    private function warehouse(int $organizationId, int $id): Warehouse
    {
        return Warehouse::query()->where('organization_id', $organizationId)->whereKey($id)->firstOrFail();
    }

    private function variant(int $organizationId, int $id): ProductVariant
    {
        return ProductVariant::query()->where('organization_id', $organizationId)->whereKey($id)->firstOrFail();
    }

    /**
     * @param  LengthAwarePaginator<int, ProductVariant>  $variants
     * @param  list<int>  $warehouseIds
     * @return array<int, array<int, array{name: string, code: string, on_hand: string, reserved: string, available: string}>>
     */
    private function stockByVariant(
        int $organizationId,
        LengthAwarePaginator $variants,
        array $warehouseIds
    ): array {
        $variantIds = collect($variants->items())
            ->pluck('id')
            ->values()
            ->all();

        if ($variantIds === [] || $warehouseIds === []) {
            return [];
        }

        // Phase 4: routed table (sandbox ledger in Test Mode).
        $balances = InventoryBalance::environmentTable();
        $rows = InventoryBalance::query()
            ->join('warehouses', function ($join) use ($balances) {
                $join->on(
                    'warehouses.id',
                    '=',
                    $balances.'.warehouse_id'
                )->on(
                    'warehouses.organization_id',
                    '=',
                    $balances.'.organization_id'
                );
            })
            ->where(
                $balances.'.organization_id',
                $organizationId
            )
            ->whereIn(
                $balances.'.product_variant_id',
                $variantIds
            )
            ->whereIn(
                $balances.'.warehouse_id',
                $warehouseIds
            )
            ->orderBy('warehouses.name')
            ->get([
                $balances.'.product_variant_id',
                $balances.'.on_hand',
                $balances.'.reserved',
                'warehouses.id as warehouse_id',
                'warehouses.name',
                'warehouses.code',
            ]);

        $stock = [];

        foreach ($rows as $row) {
            $available = InventoryQuantity::subtract(
                $row->on_hand,
                $row->reserved
            );

            $stock[$row->product_variant_id][$row->warehouse_id] = [
                'id' => $row->warehouse_id,
                'name' => $row->name,
                'code' => $row->code,
                'on_hand' => $row->on_hand,
                'reserved' => $row->reserved,
                'available' => $available,
            ];
        }

        return $stock;
    }
}
