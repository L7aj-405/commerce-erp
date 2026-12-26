<?php

namespace App\Services\Inventory;

use App\Models\InventoryPeriodClosure;
use App\Models\Organization;
use App\Models\User;
use App\Services\Inventory\History\InventoryHistoryService;
use App\Services\Inventory\History\InventoryPeriodReconciliation;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-02 T02: what the history screens and their exports show, built on the history services (never recalculated elsewhere).
 *
 * - Valuation figures are removed here, server side, without inventory.valuation.view AND product_cost.view.
 * - An unknown value stays NULL (never zero). "untracked" (no valuation history) and "unvalued" (cost unknown) differ.
 * - A warehouse filter forces the per-warehouse grouping: values are organisation figures and are never set against the
 *   quantity of one warehouse.
 */
class InventoryHistoryViews
{
    public const MAX_RANGE_YEARS = 3;

    public const CLASSES = ['new', 'exhausted', 'unchanged', 'adjusted', 'active', 'unvalued'];

    /** Fields of a reconciliation row that only a member allowed to see costs receives. */
    private const VALUE_FIELDS = ['opening_average', 'closing_average', 'opening_value', 'closing_value', 'value_movements',
        'opening_valuation_available', 'closing_valuation_available', 'opening_unvalued_quantity', 'closing_unvalued_quantity',
        'closing_untracked_quantity', 'closing_coverage', 'closing_fully_valued', 'valuation_status'];

    public function __construct(
        private readonly InventoryHistoryService $history,
        private readonly InventoryPeriodReconciliation $reconciliation,
    ) {}

    public function canView(User $user, Organization $organization): bool
    {
        return ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organization, 'inventory.periods.view');
    }

    public function canSeeValues(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'inventory.valuation.view') && $user->hasPermission($organization, 'product_cost.view');
    }

    public function group(?string $group, ?int $warehouseId): string
    {
        if ($warehouseId !== null) {
            return InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE;
        }

        return $group === InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE ? $group : InventoryPeriodReconciliation::GROUP_VARIANT;
    }

    public function assertRange(string $from, string $to): void
    {
        if ($to < $from) {
            throw ValidationException::withMessages(['to' => 'La date de fin précède la date de début.']);
        }
        if ($to > CarbonImmutable::parse($from)->addYears(self::MAX_RANGE_YEARS)->subDay()->toDateString()) {
            throw ValidationException::withMessages(['to' => 'La période est limitée à '.self::MAX_RANGE_YEARS.' ans.']);
        }
    }

    /**
     * @param  array{warehouse_id?: ?int, search?: ?string, brand_ids?: list<int>, category_ids?: list<int>}  $filters
     * @return list<array<string, mixed>>
     */
    public function asOf(Organization $organization, string $date, string $group, array $filters, bool $values): array
    {
        $orgId = (int) $organization->getKey();
        $warehouseId = $filters['warehouse_id'] ?? null;
        $quantities = $this->history->quantitiesAsOf($orgId, $date, $warehouseId, $this->variantIds($orgId, $filters));
        $byWarehouse = $group === InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE;
        $grouped = [];
        foreach ($quantities as $key => $quantity) {
            [$warehouse, $variant] = array_map('intval', explode(':', $key));
            $rowKey = $byWarehouse ? $key : (string) $variant;
            $grouped[$rowKey] ??= ['variant' => $variant, 'warehouse' => $byWarehouse ? $warehouse : null, 'quantity' => InventoryQuantity::ZERO];
            $grouped[$rowKey]['quantity'] = InventoryQuantity::add($grouped[$rowKey]['quantity'], $quantity);
        }
        $variants = array_values(array_unique(array_column($grouped, 'variant')));
        $identity = $this->identity($orgId, $variants);
        $warehouses = $this->warehouseNames($orgId);
        $valuation = $values && ! $byWarehouse ? $this->history->valuationAsOf($orgId, $date, $variants) : [];

        $rows = [];
        foreach ($grouped as $item) {
            $row = ['product_variant_id' => $item['variant'], 'warehouse_id' => $item['warehouse'],
                'warehouse' => $item['warehouse'] === null ? null : ($warehouses[$item['warehouse']] ?? null),
                'quantity' => $item['quantity']] + ($identity[$item['variant']] ?? $this->noIdentity());
            if ($values && ! $byWarehouse) {
                $v = $valuation[$item['variant']] ?? null;
                $quantity = ValuationMath::round4($item['quantity']);
                $untracked = ValuationMath::sub($quantity, $v === null ? '0.0000' : ValuationMath::add($v['valued'], $v['unvalued']));
                $unvalued = $v['unvalued'] ?? null;
                $row += [
                    'valued_quantity' => $v['valued'] ?? null,
                    'unvalued_quantity' => $unvalued,
                    'untracked_quantity' => $untracked,
                    'value' => $this->knownValue($v['value'] ?? null, $v['average'] ?? null, $item['quantity']),
                    'average' => $v['average'] ?? null,
                    'coverage' => ValuationMath::isPositive($quantity) ? ValuationMath::div($v['valued'] ?? '0.0000', $quantity) : null,
                    'valuation_status' => $this->status($untracked, $unvalued),
                ];
            }
            $rows[] = $row;
        }
        usort($rows, fn (array $a, array $b) => [(string) $a['sku'], $a['product_variant_id'], (int) $a['warehouse_id']] <=> [(string) $b['sku'], $b['product_variant_id'], (int) $b['warehouse_id']]);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function reconciliation(Organization $organization, string $from, string $to, string $group, array $filters, bool $values): array
    {
        $result = $this->reconciliation->build((int) $organization->getKey(), $from, $to, $group, $filters);
        $known = ['opening_value' => false, 'closing_value' => false];
        $rows = [];
        foreach ($result['rows'] as $row) {
            $row = $this->row($row, $group, $values);
            $known['opening_value'] = $known['opening_value'] || ($row['opening_value'] ?? null) !== null;
            $known['closing_value'] = $known['closing_value'] || ($row['closing_value'] ?? null) !== null;
            $rows[] = $row;
        }
        $result['rows'] = $rows;
        $result['totals'] = $this->totals($result['totals'], $values, $known);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed> each row keeps the year-N reconciliation row under `current` (exports only)
     */
    public function comparison(Organization $organization, int $year, string $group, array $filters, bool $values, ?string $class = null): array
    {
        $result = $this->reconciliation->compareYears((int) $organization->getKey(), $year, $group, $filters);
        $rows = [];
        $previousKnown = false;
        $currentKnown = false;
        foreach ($result['rows'] as $row) {
            $current = $row['current'] === null ? null : $this->row($row['current'], $group, $values);
            $row['current'] = $current;
            $row['flags'] = $current['flags'] ?? [];
            if ($values) {
                // The opening of year N is the state at the end of N−1.
                $previousValue = $current === null ? $row['previous_closing_value'] : $current['opening_value'];
                $currentValue = $current['closing_value'] ?? null;
                $row['previous_closing_value'] = $previousValue;
                $row['current_closing_value'] = $currentValue;
                $row['value_change'] = $previousValue !== null && $currentValue !== null ? ValuationMath::sub($currentValue, $previousValue) : null;
                $previousKnown = $previousKnown || $previousValue !== null;
                $currentKnown = $currentKnown || $currentValue !== null;
            } else {
                unset($row['previous_closing_value'], $row['current_closing_value'], $row['value_change']);
            }
            if ($class !== null && ($class === 'unvalued' ? ! in_array('unvalued', $row['flags'], true) : $row['current_class'] !== $class)) {
                continue;
            }
            $rows[] = $row;
        }
        $result['rows'] = $rows;
        $result['current_totals'] = $this->totals($result['current_totals'], $values, ['opening_value' => $previousKnown, 'closing_value' => $currentKnown]);
        $result['previous_totals'] = $this->totals($result['previous_totals'], $values, ['opening_value' => false, 'closing_value' => $previousKnown]);

        return $result;
    }

    /** Snapshot rows of a closing: `organisation` (valuation per article) or `warehouse` (quantities). */
    public function snapshotQuery(InventoryPeriodClosure $closure, string $level): Builder
    {
        return DB::table('inventory_period_snapshots as s')
            ->join('product_variants as v', fn ($join) => $join->on('v.id', '=', 's.product_variant_id')->on('v.organization_id', '=', 's.organization_id'))
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('warehouses as w', fn ($join) => $join->on('w.id', '=', 's.warehouse_id')->on('w.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $closure->organization_id)->where('s.inventory_period_closure_id', $closure->getKey())
            ->when($level === 'warehouse', fn (Builder $q) => $q->whereNotNull('s.warehouse_id'), fn (Builder $q) => $q->whereNull('s.warehouse_id'))
            ->orderBy('v.sku')->orderBy('s.id')
            ->select(['s.warehouse_id', 's.product_variant_id', 's.quantity', 's.quarantine_quantity', 's.valued_quantity', 's.unvalued_quantity',
                's.untracked_quantity', 's.value', 's.average_cost', 'v.product_id', 'v.sku', 'v.reference', 'v.barcode',
                'v.label', 'p.name', 'b.name as brand', 'w.name as warehouse']);
    }

    /** @return array<string, mixed> */
    public function snapshotRow(object $row, bool $values): array
    {
        $number = fn ($value) => $value === null ? null : ValuationMath::round4((string) $value);
        $data = [
            'product_variant_id' => (int) $row->product_variant_id,
            'product_id' => (int) $row->product_id,
            'warehouse_id' => $row->warehouse_id === null ? null : (int) $row->warehouse_id,
            'warehouse' => $row->warehouse,
            'sku' => $row->sku, 'reference' => $row->reference, 'barcode' => $row->barcode, 'brand' => $row->brand,
            'designation' => trim($row->name.($row->label ? ' — '.$row->label : '')),
            'quantity' => $number($row->quantity),
            'quarantine_quantity' => $row->warehouse_id === null ? null : $number($row->quarantine_quantity),
        ];
        if ($values && $row->warehouse_id === null) {
            $data += [
                'valued_quantity' => $number($row->valued_quantity),
                'unvalued_quantity' => $number($row->unvalued_quantity),
                'untracked_quantity' => $number($row->untracked_quantity),
                'value' => $this->knownValue($number($row->value), $number($row->average_cost), (string) $row->quantity),
                'average' => $number($row->average_cost),
                'valuation_status' => $this->status($number($row->untracked_quantity), $number($row->unvalued_quantity)),
            ];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function closureSummary(InventoryPeriodClosure $closure, bool $values): array
    {
        $quantity = fn (string $key) => ValuationMath::round4((string) $closure->{$key});
        $data = [
            'id' => (int) $closure->getKey(),
            'period_start' => $closure->period_start?->toDateString(),
            'period_end' => $closure->period_end->toDateString(),
            'status' => $closure->status,
            'notes' => $closure->notes,
            'total_quantity' => $quantity('total_quantity'),
            'snapshot_rows' => (int) $closure->snapshot_rows,
            'closed_by' => $closure->closedBy?->name,
            'closed_at' => $closure->closed_at?->toIso8601String(),
            'reopened_by' => $closure->reopenedBy?->name,
            'reopened_at' => $closure->reopened_at?->toIso8601String(),
            'reopen_reason' => $closure->reopen_reason,
        ];
        if ($values) {
            $unknown = ValuationMath::isZero($quantity('valued_quantity')) && ValuationMath::isZero($quantity('total_value'))
                && (ValuationMath::isPositive($quantity('unvalued_quantity')) || ValuationMath::isPositive($quantity('untracked_quantity')));
            $data += [
                'valued_quantity' => $quantity('valued_quantity'),
                'unvalued_quantity' => $quantity('unvalued_quantity'),
                'untracked_quantity' => $quantity('untracked_quantity'),
                'total_value' => $unknown ? null : $quantity('total_value'),
            ];
        }

        return $data;
    }

    /** @return list<int>|null */
    public function variantIds(int $organizationId, array $filters): ?array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $brands = $filters['brand_ids'] ?? [];
        $categories = $filters['category_ids'] ?? [];
        if ($search === '' && $brands === [] && $categories === []) {
            return null;
        }
        $like = '%'.addcslashes($search, '%_\\').'%';

        return DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('v.organization_id', $organizationId)
            ->when($brands !== [], fn (Builder $q) => $q->whereIn('p.brand_id', $brands))
            ->when($categories !== [], fn (Builder $q) => $q->whereIn('p.default_category_id', $categories))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('v.sku', 'like', $like)->orWhere('v.reference', 'like', $like)
                ->orWhere('v.barcode', 'like', $like)->orWhere('p.name', 'like', $like)))
            ->pluck('v.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Product of each variant, for the movement journal drill-down (it filters by product).
     *
     * @param  list<int>  $variantIds
     * @return array<int, int>
     */
    public function productIds(int $organizationId, array $variantIds): array
    {
        return DB::table('product_variants')->where('organization_id', $organizationId)->whereIn('id', $variantIds)
            ->pluck('product_id', 'id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, string> */
    public function warehouseNames(int $organizationId): array
    {
        return DB::table('warehouses')->where('organization_id', $organizationId)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> */
    private function row(array $row, string $group, bool $values): array
    {
        if (! $values) {
            $row = array_diff_key($row, array_flip(self::VALUE_FIELDS));
            $row['flags'] = array_values(array_diff($row['flags'], ['unvalued']));

            return $row;
        }
        foreach (['opening', 'closing'] as $end) {
            $row["{$end}_value"] = $this->knownValue($row["{$end}_value"], $row["{$end}_average"], $row["{$end}_quantity"]);
        }
        if ($group === InventoryPeriodReconciliation::GROUP_VARIANT) {
            $row['valuation_status'] = $this->status($row['closing_untracked_quantity'], $row['closing_unvalued_quantity']);
        } else {
            // Unvalued quantities are organisation figures: not attributed to one warehouse.
            $row['opening_unvalued_quantity'] = null;
            $row['closing_unvalued_quantity'] = null;
            $row['valuation_status'] = null;
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $totals
     * @param  array{opening_value: bool, closing_value: bool}  $known
     * @return array<string, mixed>
     */
    private function totals(array $totals, bool $values, array $known): array
    {
        if (! $values) {
            unset($totals['opening_value'], $totals['closing_value'], $totals['unvalued_rows']);

            return $totals;
        }
        foreach ($known as $key => $isKnown) {
            $totals[$key] = $isKnown ? $totals[$key] : null;
        }

        return $totals;
    }

    /** A zero amount with stock but no average is not a value: it is unknown. */
    private function knownValue(?string $value, ?string $average, string $quantity): ?string
    {
        if ($value === null || ($average === null && ValuationMath::isZero($value) && InventoryQuantity::compare($quantity, InventoryQuantity::ZERO) > 0)) {
            return null;
        }

        return $value;
    }

    /** valued | unvalued | untracked | mixed (both unvalued and untracked). */
    private function status(?string $untracked, ?string $unvalued): string
    {
        $hasUntracked = $untracked !== null && ValuationMath::isPositive($untracked);
        $hasUnvalued = $unvalued !== null && ValuationMath::isPositive($unvalued);

        return match (true) {
            $hasUntracked && $hasUnvalued => 'mixed',
            $hasUntracked => 'untracked',
            $hasUnvalued => 'unvalued',
            default => 'valued',
        };
    }

    /**
     * @param  list<int>  $variantIds
     * @return array<int, array<string, ?string>>
     */
    private function identity(int $organizationId, array $variantIds): array
    {
        $result = [];
        foreach (array_chunk($variantIds, 500) as $chunk) {
            DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
                ->where('v.organization_id', $organizationId)->whereIn('v.id', $chunk)
                ->get(['v.id', 'v.sku', 'v.reference', 'v.barcode', 'v.label', 'p.name', 'b.name as brand'])
                ->each(function (object $row) use (&$result) {
                    $result[(int) $row->id] = ['sku' => $row->sku, 'reference' => $row->reference, 'barcode' => $row->barcode,
                        'designation' => trim($row->name.($row->label ? ' — '.$row->label : '')), 'brand' => $row->brand];
                });
        }

        return $result;
    }

    /** @return array<string, null> */
    private function noIdentity(): array
    {
        return ['sku' => null, 'reference' => null, 'barcode' => null, 'designation' => null, 'brand' => null];
    }
}
