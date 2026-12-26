<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\Valuation\DecideOpeningValuationAction;
use App\Actions\Inventory\Valuation\SaveOpeningValuationDraftAction;
use App\Enums\InventoryCostSource;
use App\Enums\InventoryOpeningValuationStatus;
use App\Http\Controllers\Controller;
use App\Models\InventoryOpeningValuation;
use App\Models\InventoryOpeningValuationLine;
use App\Models\Organization;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\InventoryValuationQuery;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PUR-06 T07: valuation report, unvalued-stock worklist, valuation journal (cost history) and opening valuations.
 * Live only (P6-5). Every page needs inventory.valuation.view and product_cost.view (cost figures).
 */
class InventoryValuationController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context, InventoryValuationQuery $query): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'warehouse' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $organization->getKey())],
            'as_of' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        if (isset($filters['warehouse'])) {
            $filters['warehouse'] = (int) $filters['warehouse'];
        }
        $rows = $query->rows($organization, $filters)->paginate(50)->withQueryString()->through(fn ($row) => $this->valuationRow($row, isset($filters['as_of'])));
        $period = $this->period($request);

        return Inertia::render('Inventory/Valuation/Index', [
            'rows' => $rows,
            'totals' => $query->totals($organization, $filters),
            'filters' => $filters,
            'period' => $period,
            'expense_total' => $query->expenseTotal($organization, $period['from'], $period['to']),
            'exclusions' => $query->exclusions($organization, $period['from'], $period['to']),
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'warehouses' => Warehouse::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name', 'code']),
            'can' => $this->can($organization, $user),
        ]);
    }

    public function unvalued(Request $request, ActiveTenantContext $context, InventoryValuationQuery $query): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $rows = $query->unvalued($organization, $filters)->paginate(50)->withQueryString()->through(fn ($row) => $this->valuationRow($row) + [
            'unvalued_reason' => $row->unvalued_reason,
            'last_entry_date' => $row->last_entry_date,
        ]);

        return Inertia::render('Inventory/Valuation/Unvalued', [
            'rows' => $rows,
            'filters' => $filters,
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'can' => $this->can($organization, $user),
        ]);
    }

    public function entries(Request $request, ActiveTenantContext $context, InventoryValuationQuery $query): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $filters = $request->validate([
            'product' => ['nullable', 'integer', Rule::exists('products', 'id')->where('organization_id', $organization->getKey())],
            'variant' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $organization->getKey())],
            'entry_type' => ['nullable', Rule::in(InventoryValuationQuery::entryTypes())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        foreach (['product', 'variant'] as $key) {
            if (isset($filters[$key])) {
                $filters[$key] = (int) $filters[$key];
            }
        }
        $rows = $query->entries($organization, $filters)->paginate(50)->withQueryString()->through(fn ($row) => $this->entryRow($row));

        return Inertia::render('Inventory/Valuation/Entries', [
            'rows' => $rows,
            'filters' => $filters,
            'entry_types' => InventoryValuationQuery::entryTypes(),
            'cost_sources' => collect(InventoryCostSource::cases())->map(fn (InventoryCostSource $source) => ['value' => $source->value, 'label' => $source->label()])->all(),
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'can' => $this->can($organization, $user),
        ]);
    }

    public function openings(Request $request, ActiveTenantContext $context): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $rows = InventoryOpeningValuation::query()->where('organization_id', $organization->getKey())
            ->with(['preparedBy:id,name', 'approvedBy:id,name'])->withCount('lines')->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (InventoryOpeningValuation $valuation) => $this->openingSummary($valuation));

        return Inertia::render('Inventory/Valuation/Openings/Index', ['rows' => $rows, 'can' => $this->can($organization, $user)]);
    }

    public function createOpening(Request $request, ActiveTenantContext $context, InventoryValuationQuery $query): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        abort_unless($user->hasPermission($organization, 'inventory.valuation.declare'), 403);
        $variantIds = collect((array) $request->query('variants', []))->map(fn ($id) => (int) $id)->filter()->unique()->take(500)->values()->all();
        $prefill = $variantIds === [] ? [] : $query->unvalued($organization)->whereIn('s.product_variant_id', $variantIds)->get()
            ->map(fn ($row) => ['product_variant_id' => (int) $row->product_variant_id, 'sku' => $row->sku, 'product' => $row->product, 'variant' => $row->variant,
                'unvalued_quantity' => ValuationMath::round4((string) $row->unvalued_quantity), 'quantity' => ValuationMath::round4((string) $row->unvalued_quantity),
                'unit_cost' => '', 'zero_declared' => false, 'note' => ''])->values()->all();

        return Inertia::render('Inventory/Valuation/Openings/Form', [
            'valuation' => null,
            'lines' => $prefill,
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'today' => now()->toDateString(),
        ]);
    }

    public function storeOpening(Request $request, ActiveTenantContext $context, SaveOpeningValuationDraftAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context);
        $valuation = $action->execute($user, $organization, $this->openingInput($request));

        return redirect()->route('inventory.valuation.openings.show', $valuation)->with('success', "Brouillon {$valuation->valuation_number} enregistré.");
    }

    public function showOpening(Request $request, ActiveTenantContext $context, InventoryOpeningValuation $valuation, InventoryValuationQuery $query): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        abort_unless((int) $valuation->organization_id === (int) $organization->getKey(), 404);
        $valuation->load(['preparedBy:id,name', 'approvedBy:id,name', 'reversedBy:id,name']);
        $lines = $valuation->lines()->with('productVariant.product:id,name')->get();
        $unvalued = $query->rows($organization)->whereIn('s.product_variant_id', $lines->pluck('product_variant_id'))->get()->keyBy('product_variant_id');

        return Inertia::render('Inventory/Valuation/Openings/Show', [
            'valuation' => $this->openingSummary($valuation) + [
                'reason' => $valuation->reason,
                'reversal_reason' => $valuation->reversal_reason,
                'reversed_at' => $valuation->reversed_at?->toIso8601String(),
                'reversed_by' => $valuation->reversedBy?->name,
                'row_version' => (int) $valuation->row_version,
                'total_value' => $lines->reduce(fn (string $sum, InventoryOpeningValuationLine $line) => ValuationMath::add($sum, ValuationMath::mul((string) $line->quantity, (string) $line->unit_cost)), ValuationMath::ZERO),
            ],
            'lines' => $lines->map(fn (InventoryOpeningValuationLine $line) => [
                'id' => (int) $line->getKey(),
                'product_variant_id' => (int) $line->product_variant_id,
                'sku' => $line->productVariant?->sku,
                'product' => $line->productVariant?->product?->name,
                'variant' => $line->productVariant?->label,
                'quantity' => (string) $line->quantity,
                'unit_cost' => (string) $line->unit_cost,
                'zero_declared' => (bool) $line->zero_declared,
                'value' => ValuationMath::mul((string) $line->quantity, (string) $line->unit_cost),
                'note' => $line->note,
                'unvalued_quantity' => ValuationMath::round4((string) ($unvalued->get($line->product_variant_id)?->unvalued_quantity ?? '0')),
            ])->all(),
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'today' => now()->toDateString(),
            'can' => $this->can($organization, $user) + [
                'edit' => $valuation->status === InventoryOpeningValuationStatus::Draft && $user->hasPermission($organization, 'inventory.valuation.declare'),
                'approve' => $valuation->status === InventoryOpeningValuationStatus::Draft && $user->hasPermission($organization, 'inventory.valuation.approve')
                    && (int) $valuation->prepared_by_user_id !== (int) $user->getKey(),
                'cancel' => $valuation->status === InventoryOpeningValuationStatus::Draft && $user->hasPermission($organization, 'inventory.valuation.declare'),
                'reverse' => $valuation->status === InventoryOpeningValuationStatus::Approved && $user->hasPermission($organization, 'inventory.valuation.declare'),
            ],
        ]);
    }

    public function updateOpening(Request $request, ActiveTenantContext $context, InventoryOpeningValuation $valuation, SaveOpeningValuationDraftAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context);
        $action->execute($user, $organization, $this->openingInput($request) + ['row_version' => $request->input('row_version')], $valuation);

        return redirect()->route('inventory.valuation.openings.show', $valuation)->with('success', 'Brouillon mis à jour.');
    }

    public function approveOpening(Request $request, ActiveTenantContext $context, InventoryOpeningValuation $valuation, DecideOpeningValuationAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context);
        $valuation = $action->approve($user, $valuation);

        return redirect()->route('inventory.valuation.openings.show', $valuation)->with('success', "Valorisation {$valuation->valuation_number} approuvée.");
    }

    public function cancelOpening(Request $request, ActiveTenantContext $context, InventoryOpeningValuation $valuation, DecideOpeningValuationAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context);
        $action->cancel($user, $valuation);

        return redirect()->route('inventory.valuation.openings.show', $valuation)->with('success', 'Brouillon abandonné.');
    }

    public function reverseOpening(Request $request, ActiveTenantContext $context, InventoryOpeningValuation $valuation, DecideOpeningValuationAction $action): RedirectResponse
    {
        [, $user] = $this->guard($request, $context);
        $action->reverse($user, $valuation, (string) $request->input('reason', ''));

        return redirect()->route('inventory.valuation.openings.show', $valuation)->with('success', 'Valorisation contre-passée.');
    }

    /** @return array{0: Organization, 1: User} */
    private function guard(Request $request, ActiveTenantContext $context): array
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission($organization, 'inventory.valuation.view') && $user->hasPermission($organization, 'product_cost.view'), 403);

        return [$organization, $user];
    }

    private function can(Organization $organization, User $user): array
    {
        return [
            'declare' => $user->hasPermission($organization, 'inventory.valuation.declare'),
            'approve' => $user->hasPermission($organization, 'inventory.valuation.approve'),
            // Export Studio rule: an export needs the screen's own permissions (already checked by guard()).
            'export' => true,
        ];
    }

    /** @return array{from: ?string, to: ?string} */
    private function period(Request $request): array
    {
        $period = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return ['from' => $period['from'] ?? now()->startOfMonth()->toDateString(), 'to' => $period['to'] ?? now()->toDateString()];
    }

    private function openingInput(Request $request): array
    {
        return [
            'cut_off_date' => (string) $request->input('cut_off_date', ''),
            'reason' => (string) $request->input('reason', ''),
            'lines' => array_values(array_map(fn ($line) => is_array($line) ? [
                'product_variant_id' => $line['product_variant_id'] ?? null,
                'quantity' => isset($line['quantity']) ? (string) $line['quantity'] : '',
                'unit_cost' => isset($line['unit_cost']) ? (string) $line['unit_cost'] : '',
                'zero_declared' => $line['zero_declared'] ?? false,
                'note' => $line['note'] ?? null,
            ] : [], (array) $request->input('lines', []))),
        ];
    }

    /** With an as-of date the warehouse estimate is withheld: warehouse balances are current, not historical. */
    private function valuationRow(object $row, bool $asOf = false): array
    {
        $valued = ValuationMath::round4((string) $row->valued_quantity);
        $value = ValuationMath::round4((string) $row->total_value);
        $average = ValuationMath::isPositive($valued) ? ValuationMath::div($value, $valued) : null;
        $warehouseOnHand = ! $asOf && isset($row->warehouse_on_hand) ? ValuationMath::round4((string) $row->warehouse_on_hand) : null;

        return [
            'product_variant_id' => (int) $row->product_variant_id,
            'product_id' => (int) $row->product_id,
            'product' => $row->product,
            'variant' => $row->variant,
            'sku' => $row->sku,
            'valued_quantity' => $valued,
            'unvalued_quantity' => ValuationMath::round4((string) $row->unvalued_quantity),
            'total_quantity' => ValuationMath::add($valued, ValuationMath::round4((string) $row->unvalued_quantity)),
            'value' => $value,
            'average_cost' => $average,
            // Organisation average applied to the warehouse quantity: an estimate (D-C1 values per organisation).
            'warehouse_on_hand' => $warehouseOnHand,
            'warehouse_estimate' => $warehouseOnHand !== null && $average !== null ? ValuationMath::mul($warehouseOnHand, $average) : null,
        ];
    }

    private function entryRow(object $row): array
    {
        $source = match (true) {
            $row->supplier_invoice_id !== null => ['label' => 'Facture fournisseur', 'number' => $row->supplier_invoice_internal_number ?? $row->supplier_invoice_number, 'url' => '/procurement/supplier-invoices/'.$row->supplier_invoice_id],
            $row->purchase_order_id !== null => ['label' => 'Commande fournisseur', 'number' => $row->purchase_order_number, 'url' => '/procurement/purchase-orders/'.$row->purchase_order_id],
            $row->opening_valuation_id !== null => ['label' => 'Valorisation d’ouverture', 'number' => $row->valuation_number, 'url' => '/inventory/valuation/openings/'.$row->opening_valuation_id],
            $row->inventory_movement_id !== null => ['label' => 'Mouvement de stock', 'number' => $row->movement_reference, 'url' => '/inventory/movements?product='.$row->product_id],
            default => null,
        };
        $nullable = fn ($value) => $value === null ? null : ValuationMath::round4((string) $value);

        return [
            'id' => (int) $row->id,
            'entry_type' => $row->entry_type,
            'effective_date' => (string) $row->effective_date,
            'cost_source' => $row->cost_source,
            'cost_source_label' => InventoryCostSource::tryFrom((string) $row->cost_source)?->label(),
            'affects_state' => (bool) $row->affects_state,
            'movement_type' => $row->movement_type,
            'quantity' => ValuationMath::round4((string) $row->quantity),
            'valued_quantity_delta' => ValuationMath::round4((string) $row->valued_quantity_delta),
            'unvalued_quantity_delta' => ValuationMath::round4((string) $row->unvalued_quantity_delta),
            'unit_cost' => $nullable($row->unit_cost),
            'value_delta' => ValuationMath::round4((string) $row->value_delta),
            'expense_amount' => ValuationMath::round4((string) $row->expense_amount),
            'currency_code' => $row->currency_code,
            'original_unit_cost' => $nullable($row->original_unit_cost),
            'exchange_rate' => $row->exchange_rate === null ? null : (string) $row->exchange_rate,
            'unvalued_reason' => $row->unvalued_reason,
            'matched_quantity' => $nullable($row->matched_quantity),
            'received_unit_cost' => $nullable($row->received_unit_cost),
            'valued_quantity_after' => ValuationMath::round4((string) $row->valued_quantity_after),
            'unvalued_quantity_after' => ValuationMath::round4((string) $row->unvalued_quantity_after),
            'value_after' => ValuationMath::round4((string) $row->value_after),
            'average_after' => $nullable($row->average_after),
            'reverses_entry_id' => $row->reverses_entry_id === null ? null : (int) $row->reverses_entry_id,
            'product_id' => (int) $row->product_id,
            'product' => $row->product,
            'variant' => $row->variant,
            'sku' => $row->sku,
            'warehouse' => $row->warehouse,
            'user' => $row->user,
            'source' => $source,
        ];
    }

    private function openingSummary(InventoryOpeningValuation $valuation): array
    {
        return [
            'id' => (int) $valuation->getKey(),
            'valuation_number' => $valuation->valuation_number,
            'status' => $valuation->status->value,
            'cut_off_date' => $valuation->cut_off_date->toDateString(),
            'effective_date' => $valuation->effective_date?->toDateString(),
            'prepared_by' => $valuation->preparedBy?->name,
            'approved_by' => $valuation->approvedBy?->name,
            'approved_at' => $valuation->approved_at?->toIso8601String(),
            'lines_count' => (int) ($valuation->lines_count ?? $valuation->lines()->count()),
            'created_at' => $valuation->created_at?->toIso8601String(),
        ];
    }
}
