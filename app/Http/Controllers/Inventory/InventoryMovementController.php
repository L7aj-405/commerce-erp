<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\InventoryMovementType;
use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\Inventory\InventoryMovementQuery;
use App\Services\Inventory\MovementSourceResolver;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InventoryMovementController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewAny', [InventoryMovement::class, $organization]);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'warehouse' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $organization->getKey())],
            'type' => ['nullable', Rule::in(array_column(InventoryMovementType::cases(), 'value'))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'product' => ['nullable', 'integer', Rule::exists('products', 'id')->where('organization_id', $organization->getKey())],
        ]);
        foreach (['warehouse', 'product'] as $key) {
            if (isset($filters[$key])) {
                $filters[$key] = (int) $filters[$key];
            }
        }
        $sources = app(MovementSourceResolver::class);

        $movements = app(InventoryMovementQuery::class)->movements($organization, $filters)
            ->with([
                'warehouse:id,name,code',
                'productVariant:id,product_id,label,sku',
                'productVariant.product:id,name',
                'performedBy:id,name',
            ])
            ->latest('created_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        // PUR-06: cost figures only with product_cost.view, and only in Production (the valuation does not exist in Test Mode).
        $canViewCosts = $request->user()->hasPermission($organization, 'product_cost.view') && ! app(SandboxContext::class)->isSandbox();
        $valuations = $canViewCosts
            ? app(InventoryMovementQuery::class)->valuations($organization, collect($movements->items())->map(fn (InventoryMovement $movement) => (int) $movement->getKey())->all())
            : [];
        $movements->through(fn (InventoryMovement $movement) => [...$movement->toArray(), 'source' => $sources->resolve($movement),
            'effective_date' => $movement->occurred_at?->toDateString() ?? $movement->created_at?->toDateString(),
            'valuation' => $canViewCosts ? $valuations[(int) $movement->getKey()] : null]);

        return Inertia::render('Inventory/Movements/Index', [
            'movements' => $movements,
            'can_view_costs' => $canViewCosts,
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'filters' => $filters,
            'types' => array_column(InventoryMovementType::cases(), 'value'),
            'product' => isset($filters['product']) ? Product::query()->where('organization_id', $organization->getKey())->whereKey($filters['product'])->first(['id', 'name']) : null,
            'warehouses' => Warehouse::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }
}
