<?php

namespace App\Services\Inventory\History;

use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * INV-02 (P-35): inventory as of any date, rebuilt from the immutable ledgers — never from current prices.
 *
 * - Quantity: Σ inventory_movements.quantity by effective date (occurred_at, else the creation day — the same rule the
 *   cost engine uses for valuation entries), per (warehouse, variant).
 * - Value: Σ inventory_valuation_entries (affects_state) by effective_date, per variant (perpetual average per
 *   organisation, D-C1). `valuation_available` is false before a variant's first entry: its quantity then is
 *   `untracked` (history before PUR-06), which is different from `unvalued` (tracked, cost unknown). Neither is zero.
 * - Quarantine (outside on_hand): Σ condition-ledger quantities by creation day.
 */
class InventoryHistoryService
{
    /** Movement categories of the period reconciliation (I-8). Unknown future types fall into `other`. */
    public const CATEGORIES = [
        'opening' => ['opening'],
        'receipts' => ['supplier_receipt'],
        'receipt_reversals' => ['supplier_receipt_reversal'],
        'sales' => ['reservation_consumed'],
        'customer_returns' => ['customer_return'],
        'supplier_returns' => ['supplier_return'],
        'transfers_in' => ['transfer_in'],
        'transfers_out' => ['transfer_out'],
        'adjustments' => ['adjustment_in', 'adjustment_out'],
        'count_variances' => [], // adjustments posted by an inventory count (reference_type)
        'other' => [],
    ];

    /** Bound "effective day ≤ $date" on inventory_movements (alias m). */
    public function onOrBefore(Builder $query, string $date, string $alias = 'm'): Builder
    {
        $next = CarbonImmutable::parse($date)->addDay()->format('Y-m-d 00:00:00');

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNotNull("{$alias}.occurred_at")->whereDate("{$alias}.occurred_at", '<=', $date))
            ->orWhere(fn (Builder $q) => $q->whereNull("{$alias}.occurred_at")->where("{$alias}.created_at", '<', $next)));
    }

    /** Bound "$from ≤ effective day ≤ $to". */
    public function between(Builder $query, string $from, string $to, string $alias = 'm'): Builder
    {
        $start = CarbonImmutable::parse($from)->format('Y-m-d 00:00:00');
        $next = CarbonImmutable::parse($to)->addDay()->format('Y-m-d 00:00:00');

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNotNull("{$alias}.occurred_at")->whereDate("{$alias}.occurred_at", '>=', $from)->whereDate("{$alias}.occurred_at", '<=', $to))
            ->orWhere(fn (Builder $q) => $q->whereNull("{$alias}.occurred_at")->where("{$alias}.created_at", '>=', $start)->where("{$alias}.created_at", '<', $next)));
    }

    /**
     * @param  list<int>|null  $variantIds
     * @return array<string, string> "warehouseId:variantId" => quantity (zero rows omitted)
     */
    public function quantitiesAsOf(int $organizationId, string $date, ?int $warehouseId = null, ?array $variantIds = null): array
    {
        $query = DB::table('inventory_movements as m')->where('m.organization_id', $organizationId);
        $this->onOrBefore($query, $date);
        $this->filter($query, $warehouseId, $variantIds);
        $result = [];
        foreach ($query->groupBy('m.warehouse_id', 'm.product_variant_id')->selectRaw('m.warehouse_id, m.product_variant_id, SUM(m.quantity) as qty')->cursor() as $row) {
            $qty = InventoryQuantity::normalize((string) $row->qty);
            if (InventoryQuantity::compare($qty, InventoryQuantity::ZERO) !== 0) {
                $result[$row->warehouse_id.':'.$row->product_variant_id] = $qty;
            }
        }

        return $result;
    }

    /**
     * Σ quantity per (warehouse, variant, category) with $from ≤ effective day ≤ $to.
     *
     * @param  list<int>|null  $variantIds
     * @return array<string, array<string, string>> "warehouseId:variantId" => category => quantity
     */
    public function movementsBetween(int $organizationId, string $from, string $to, ?int $warehouseId = null, ?array $variantIds = null): array
    {
        $countType = PostInventoryCountAction::REFERENCE_TYPE;
        $query = DB::table('inventory_movements as m')->where('m.organization_id', $organizationId);
        $this->between($query, $from, $to);
        $this->filter($query, $warehouseId, $variantIds);
        $rows = $query->groupBy('m.warehouse_id', 'm.product_variant_id', 'm.movement_type', DB::raw("CASE WHEN m.reference_type = '{$countType}' THEN 1 ELSE 0 END"))
            ->selectRaw("m.warehouse_id, m.product_variant_id, m.movement_type, CASE WHEN m.reference_type = '{$countType}' THEN 1 ELSE 0 END as is_count, SUM(m.quantity) as qty, COUNT(*) as n")
            ->cursor();
        $result = [];
        foreach ($rows as $row) {
            $category = (int) $row->is_count === 1 ? 'count_variances' : $this->category((string) $row->movement_type);
            $key = $row->warehouse_id.':'.$row->product_variant_id;
            $result[$key][$category] = InventoryQuantity::add($result[$key][$category] ?? InventoryQuantity::ZERO, InventoryQuantity::normalize((string) $row->qty));
            $result[$key]['_movements'] = (string) ((int) ($result[$key]['_movements'] ?? 0) + (int) $row->n);
        }

        return $result;
    }

    /**
     * Earliest effective day of any movement per (warehouse, variant) — classification of new products.
     *
     * @param  list<int>|null  $variantIds
     * @return array<string, string>
     */
    public function firstMovementDays(int $organizationId, ?int $warehouseId = null, ?array $variantIds = null): array
    {
        $query = DB::table('inventory_movements as m')->where('m.organization_id', $organizationId);
        $this->filter($query, $warehouseId, $variantIds);
        $result = [];
        foreach ($query->groupBy('m.warehouse_id', 'm.product_variant_id')
            ->selectRaw('m.warehouse_id, m.product_variant_id, MIN(m.occurred_at) as first_occurred, MIN(m.created_at) as first_created')->cursor() as $row) {
            $days = array_filter([
                $row->first_occurred ? substr((string) $row->first_occurred, 0, 10) : null,
                $row->first_created ? substr((string) $row->first_created, 0, 10) : null,
            ]);
            $result[$row->warehouse_id.':'.$row->product_variant_id] = min($days);
        }

        return $result;
    }

    /**
     * Organisation valuation per variant as of $date.
     *
     * @param  list<int>|null  $variantIds
     * @return array<int, array{valued: string, unvalued: string, value: string, average: ?string, available: bool}>
     */
    public function valuationAsOf(int $organizationId, string $date, ?array $variantIds = null): array
    {
        $query = DB::table('inventory_valuation_entries as e')->where('e.organization_id', $organizationId)
            ->where('e.affects_state', true)->whereDate('e.effective_date', '<=', $date);
        if ($variantIds !== null) {
            $query->whereIn('e.product_variant_id', $variantIds === [] ? [0] : $variantIds);
        }
        $result = [];
        foreach ($query->groupBy('e.product_variant_id')
            ->selectRaw('e.product_variant_id, SUM(e.valued_quantity_delta) as valued, SUM(e.unvalued_quantity_delta) as unvalued, SUM(e.value_delta) as value')->cursor() as $row) {
            $valued = ValuationMath::round4((string) $row->valued);
            $unvalued = ValuationMath::round4((string) $row->unvalued);
            $value = ValuationMath::round4((string) $row->value);
            $result[(int) $row->product_variant_id] = [
                'valued' => $valued,
                'unvalued' => $unvalued,
                // Stock held only at unknown cost has no value (NULL), never 0 (INV-H6).
                'value' => ValuationMath::isZero($valued) && ! ValuationMath::isZero($unvalued) ? null : $value,
                'average' => ValuationMath::isPositive($valued) ? ValuationMath::div($value, $valued) : null,
                'available' => true,
            ];
        }

        return $result;
    }

    /**
     * Σ value_delta per variant and category with $from ≤ effective_date ≤ $to (value reconciliation).
     *
     * @return array<int, array<string, string>> variant => category => value
     */
    public function valueMovementsBetween(int $organizationId, string $from, string $to, ?array $variantIds = null): array
    {
        $countType = PostInventoryCountAction::REFERENCE_TYPE;
        $query = DB::table('inventory_valuation_entries as e')
            ->leftJoin('inventory_movements as m', fn ($join) => $join->on('m.id', '=', 'e.inventory_movement_id')->on('m.organization_id', '=', 'e.organization_id'))
            ->where('e.organization_id', $organizationId)->where('e.affects_state', true)
            ->whereDate('e.effective_date', '>=', $from)->whereDate('e.effective_date', '<=', $to);
        if ($variantIds !== null) {
            $query->whereIn('e.product_variant_id', $variantIds === [] ? [0] : $variantIds);
        }
        $result = [];
        foreach ($query->groupBy('e.product_variant_id', 'e.entry_type', 'm.movement_type', DB::raw("CASE WHEN m.reference_type = '{$countType}' THEN 1 ELSE 0 END"))
            ->selectRaw("e.product_variant_id, e.entry_type, m.movement_type, CASE WHEN m.reference_type = '{$countType}' THEN 1 ELSE 0 END as is_count, SUM(e.value_delta) as value")->cursor() as $row) {
            $category = match (true) {
                (int) $row->is_count === 1 => 'count_variances',
                $row->movement_type !== null => $this->category((string) $row->movement_type),
                default => 'entry_'.$row->entry_type, // initialisation, opening declarations, price adjustments, credit notes
            };
            $variant = (int) $row->product_variant_id;
            $result[$variant][$category] = ValuationMath::add($result[$variant][$category] ?? ValuationMath::ZERO, ValuationMath::round4((string) $row->value));
        }

        return $result;
    }

    /**
     * Quarantine held per (warehouse, variant) as of $date, and written-off (losses) quantities in a period.
     *
     * @return array<string, string>
     */
    public function quarantineAsOf(int $organizationId, string $date): array
    {
        $next = CarbonImmutable::parse($date)->addDay()->format('Y-m-d 00:00:00');
        $result = [];
        foreach (DB::table('inventory_condition_movements')->where('organization_id', $organizationId)->where('condition', 'quarantine')
            ->where('created_at', '<', $next)->groupBy('warehouse_id', 'product_variant_id')
            ->selectRaw('warehouse_id, product_variant_id, SUM(quantity) as qty')->cursor() as $row) {
            $qty = InventoryQuantity::normalize((string) $row->qty);
            if (InventoryQuantity::compare($qty, InventoryQuantity::ZERO) > 0) {
                $result[$row->warehouse_id.':'.$row->product_variant_id] = $qty;
            }
        }

        return $result;
    }

    /** @return array<string, array<string, string>> "warehouseId:variantId" => kind (received|released|written_off) => quantity */
    public function conditionMovementsBetween(int $organizationId, string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from)->format('Y-m-d 00:00:00');
        $next = CarbonImmutable::parse($to)->addDay()->format('Y-m-d 00:00:00');
        $result = [];
        foreach (DB::table('inventory_condition_movements')->where('organization_id', $organizationId)
            ->where('created_at', '>=', $start)->where('created_at', '<', $next)
            ->groupBy('warehouse_id', 'product_variant_id', 'condition', 'kind')
            ->selectRaw('warehouse_id, product_variant_id, '.DB::getQueryGrammar()->wrap('condition').' as cond, kind, SUM(quantity) as qty')->cursor() as $row) {
            $key = $row->warehouse_id.':'.$row->product_variant_id;
            $kind = $row->cond.'_'.$row->kind;
            $result[$key][$kind] = InventoryQuantity::add($result[$key][$kind] ?? InventoryQuantity::ZERO, InventoryQuantity::normalize((string) $row->qty));
        }

        return $result;
    }

    public function category(string $movementType): string
    {
        foreach (self::CATEGORIES as $category => $types) {
            if (in_array($movementType, $types, true)) {
                return $category;
            }
        }

        return 'other';
    }

    /** @param  list<int>|null  $variantIds */
    private function filter(Builder $query, ?int $warehouseId, ?array $variantIds): void
    {
        if ($warehouseId !== null) {
            $query->where('m.warehouse_id', $warehouseId);
        }
        if ($variantIds !== null) {
            $query->whereIn('m.product_variant_id', $variantIds === [] ? [0] : $variantIds);
        }
    }
}
