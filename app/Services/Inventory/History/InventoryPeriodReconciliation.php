<?php

namespace App\Services\Inventory\History;

use App\Enums\InventoryCountStatus;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * INV-02 (I-8, D-C8): opening-to-closing reconciliation of a period and year-over-year comparison.
 *
 * Per row: identity (SKU, reference, designation, brand, warehouse), opening quantity, quantities by movement category,
 * theoretical closing (= opening + Σ categories; `identity_gap` must be zero), counted closing and count variance from
 * posted count sessions dated in the period, quarantine held and written off (outside on_hand, information), and the
 * organisation valuation at both ends (average, value, unvalued and untracked quantities, coverage).
 *
 * Grouping `variant` aggregates every warehouse: internal transfers then cancel out (transfers_in + transfers_out). Values
 * are organisation figures (perpetual average per organisation, D-C1), so they are only given on `variant` rows; per-warehouse
 * rows carry quantities and the organisation average, with no allocated value (never an invented figure).
 *
 * Classification (primary, in precedence order): new (no movement before the period, movements in it), exhausted (opening > 0,
 * closing 0), unchanged (no movement in the period), adjusted (adjustment or count variance in the period), active. Flag
 * `unvalued`: closing quantity not fully valued (unvalued or untracked > 0).
 */
class InventoryPeriodReconciliation
{
    public const GROUP_VARIANT = 'variant';

    public const GROUP_VARIANT_WAREHOUSE = 'variant_warehouse';

    public function __construct(private readonly InventoryHistoryService $history) {}

    /**
     * @param  array{warehouse_id?: ?int, variant_ids?: ?list<int>, brand_ids?: ?list<int>, category_ids?: ?list<int>, search?: ?string}  $filters
     * @return array{from: string, to: string, group: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, checks: array<string, mixed>}
     */
    public function build(int $organizationId, string $from, string $to, string $group = self::GROUP_VARIANT_WAREHOUSE, array $filters = []): array
    {
        $from = CarbonImmutable::parse($from)->toDateString();
        $to = CarbonImmutable::parse($to)->toDateString();
        $dayBefore = CarbonImmutable::parse($from)->subDay()->toDateString();
        $warehouseId = isset($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        // One warehouse cannot be set against the organisation valuation: a warehouse filter always groups per warehouse.
        if ($warehouseId !== null) {
            $group = self::GROUP_VARIANT_WAREHOUSE;
        }
        $variantIds = $this->variantFilter($organizationId, $filters);

        $opening = $this->history->quantitiesAsOf($organizationId, $dayBefore, $warehouseId, $variantIds);
        $closing = $this->history->quantitiesAsOf($organizationId, $to, $warehouseId, $variantIds);
        $movements = $this->history->movementsBetween($organizationId, $from, $to, $warehouseId, $variantIds);
        $first = $this->history->firstMovementDays($organizationId, $warehouseId, $variantIds);
        $quarantine = $this->history->quarantineAsOf($organizationId, $to);
        $conditions = $this->history->conditionMovementsBetween($organizationId, $from, $to);
        $counts = $this->countedInPeriod($organizationId, $from, $to, $warehouseId);

        // Goods held only in quarantine or written off in the period also get a row (quarantine is a reported column).
        $conditionKeys = array_values(array_filter(array_unique(array_merge(array_keys($quarantine), array_keys($conditions))),
            fn (string $key) => $warehouseId === null || (int) explode(':', $key)[0] === $warehouseId));
        $keys = array_unique(array_merge(array_keys($opening), array_keys($closing), array_keys($movements), array_keys($counts), $conditionKeys));
        $pairs = [];
        foreach ($keys as $key) {
            [$wh, $variant] = array_map('intval', explode(':', $key));
            if ($variantIds !== null && ! in_array($variant, $variantIds, true)) {
                continue;
            }
            $pairs[$key] = [$wh, $variant];
        }
        $allVariants = array_values(array_unique(array_map(fn (array $pair) => $pair[1], $pairs)));
        $valueOpen = $this->history->valuationAsOf($organizationId, $dayBefore, $allVariants);
        $valueClose = $this->history->valuationAsOf($organizationId, $to, $allVariants);
        $valueMoves = $this->history->valueMovementsBetween($organizationId, $from, $to, $allVariants);
        $identity = $this->identity($organizationId, $allVariants);
        $warehouses = DB::table('warehouses')->where('organization_id', $organizationId)->pluck('name', 'id');

        $categories = array_keys(InventoryHistoryService::CATEGORIES);
        $rows = [];
        foreach ($pairs as $key => [$wh, $variant]) {
            $rowKey = $group === self::GROUP_VARIANT ? (string) $variant : $key;
            $row = $rows[$rowKey] ?? $this->emptyRow($categories) + [
                'product_variant_id' => $variant,
                'warehouse_id' => $group === self::GROUP_VARIANT ? null : $wh,
                'warehouse' => $group === self::GROUP_VARIANT ? null : ($warehouses[$wh] ?? null),
                'warehouses' => [],
            ] + ($identity[$variant] ?? ['sku' => null, 'reference' => null, 'barcode' => null, 'designation' => null, 'brand' => null]);
            $row['warehouses'][$wh] = $warehouses[$wh] ?? (string) $wh;
            $row['opening_quantity'] = InventoryQuantity::add($row['opening_quantity'], $opening[$key] ?? '0');
            $row['closing_quantity'] = InventoryQuantity::add($row['closing_quantity'], $closing[$key] ?? '0');
            foreach ($categories as $category) {
                $row[$category] = InventoryQuantity::add($row[$category], $movements[$key][$category] ?? '0');
            }
            $row['movement_count'] += (int) ($movements[$key]['_movements'] ?? 0);
            $row['quarantine_held'] = InventoryQuantity::add($row['quarantine_held'], $quarantine[$key] ?? '0');
            $row['written_off'] = InventoryQuantity::add($row['written_off'], ltrim($conditions[$key]['quarantine_written_off'] ?? '0', '-'));
            $row['written_off'] = InventoryQuantity::add($row['written_off'], ltrim($conditions[$key]['damaged_written_off'] ?? '0', '-'));
            if (isset($counts[$key])) {
                $row['counted_quantity'] = InventoryQuantity::add($row['counted_quantity'] ?? '0', $counts[$key]['counted']);
                $row['count_sessions'] = array_values(array_unique(array_merge($row['count_sessions'], [$counts[$key]['session_number']])));
            }
            $firstDay = $first[$key] ?? null;
            $row['_had_before'] = ($row['_had_before'] ?? false) || ($firstDay !== null && $firstDay < $from);
            $rows[$rowKey] = $row;
        }

        $totals = $this->emptyRow($categories) + ['opening_value' => '0.0000', 'closing_value' => '0.0000', 'rows' => 0, 'identity_gaps' => 0, 'unvalued_rows' => 0, 'by_class' => []];
        $out = [];
        foreach ($rows as $row) {
            $theoretical = $row['opening_quantity'];
            foreach ($categories as $category) {
                $theoretical = InventoryQuantity::add($theoretical, $row[$category]);
            }
            $row['theoretical_closing'] = $theoretical;
            $row['identity_gap'] = InventoryQuantity::subtract($row['closing_quantity'], $theoretical);
            $row['internal_transfers_net'] = InventoryQuantity::add($row['transfers_in'], $row['transfers_out']);
            $row['inventory_variance'] = $row['count_variances'];
            $this->valuation($row, $valueOpen, $valueClose, $valueMoves, $group);
            $row['class'] = $this->classify($row);
            $row['flags'] = array_values(array_filter([
                $row['closing_fully_valued'] === false ? 'unvalued' : null,
                $row['counted_quantity'] !== null ? 'counted' : null,
            ]));
            $row['warehouses'] = array_values($row['warehouses']);
            unset($row['_had_before']);

            foreach (array_merge(['opening_quantity', 'closing_quantity', 'theoretical_closing'], $categories) as $field) {
                $totals[$field] = InventoryQuantity::add($totals[$field] ?? '0', $row[$field]);
            }
            if ($row['opening_value'] !== null) {
                $totals['opening_value'] = ValuationMath::add($totals['opening_value'], $row['opening_value']);
            }
            if ($row['closing_value'] !== null) {
                $totals['closing_value'] = ValuationMath::add($totals['closing_value'], $row['closing_value']);
            }
            $totals['rows']++;
            $totals['identity_gaps'] += InventoryQuantity::compare($row['identity_gap'], '0') !== 0 ? 1 : 0;
            $totals['unvalued_rows'] += in_array('unvalued', $row['flags'], true) ? 1 : 0;
            $totals['by_class'][$row['class']] = ($totals['by_class'][$row['class']] ?? 0) + 1;
            $out[] = $row;
        }
        usort($out, fn (array $a, array $b) => [(string) $a['sku'], (int) $a['product_variant_id'], (int) $a['warehouse_id']] <=> [(string) $b['sku'], (int) $b['product_variant_id'], (int) $b['warehouse_id']]);

        return [
            'from' => $from,
            'to' => $to,
            'group' => $group,
            'rows' => $out,
            'totals' => $totals,
            'checks' => [
                'quantity_identity' => $totals['identity_gaps'] === 0,
                // Org-wide, internal transfers must cancel out exactly (both legs are written in one transaction).
                'transfers_cancel_out' => $warehouseId !== null || InventoryQuantity::compare(InventoryQuantity::add($totals['transfers_in'], $totals['transfers_out']), '0') === 0,
            ],
        ];
    }

    /**
     * Year-over-year: the reconciliation of year N and of year N−1 side by side per variant (or variant and warehouse).
     * `continuity` checks Closing(N−1) = Opening(N) for every row (I-8).
     *
     * @return array<string, mixed>
     */
    public function compareYears(int $organizationId, int $year, string $group = self::GROUP_VARIANT, array $filters = []): array
    {
        $current = $this->build($organizationId, "{$year}-01-01", "{$year}-12-31", $group, $filters);
        $previous = $this->build($organizationId, ($year - 1).'-01-01', ($year - 1).'-12-31', $group, $filters);
        $key = fn (array $row) => $row['product_variant_id'].':'.($row['warehouse_id'] ?? '');
        $byKey = [];
        foreach ($previous['rows'] as $row) {
            $byKey[$key($row)]['previous'] = $row;
        }
        foreach ($current['rows'] as $row) {
            $byKey[$key($row)]['current'] = $row;
        }
        $rows = [];
        $breaks = 0;
        foreach ($byKey as $pair) {
            $cur = $pair['current'] ?? null;
            $prev = $pair['previous'] ?? null;
            $base = $cur ?? $prev;
            $prevClosing = $prev['closing_quantity'] ?? '0.0000';
            $curOpening = $cur['opening_quantity'] ?? $prevClosing;
            $continuity = InventoryQuantity::compare($prevClosing, $curOpening) === 0;
            $breaks += $continuity ? 0 : 1;
            $rows[] = [
                'product_variant_id' => $base['product_variant_id'], 'warehouse_id' => $base['warehouse_id'], 'warehouse' => $base['warehouse'],
                'sku' => $base['sku'], 'reference' => $base['reference'], 'designation' => $base['designation'], 'brand' => $base['brand'],
                'previous_closing_quantity' => $prevClosing,
                'current_closing_quantity' => $cur['closing_quantity'] ?? $prevClosing,
                'quantity_change' => InventoryQuantity::subtract($cur['closing_quantity'] ?? $prevClosing, $prevClosing),
                'previous_closing_value' => $prev['closing_value'] ?? null,
                'current_closing_value' => $cur['closing_value'] ?? null,
                'value_change' => isset($prev['closing_value'], $cur['closing_value']) ? ValuationMath::sub($cur['closing_value'], $prev['closing_value']) : null,
                'previous_class' => $prev['class'] ?? null,
                'current_class' => $cur['class'] ?? 'unchanged',
                'current' => $cur,
                'continuity' => $continuity,
            ];
        }
        usort($rows, fn (array $a, array $b) => [(string) $a['sku'], (int) $a['product_variant_id'], (int) $a['warehouse_id']] <=> [(string) $b['sku'], (int) $b['product_variant_id'], (int) $b['warehouse_id']]);

        return ['year' => $year, 'group' => $group, 'rows' => $rows, 'current_totals' => $current['totals'], 'previous_totals' => $previous['totals'],
            'checks' => ['continuity' => $breaks === 0, 'continuity_breaks' => $breaks] + $current['checks']];
    }

    /** @param array<string, mixed> $row */
    private function classify(array $row): string
    {
        $opening = InventoryQuantity::compare($row['opening_quantity'], '0');
        $closing = InventoryQuantity::compare($row['closing_quantity'], '0');
        if (! $row['_had_before'] && $row['movement_count'] > 0) {
            return 'new';
        }
        if ($opening > 0 && $closing === 0) {
            return 'exhausted';
        }
        if ($row['movement_count'] === 0) {
            return 'unchanged';
        }
        if (InventoryQuantity::compare($row['adjustments'], '0') !== 0 || InventoryQuantity::compare($row['count_variances'], '0') !== 0) {
            return 'adjusted';
        }

        return 'active';
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $open
     * @param  array<int, array<string, mixed>>  $close
     * @param  array<int, array<string, string>>  $moves
     */
    private function valuation(array &$row, array $open, array $close, array $moves, string $group): void
    {
        $variant = (int) $row['product_variant_id'];
        $o = $open[$variant] ?? null;
        $c = $close[$variant] ?? null;
        $row['opening_average'] = $o['average'] ?? null;
        $row['closing_average'] = $c['average'] ?? null;
        $row['opening_valuation_available'] = $o !== null;
        $row['closing_valuation_available'] = $c !== null;
        $row['opening_unvalued_quantity'] = $o['unvalued'] ?? null;
        $row['closing_unvalued_quantity'] = $c['unvalued'] ?? null;
        $row['opening_value'] = null;
        $row['closing_value'] = null;
        $row['value_movements'] = [];
        $row['closing_untracked_quantity'] = null;
        $row['closing_coverage'] = null;
        if ($group === self::GROUP_VARIANT) {
            // A quantity with nothing valued (unvalued or untracked only) has no value: NULL, never 0.
            $row['opening_value'] = $this->valueOf($o, $row['opening_quantity']);
            $row['closing_value'] = $this->valueOf($c, $row['closing_quantity']);
            $row['value_movements'] = $moves[$variant] ?? [];
            // Quantity with no valuation history at all (before the first entry): untracked, not unvalued.
            $tracked = $c === null ? '0.0000' : ValuationMath::add($c['valued'], $c['unvalued']);
            $row['closing_untracked_quantity'] = ValuationMath::sub(ValuationMath::round4($row['closing_quantity']), $tracked);
            $row['closing_coverage'] = ValuationMath::isPositive(ValuationMath::round4($row['closing_quantity']))
                ? ValuationMath::div($c['valued'] ?? '0.0000', ValuationMath::round4($row['closing_quantity'])) : null;
        }
        $fully = $c !== null && ValuationMath::isZero($c['unvalued'] ?? '0')
            && ($group !== self::GROUP_VARIANT || ValuationMath::isZero($row['closing_untracked_quantity'] ?? '0'));
        $row['closing_fully_valued'] = InventoryQuantity::compare($row['closing_quantity'], '0') === 0 ? true : $fully;
    }

    /** @param array<string, mixed>|null $valuation */
    private function valueOf(?array $valuation, string $quantity): ?string
    {
        if ($valuation === null || $valuation['value'] === null) {
            return null;
        }
        if (ValuationMath::isZero($valuation['valued']) && InventoryQuantity::compare($quantity, '0') !== 0) {
            return null;
        }

        return $valuation['value'];
    }

    /** @return array<string, array{counted: string, session_number: string}> latest posted count per (warehouse, variant) */
    private function countedInPeriod(int $organizationId, string $from, string $to, ?int $warehouseId): array
    {
        $rows = DB::table('inventory_count_lines as l')
            ->join('inventory_count_sessions as s', 's.id', '=', 'l.inventory_count_session_id')
            ->where('s.organization_id', $organizationId)
            ->whereIn('s.status', [InventoryCountStatus::Posted->value, InventoryCountStatus::Closed->value])
            ->whereDate('s.count_date', '>=', $from)->whereDate('s.count_date', '<=', $to)
            ->when($warehouseId !== null, fn ($q) => $q->where('s.warehouse_id', $warehouseId))
            ->orderBy('s.count_date')->orderBy('s.id')
            ->get(['s.warehouse_id', 'l.product_variant_id', 'l.counted_quantity', 's.session_number']);
        $result = [];
        foreach ($rows as $row) {
            $result[$row->warehouse_id.':'.$row->product_variant_id] = ['counted' => InventoryQuantity::normalize((string) $row->counted_quantity), 'session_number' => $row->session_number];
        }

        return $result;
    }

    /** @return list<int>|null */
    private function variantFilter(int $organizationId, array $filters): ?array
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($filters['variant_ids'] ?? []))));
        $brands = array_values(array_filter(array_map('intval', (array) ($filters['brand_ids'] ?? []))));
        $categories = array_values(array_filter(array_map('intval', (array) ($filters['category_ids'] ?? []))));
        $search = trim((string) ($filters['search'] ?? ''));
        if ($ids === [] && $brands === [] && $categories === [] && $search === '') {
            return null;
        }
        $query = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('v.organization_id', $organizationId);
        if ($ids !== []) {
            $query->whereIn('v.id', $ids);
        }
        if ($brands !== []) {
            $query->whereIn('p.brand_id', $brands);
        }
        if ($categories !== []) {
            $query->whereIn('p.default_category_id', $categories);
        }
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('v.sku', 'like', $like)->orWhere('v.reference', 'like', $like)->orWhere('v.barcode', 'like', $like)->orWhere('p.name', 'like', $like));
        }

        return $query->pluck('v.id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, array{sku: ?string, reference: ?string, barcode: ?string, designation: ?string, brand: ?string}> */
    private function identity(int $organizationId, array $variantIds): array
    {
        $result = [];
        foreach (array_chunk($variantIds, 500) as $chunk) {
            DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
                ->where('v.organization_id', $organizationId)->whereIn('v.id', $chunk)
                ->get(['v.id', 'v.sku', 'v.reference', 'v.barcode', 'v.label', 'p.name', 'b.name as brand'])
                ->each(function ($row) use (&$result) {
                    $result[(int) $row->id] = [
                        'sku' => $row->sku, 'reference' => $row->reference, 'barcode' => $row->barcode,
                        'designation' => trim($row->name.($row->label ? ' — '.$row->label : '')), 'brand' => $row->brand,
                    ];
                });
        }

        return $result;
    }

    /** @param list<string> $categories @return array<string, mixed> */
    private function emptyRow(array $categories): array
    {
        $row = ['opening_quantity' => '0.0000', 'closing_quantity' => '0.0000', 'movement_count' => 0, 'quarantine_held' => '0.0000',
            'written_off' => '0.0000', 'counted_quantity' => null, 'count_sessions' => []];
        foreach ($categories as $category) {
            $row[$category] = '0.0000';
        }

        return $row;
    }
}
