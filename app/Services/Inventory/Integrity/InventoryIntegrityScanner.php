<?php

namespace App\Services\Inventory\Integrity;

use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Actions\Inventory\ReleaseOrphanReservationAction;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\CustomerReturn;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\SalesOrderProcurement;
use App\Support\InventoryQuantity;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY diagnostics of one organization's Production stock ledger. Every
 * check is one set-based query (plus a safety assessment of the few rows it
 * returns); nothing is ever written.
 *
 * A missing order link alone never makes a reservation an orphan: only
 * ReleaseOrphanReservationAction's rule does, and manual holds are not anomalies.
 */
class InventoryIntegrityScanner
{
    /** Below the smallest stored unit (0.0001): absorbs float sums on SQLite. A literal, since drivers bind floats as text. */
    private const TOLERANCE = '0.00005';

    private int $organizationId;

    private ?int $warehouseId;

    /** @var list<int>|null */
    private ?array $variantIds;

    public function __construct(
        private readonly ReconcileReservedBalanceAction $reconcile,
        private readonly ReleaseOrphanReservationAction $release,
        private readonly CommitmentCoverage $coverage,
    ) {}

    /**
     * @param  list<int>|null  $variantIds
     * @return Collection<int, array<string, mixed>> keyed 0..n, ordered by type severity then product
     */
    public function scan(int $organizationId, ?int $warehouseId = null, ?array $variantIds = null): Collection
    {
        $this->organizationId = $organizationId;
        $this->warehouseId = $warehouseId;
        $this->variantIds = $variantIds === null ? null : array_values(array_map('intval', $variantIds));

        $anomalies = collect()
            ->concat($this->reservedMismatches())
            ->concat($this->reservations())
            ->concat($this->ordersWithoutHold())
            ->concat($this->holdsWithoutBalance())
            ->concat($this->returnsWithoutMovement())
            ->concat($this->duplicateMovements())
            ->concat($this->ledgerMismatches())
            ->concat($this->chainBreaks())
            ->concat($this->impossibleQuantities());

        return $this->describe($anomalies);
    }

    private function reservedMismatches(): Collection
    {
        $holds = $this->query('inventory_reservations')->where('status', InventoryReservationStatus::Active->value)
            ->groupBy('warehouse_id', 'product_variant_id')
            ->selectRaw('warehouse_id, product_variant_id, SUM(quantity) as held');

        $ids = $this->query('inventory_balances', 'b')
            ->leftJoinSub($holds, 'h', fn ($join) => $join->on('h.warehouse_id', '=', 'b.warehouse_id')->on('h.product_variant_id', '=', 'b.product_variant_id'))
            ->whereRaw('ABS(b.reserved - COALESCE(h.held, 0)) > '.self::TOLERANCE)
            ->pluck('b.id');

        return InventoryBalance::query()->where('organization_id', $this->organizationId)->whereIn('id', $ids)->orderBy('id')->get()
            ->map(function (InventoryBalance $balance) {
                $assessment = $this->reconcile->assess($balance);
                if (! $assessment['discrepancy']) {
                    return null;
                }
                $repairable = $assessment['blockers'] === [];
                $type = $assessment['active_count'] === 0 ? AnomalyType::ReservedWithoutHolds : AnomalyType::ReservedMismatch;
                $difference = InventoryQuantity::subtract($balance->reserved, $assessment['expected']);

                return $this->anomaly($type, "reserved:{$balance->getKey()}", $balance->warehouse_id, $balance->product_variant_id,
                    ltrim($difference, '-'), [
                        'balance_id' => $balance->getKey(),
                        'repair' => $repairable ? 'reconcile_reserved' : null,
                        'blockers' => $assessment['blockers'],
                        'details' => ['expected_reserved' => $assessment['expected'], 'active_reservations' => $assessment['active_count']],
                        'state' => $this->stock($balance->on_hand, $balance->reserved),
                        'proposed' => $repairable ? $this->stock($balance->on_hand, $assessment['expected']) : null,
                        'fingerprint' => $repairable ? ReconcileReservedBalanceAction::fingerprint($balance, $assessment['expected']) : null,
                    ]);
            })->filter()->values();
    }

    /** Active reservations that no live Sales record explains. */
    private function reservations(): Collection
    {
        $allocationType = SalesOrderInventoryAllocation::class;
        $procurementType = SalesOrderProcurement::class;

        $rows = $this->query('inventory_reservations', 'r')
            ->leftJoin('sales_order_inventory_allocations as a', fn ($join) => $join->on('a.inventory_reservation_id', '=', 'r.id')->on('a.organization_id', '=', 'r.organization_id'))
            ->leftJoin('sales_order_lines as l', 'l.id', '=', 'a.sales_order_line_id')
            ->leftJoin('sales_orders as o', 'o.id', '=', 'l.sales_order_id')
            ->leftJoin('sales_order_procurements as p', fn ($join) => $join->on('p.id', '=', 'r.reference_id')->on('p.organization_id', '=', 'r.organization_id')
                ->where('r.reference_type', '=', $procurementType))
            ->leftJoin('sales_orders as po', 'po.id', '=', 'p.sales_order_id')
            ->where('r.status', InventoryReservationStatus::Active->value)
            ->whereIn('r.reference_type', [$allocationType, $procurementType])
            ->where(function (Builder $query) use ($procurementType) {
                // Closed order, or no allocation and not a draft order's receipt hold.
                $query->where(fn (Builder $linked) => $linked->whereNotNull('o.id')
                    ->where(fn (Builder $closed) => $closed->where('o.status', SalesOrderStatus::Cancelled->value)
                        ->orWhere('o.fulfillment_status', SalesOrderFulfillmentStatus::Fulfilled->value)))
                    ->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('a.id')
                        ->where(fn (Builder $notDraftHold) => $notDraftHold->where('r.reference_type', '!=', $procurementType)
                            ->orWhereNull('po.id')->orWhere('po.status', '!=', SalesOrderStatus::Draft->value)));
            })
            ->orderBy('r.id')
            ->get(['r.id', 'r.warehouse_id', 'r.product_variant_id', 'r.quantity', 'r.reference_type', 'r.reference_id', 'o.id as order_id', 'o.order_number']);

        $models = InventoryReservation::query()->where('organization_id', $this->organizationId)->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');

        return $rows->map(function (object $row) use ($models) {
            $base = ['reservation_id' => (int) $row->id, 'order_id' => $row->order_id === null ? null : (int) $row->order_id];
            $details = ['order_number' => $row->order_number, 'reference_type' => class_basename((string) $row->reference_type), 'reference_id' => $row->reference_id];

            if ($row->order_id !== null) {
                return $this->anomaly(AnomalyType::ClosedOrderReservation, "closed_order_reservation:{$row->id}", $row->warehouse_id, $row->product_variant_id, $row->quantity, [...$base, 'details' => $details]);
            }
            $reservation = $models->get($row->id);
            if ($reservation === null || $this->release->blockers($reservation) !== []) {
                return $this->anomaly(AnomalyType::UnverifiedReservation, "unverified_reservation:{$row->id}", $row->warehouse_id, $row->product_variant_id, $row->quantity, [...$base, 'details' => $details]);
            }
            $balance = $this->query('inventory_balances')->where('warehouse_id', $row->warehouse_id)->where('product_variant_id', $row->product_variant_id)->first(['on_hand', 'reserved']);
            $quantity = InventoryQuantity::normalize((string) $row->quantity);
            $repairable = $balance !== null && InventoryQuantity::compare((string) $balance->reserved, $quantity) >= 0;

            return $this->anomaly(AnomalyType::OrphanReservation, "orphan_reservation:{$row->id}", $row->warehouse_id, $row->product_variant_id, $quantity, [
                ...$base,
                'repair' => $repairable ? 'release_orphan' : null,
                'details' => $details,
                'state' => $balance === null ? null : $this->stock($balance->on_hand, $balance->reserved),
                'proposed' => $repairable ? $this->stock($balance->on_hand, InventoryQuantity::subtract((string) $balance->reserved, $quantity)) : null,
                'fingerprint' => $repairable ? self::reservationFingerprint((int) $row->id, $quantity) : null,
            ]);
        });
    }

    public static function reservationFingerprint(int $reservationId, string $quantity): string
    {
        return hash('sha256', implode('|', ['release', $reservationId, InventoryQuantity::normalize($quantity)]));
    }

    /** A shortfall without a known warehouse stays listed under every warehouse filter. */
    private function ordersWithoutHold(): Collection
    {
        return $this->coverage->shortfalls($this->organizationId, $this->variantIds)
            ->filter(fn (array $row) => $this->warehouseId === null || $row['warehouse_id'] === null || $row['warehouse_id'] === $this->warehouseId)
            ->map(fn (array $row) => $this->anomaly(AnomalyType::OpenOrderMissingHold, "open_order_missing_hold:{$row['line_id']}", $row['warehouse_id'], $row['product_variant_id'], $row['quantity'], [
                'order_id' => $row['order_id'], 'details' => ['order_number' => $row['order_number']],
            ]))->values();
    }

    private function holdsWithoutBalance(): Collection
    {
        return $this->query('inventory_reservations', 'r')
            ->leftJoin('inventory_balances as b', fn ($join) => $join->on('b.organization_id', '=', 'r.organization_id')
                ->on('b.warehouse_id', '=', 'r.warehouse_id')->on('b.product_variant_id', '=', 'r.product_variant_id'))
            ->where('r.status', InventoryReservationStatus::Active->value)->whereNull('b.id')
            ->orderBy('r.id')->get(['r.id', 'r.warehouse_id', 'r.product_variant_id', 'r.quantity'])
            ->map(fn (object $row) => $this->anomaly(AnomalyType::HoldWithoutBalance, "hold_without_balance:{$row->id}", $row->warehouse_id, $row->product_variant_id, $row->quantity, [
                'reservation_id' => (int) $row->id,
            ]));
    }

    private function returnsWithoutMovement(): Collection
    {
        // The destination is per line (the header one for older rows); non-stock items never have a movement.
        $destination = DB::raw('COALESCE(rl.warehouse_id, c.warehouse_id)');
        $lines = $this->query('customer_returns', 'c', $destination, 'rl.product_variant_id')
            ->join('customer_return_lines as rl', fn ($join) => $join->on('rl.customer_return_id', '=', 'c.id')->on('rl.organization_id', '=', 'c.organization_id'))
            ->whereNull('c.sandbox_id')->where('c.status', 'received')->whereNotNull('rl.product_variant_id')
            // Effective disposition (ReturnConditionStock::effective): the line's own, else resalable under a restock header.
            ->where(fn (Builder $query) => $query->whereNotNull('rl.disposition')->orWhere('c.disposition', 'restock'))
            ->orderBy('rl.id')
            ->get(['rl.id', 'c.id as return_id', 'c.return_number', DB::raw('COALESCE(rl.warehouse_id, c.warehouse_id) as warehouse_id'), 'rl.product_variant_id', 'rl.quantity', 'rl.disposition']);
        if ($lines->isEmpty()) {
            return collect();
        }
        $moved = collect();
        foreach ($lines->pluck('return_id')->unique()->chunk(500) as $returnIds) {
            $moved = $moved->concat(DB::table('inventory_movements')->where('organization_id', $this->organizationId)
                ->where('movement_type', InventoryMovementType::CustomerReturn->value)
                ->where('reference_type', CustomerReturn::class)->whereIn('reference_id', $returnIds->values()->all())
                ->get(['reference_id', 'quantity', 'metadata']));
        }
        $byLine = $moved->groupBy(fn (object $movement) => (int) (json_decode((string) $movement->metadata, true)['customer_return_line_id'] ?? 0));
        // UAT-FIX-01 T25: what each line SHOULD have moved depends on its own disposition (CP-06). Quarantine / damaged /
        // no-return lines are held outside sellable stock (no reception movement); a quarantine release moves exactly what
        // the condition ledger records as released, possibly over several inspections.
        $released = collect();
        foreach ($lines->pluck('id')->chunk(500) as $lineIds) {
            $released = $released->union(DB::table('inventory_condition_movements')->where('organization_id', $this->organizationId)
                ->whereIn('customer_return_line_id', $lineIds->values()->all())->where('kind', 'released')
                ->groupBy('customer_return_line_id')->selectRaw('customer_return_line_id, SUM(quantity) as qty')->pluck('qty', 'customer_return_line_id'));
        }

        return $lines->filter(function (object $line) use ($byLine, $released) {
            $movements = $byLine->get((int) $line->id, collect());
            [$releases, $receptions] = $movements->partition(fn (object $m) => (json_decode((string) $m->metadata, true)['disposition'] ?? null) === 'quarantine_release');
            $sum = fn (Collection $rows) => $rows->reduce(fn (string $total, object $m) => InventoryQuantity::add($total, (string) $m->quantity), '0');

            return match ($line->disposition ?? 'resalable') {
                'resalable' => $releases->isNotEmpty() || $receptions->count() !== 1 || InventoryQuantity::compare((string) $receptions->first()->quantity, (string) $line->quantity) !== 0,
                'quarantine' => $receptions->isNotEmpty()
                    || InventoryQuantity::compare($sum($releases), ltrim(InventoryQuantity::normalize((string) ($released[(int) $line->id] ?? '0')), '-')) !== 0,
                default => $movements->isNotEmpty(), // damaged / no_return: never re-enters sellable stock
            };
        })->map(fn (object $line) => $this->anomaly(AnomalyType::ReturnWithoutMovement, "return_without_movement:{$line->id}", $line->warehouse_id, $line->product_variant_id, $line->quantity, [
            'return_id' => (int) $line->return_id,
            'details' => ['return_number' => $line->return_number, 'movements' => $byLine->get((int) $line->id, collect())->count()],
        ]))->values();
    }

    /** Candidates to review: movements identical in every business field, metadata included. */
    private function duplicateMovements(): Collection
    {
        $columns = ['movement_type', 'reference_type', 'reference_id', 'reference', 'warehouse_id', 'product_variant_id', 'quantity'];
        $groups = $this->query('inventory_movements')
            ->where(fn (Builder $query) => $query->whereNotNull('reference_id')->orWhere('reference_type', 'inventory_transfer'))
            ->groupBy($columns)->havingRaw('COUNT(*) > 1')->get($columns);

        return $groups->flatMap(function (object $group) use ($columns) {
            $query = DB::table('inventory_movements')->where('organization_id', $this->organizationId);
            foreach ($columns as $column) {
                $group->{$column} === null ? $query->whereNull($column) : $query->where($column, $group->{$column});
            }

            return $query->orderBy('id')->get(['id', 'metadata'])
                ->groupBy(fn (object $movement) => (string) $movement->metadata)
                ->filter(fn (Collection $copies) => $copies->count() > 1)
                ->map(function (Collection $copies) use ($group) {
                    $ids = $copies->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

                    return $this->anomaly(AnomalyType::DuplicateMovement, "duplicate_movement:{$ids[0]}", $group->warehouse_id, $group->product_variant_id, $group->quantity, [
                        'movement_ids' => $ids,
                        'details' => ['reference' => $group->reference, 'copies' => count($ids)],
                    ]);
                })->values();
        });
    }

    private function ledgerMismatches(): Collection
    {
        $latest = $this->query('inventory_movements')->groupBy('warehouse_id', 'product_variant_id')
            ->selectRaw('warehouse_id, product_variant_id, MAX(id) as movement_id');

        return $this->query('inventory_balances', 'b')
            ->joinSub($latest, 'latest', fn ($join) => $join->on('latest.warehouse_id', '=', 'b.warehouse_id')->on('latest.product_variant_id', '=', 'b.product_variant_id'))
            ->join('inventory_movements as m', 'm.id', '=', 'latest.movement_id')
            ->whereRaw('ABS(b.on_hand - m.quantity_after) > '.self::TOLERANCE)
            ->orderBy('b.id')->get(['b.id', 'b.warehouse_id', 'b.product_variant_id', 'b.on_hand', 'b.reserved', 'm.id as movement_id', 'm.quantity_after'])
            ->map(fn (object $row) => $this->anomaly(AnomalyType::LedgerMismatch, "ledger_mismatch:{$row->id}", $row->warehouse_id, $row->product_variant_id,
                ltrim(InventoryQuantity::subtract((string) $row->on_hand, (string) $row->quantity_after), '-'), [
                    'balance_id' => (int) $row->id, 'movement_ids' => [(int) $row->movement_id],
                    'details' => ['ledger_on_hand' => InventoryQuantity::normalize((string) $row->quantity_after)],
                    'state' => $this->stock($row->on_hand, $row->reserved),
                ]));
    }

    /**
     * Report only: within one stock identity, each movement must start where the previous one (by id) ended. The first
     * movement may start anywhere.
     */
    private function chainBreaks(): Collection
    {
        $window = 'OVER (PARTITION BY warehouse_id, product_variant_id ORDER BY id)';
        $chain = $this->query('inventory_movements')->select(['id', 'warehouse_id', 'product_variant_id', 'quantity_before'])
            ->selectRaw("LAG(id) {$window} as previous_id, LAG(quantity_after) {$window} as previous_after");

        return DB::query()->fromSub($chain, 'chain')
            ->whereNotNull('previous_id')->whereRaw('ABS(quantity_before - previous_after) > '.self::TOLERANCE)
            ->orderBy('id')->get()
            ->map(fn (object $row) => $this->anomaly(AnomalyType::MovementChainBreak, "movement_chain_break:{$row->id}", $row->warehouse_id, $row->product_variant_id,
                ltrim(InventoryQuantity::subtract((string) $row->quantity_before, (string) $row->previous_after), '-'), [
                    'movement_ids' => [(int) $row->previous_id, (int) $row->id],
                    'details' => [
                        'previous_after' => InventoryQuantity::normalize((string) $row->previous_after),
                        'next_before' => InventoryQuantity::normalize((string) $row->quantity_before),
                    ],
                ]));
    }

    private function impossibleQuantities(): Collection
    {
        return $this->query('inventory_balances')
            ->where(fn (Builder $query) => $query->where('on_hand', '<', 0)->orWhere('reserved', '<', 0)->orWhereRaw('reserved - on_hand > '.self::TOLERANCE))
            ->orderBy('id')->get(['id', 'warehouse_id', 'product_variant_id', 'on_hand', 'reserved'])
            ->map(function (object $row) {
                $available = InventoryQuantity::subtract((string) $row->on_hand, (string) $row->reserved);

                return $this->anomaly(AnomalyType::ImpossibleQuantity, "impossible_quantity:{$row->id}", $row->warehouse_id, $row->product_variant_id,
                    ltrim($available, '-'), ['balance_id' => (int) $row->id, 'state' => $this->stock($row->on_hand, $row->reserved)]);
            });
    }

    private function query(string $table, ?string $alias = null, string|Expression|null $warehouseColumn = null, ?string $variantColumn = null): Builder
    {
        $prefix = $alias === null ? '' : "{$alias}.";

        return DB::table($alias === null ? $table : "{$table} as {$alias}")
            ->where("{$prefix}organization_id", $this->organizationId)
            ->when($this->warehouseId !== null, fn (Builder $query) => $query->where($warehouseColumn ?? "{$prefix}warehouse_id", $this->warehouseId))
            ->when($this->variantIds !== null, fn (Builder $query) => $query->whereIn($variantColumn ?? "{$prefix}product_variant_id", $this->variantIds));
    }

    /** @return array{on_hand: string, reserved: string, available: string} */
    private function stock(mixed $onHand, mixed $reserved): array
    {
        $onHand = InventoryQuantity::normalize((string) $onHand);
        $reserved = InventoryQuantity::normalize((string) $reserved);

        return ['on_hand' => $onHand, 'reserved' => $reserved, 'available' => InventoryQuantity::subtract($onHand, $reserved)];
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function anomaly(AnomalyType $type, string $key, mixed $warehouseId, mixed $variantId, mixed $quantity, array $extra = []): array
    {
        return array_replace([
            'key' => $key, 'type' => $type->value,
            'warehouse_id' => $warehouseId === null ? null : (int) $warehouseId, 'product_variant_id' => (int) $variantId,
            'quantity' => InventoryQuantity::normalize((string) $quantity),
            'repair' => null, 'blockers' => [], 'details' => [], 'state' => null, 'proposed' => null, 'fingerprint' => null,
            'balance_id' => null, 'reservation_id' => null, 'order_id' => null, 'return_id' => null, 'movement_ids' => [],
        ], $extra);
    }

    /** Adds warehouse and product labels with one query each. */
    private function describe(Collection $anomalies): Collection
    {
        if ($anomalies->isEmpty()) {
            return collect();
        }
        $warehouses = DB::table('warehouses')->where('organization_id', $this->organizationId)
            ->whereIn('id', $anomalies->pluck('warehouse_id')->filter()->unique()->all())->pluck('name', 'id');
        $variants = collect();
        foreach ($anomalies->pluck('product_variant_id')->unique()->chunk(500) as $ids) {
            $variants = $variants->concat(DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('v.organization_id', $this->organizationId)->whereIn('v.id', $ids->values()->all())
                ->get(['v.id', 'v.sku', 'p.id as product_id', 'p.name']));
        }
        $variants = $variants->keyBy('id');

        return $anomalies->map(fn (array $anomaly) => $anomaly + [
            'warehouse' => $anomaly['warehouse_id'] === null ? null : ($warehouses[$anomaly['warehouse_id']] ?? null),
            'sku' => $variants[$anomaly['product_variant_id']]->sku ?? null,
            'product' => $variants[$anomaly['product_variant_id']]->name ?? null,
            'product_id' => isset($variants[$anomaly['product_variant_id']]) ? (int) $variants[$anomaly['product_variant_id']]->product_id : null,
        ])->values();
    }
}
