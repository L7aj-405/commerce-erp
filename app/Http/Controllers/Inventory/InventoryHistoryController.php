<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryPeriodClosure;
use App\Models\Organization;
use App\Models\User;
use App\Services\ActiveTenantContext;
use App\Services\Inventory\History\InventoryClosedPeriodGuard;
use App\Services\Inventory\History\InventoryPeriodReconciliation;
use App\Services\Inventory\InventoryHistoryViews;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * INV-02: inventory history (as of a date), period reconciliation, year-over-year comparison and period closings. Live only.
 * Reading needs inventory.periods.view; values also need inventory.valuation.view and product_cost.view. Closing and
 * reopening check their own permissions in the action.
 */
class InventoryHistoryController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private readonly InventoryHistoryViews $views) {}

    public function asOf(Request $request, ActiveTenantContext $context): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $input = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']] + $this->rules($organization));
        $filters = $this->filters($input);
        $date = $input['date'] ?? now()->toDateString();
        $group = $this->views->group($input['group'] ?? null, $filters['warehouse_id']);
        $values = $this->views->canSeeValues($user, $organization);
        $rows = $this->paginate($request, $this->views->asOf($organization, $date, $group, $filters, $values));

        return Inertia::render('Inventory/History/AsOf', [
            'rows' => $this->withProducts($organization, $rows),
            'filters' => $this->echoFilters($input) + ['date' => $date, 'group' => $group],
        ] + $this->shared($organization, $user));
    }

    public function reconciliation(Request $request, ActiveTenantContext $context): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $input = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ] + $this->rules($organization));
        $filters = $this->filters($input);
        $from = $input['from'] ?? now()->startOfYear()->toDateString();
        $to = $input['to'] ?? now()->toDateString();
        $this->views->assertRange($from, $to);
        $group = $this->views->group($input['group'] ?? null, $filters['warehouse_id']);
        $result = $this->views->reconciliation($organization, $from, $to, $group, $filters, $this->views->canSeeValues($user, $organization));

        return Inertia::render('Inventory/History/Reconciliation', [
            'rows' => $this->withProducts($organization, $this->paginate($request, $result['rows'])),
            'totals' => $result['totals'],
            'checks' => $result['checks'],
            'filters' => $this->echoFilters($input) + ['from' => $from, 'to' => $to, 'group' => $group],
        ] + $this->shared($organization, $user));
    }

    public function comparison(Request $request, ActiveTenantContext $context): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $input = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:'.now()->year],
            'class' => ['nullable', Rule::in(InventoryHistoryViews::CLASSES)],
        ] + $this->rules($organization));
        $filters = $this->filters($input);
        $year = (int) ($input['year'] ?? now()->year - 1);
        $group = $this->views->group($input['group'] ?? null, $filters['warehouse_id']);
        $values = $this->views->canSeeValues($user, $organization);
        $class = $input['class'] ?? null;
        $result = $this->views->comparison($organization, $year, $group, $filters, $values, $class);
        $rows = array_map(function (array $row) {
            unset($row['current']);

            return $row;
        }, $result['rows']);

        return Inertia::render('Inventory/History/Comparison', [
            'rows' => $this->withProducts($organization, $this->paginate($request, $rows)),
            'current_totals' => $result['current_totals'],
            'previous_totals' => $result['previous_totals'],
            'checks' => $result['checks'],
            'filters' => $this->echoFilters($input) + ['year' => (string) $year, 'group' => $group, 'class' => $class],
            'current_year' => now()->year,
        ] + $this->shared($organization, $user));
    }

    public function closures(Request $request, ActiveTenantContext $context, InventoryClosedPeriodGuard $guard): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $values = $this->views->canSeeValues($user, $organization);
        $closedThrough = $guard->closedThrough((int) $organization->getKey());
        $rows = InventoryPeriodClosure::query()->where('organization_id', $organization->getKey())->with(['closedBy:id,name', 'reopenedBy:id,name'])
            ->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (InventoryPeriodClosure $closure) => $this->views->closureSummary($closure, $values) + [
                'is_last' => $closure->status === 'closed' && $closure->period_end->toDateString() === $closedThrough,
            ]);

        return Inertia::render('Inventory/History/Closures/Index', [
            'rows' => $rows,
            'closed_through' => $closedThrough,
            'yesterday' => now()->subDay()->toDateString(),
        ] + $this->shared($organization, $user));
    }

    public function showClosure(Request $request, ActiveTenantContext $context, int $closure): Response
    {
        [$organization, $user] = $this->guard($request, $context);
        $model = $this->closure($organization, $closure)->load(['closedBy:id,name', 'reopenedBy:id,name']);
        $level = $request->validate(['level' => ['nullable', Rule::in(['organisation', 'warehouse'])]])['level'] ?? 'organisation';
        $values = $this->views->canSeeValues($user, $organization);
        $rows = $this->views->snapshotQuery($model, $level)->paginate(self::PER_PAGE)->withQueryString()
            ->through(fn (object $row) => $this->views->snapshotRow($row, $values));

        return Inertia::render('Inventory/History/Closures/Show', [
            'closure' => $this->views->closureSummary($model, $values),
            'rows' => $rows,
            'filters' => ['level' => $level],
        ] + $this->shared($organization, $user));
    }

    public function storeClosure(Request $request, ActiveTenantContext $context, ManageInventoryPeriodAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context);
        $data = $request->validate([
            'period_end' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $closure = $action->close($user, $organization, $data['period_end'], $data['notes'] ?? null);

        return redirect()->route('inventory.history.closures.show', $closure->getKey())->with('success', 'Période d’inventaire clôturée.');
    }

    public function reopenClosure(Request $request, ActiveTenantContext $context, int $closure, ManageInventoryPeriodAction $action): RedirectResponse
    {
        [$organization, $user] = $this->guard($request, $context);
        $action->reopen($user, $this->closure($organization, $closure), (string) $request->input('reason', ''));

        return redirect()->route('inventory.history.closures.index')->with('success', 'Clôture d’inventaire réouverte.');
    }

    /** @return array{0: Organization, 1: User} */
    private function guard(Request $request, ActiveTenantContext $context): array
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $organization = $context->organizationOrFail();
        /** @var User $user */
        $user = $request->user();
        abort_unless($this->views->canView($user, $organization), 403);

        return [$organization, $user];
    }

    private function closure(Organization $organization, int $id): InventoryPeriodClosure
    {
        return InventoryPeriodClosure::query()->where('organization_id', $organization->getKey())->whereKey($id)->firstOrFail();
    }

    private function rules(Organization $organization): array
    {
        $owned = fn (string $table) => Rule::exists($table, 'id')->where('organization_id', $organization->getKey());

        return [
            'group' => ['nullable', Rule::in([InventoryPeriodReconciliation::GROUP_VARIANT, InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE])],
            'warehouse' => ['nullable', 'integer', $owned('warehouses')],
            'brand' => ['nullable', 'integer', $owned('brands')],
            'category' => ['nullable', 'integer', $owned('categories')],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function filters(array $input): array
    {
        return [
            'warehouse_id' => isset($input['warehouse']) ? (int) $input['warehouse'] : null,
            'search' => $input['search'] ?? null,
            'brand_ids' => isset($input['brand']) ? [(int) $input['brand']] : [],
            'category_ids' => isset($input['category']) ? [(int) $input['category']] : [],
        ];
    }

    private function echoFilters(array $input): array
    {
        $filters = [];
        foreach (['warehouse', 'brand', 'category', 'search'] as $key) {
            $filters[$key] = isset($input[$key]) ? (string) $input[$key] : null;
        }

        return $filters;
    }

    private function shared(Organization $organization, User $user): array
    {
        $options = fn (string $model) => $model::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name']);
        $warehouses = [];
        foreach ($this->views->warehouseNames((int) $organization->getKey()) as $id => $name) {
            $warehouses[] = ['id' => $id, 'name' => $name];
        }

        return [
            'warehouses' => $warehouses,
            'brands' => $options(Brand::class),
            'categories' => $options(Category::class),
            'base_currency' => InventoryCostEngine::baseCurrency(),
            'can' => [
                'values' => $this->views->canSeeValues($user, $organization),
                'movements' => $user->hasPermission($organization, 'inventory.view'),
                'close' => $user->hasPermission($organization, 'inventory.periods.close'),
                'reopen' => $user->hasPermission($organization, 'inventory.periods.reopen'),
            ],
        ];
    }

    /** Totals and checks come from the full set; only the rows are paginated. */
    private function paginate(Request $request, array $rows): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query('page', 1));

        return (new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), $page, self::PER_PAGE,
            ['path' => $request->url()]))->withQueryString();
    }

    private function withProducts(Organization $organization, LengthAwarePaginator $rows): LengthAwarePaginator
    {
        $ids = $this->views->productIds((int) $organization->getKey(), array_column($rows->items(), 'product_variant_id'));

        return $rows->through(fn (array $row) => $row + ['product_id' => $ids[$row['product_variant_id']] ?? null]);
    }
}
