<?php

namespace App\Actions\Inventory;

use App\Actions\Inventory\Concerns\AuthorizesInventoryAction;
use App\Enums\InventoryReservationStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recovery of a STRANDED reserved quantity: `inventory_balances.reserved` is
 * higher than the sum of the active reservations behind it, so no lifecycle can
 * ever free the difference.
 *
 * Only that projection is rewritten, to the sum of the active reservations. On
 * hand, reservations, allocations and the stock ledger are never touched.
 * Anything else is refused: an under-reserved balance, active reservations
 * larger than the stock on hand, or a confirmed open order that expects stock
 * here without holding it (the difference might be that order's).
 */
class ReconcileReservedBalanceAction
{
    use AuthorizesInventoryAction;

    public function __construct(private readonly AuditLogger $audit) {}

    public function authorize(User $actor, Organization $organization): void
    {
        $this->authorizeInventory($actor, $organization, 'inventory.integrity.apply');
    }

    /** Identifies the figures a person reviewed; a correction is refused once they changed. */
    public static function fingerprint(InventoryBalance $balance, string $expected): string
    {
        return hash('sha256', implode('|', ['reconcile', $balance->getKey(), $balance->on_hand, $balance->reserved, $expected]));
    }

    /** @param list<array{code: string, params: array<string, string>}> $blockers */
    public static function describe(array $blockers): string
    {
        return implode(' ', array_map(fn (array $blocker) => __('inventory_integrity.blockers.'.$blocker['code'], $blocker['params']), $blockers));
    }

    /**
     * @return array{expected: string, active_count: int, discrepancy: bool, blockers: list<array{code: string, params: array<string, string>}>}
     */
    public function assess(InventoryBalance $balance, bool $lock = false): array
    {
        $active = InventoryReservation::query()
            ->where('organization_id', $balance->organization_id)
            ->where('warehouse_id', $balance->warehouse_id)
            ->where('product_variant_id', $balance->product_variant_id)
            ->where('status', InventoryReservationStatus::Active->value)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->pluck('quantity', 'id');
        $expected = $active->reduce(
            fn (string $sum, mixed $quantity) => InventoryQuantity::add($sum, (string) $quantity),
            InventoryQuantity::ZERO,
        );
        $difference = InventoryQuantity::compare((string) $balance->reserved, $expected);

        $blockers = [];
        if ($difference !== 0) {
            if ($active->contains(fn (mixed $quantity) => InventoryQuantity::compare((string) $quantity, InventoryQuantity::ZERO) <= 0)) {
                $blockers[] = ['code' => 'invalid_quantity', 'params' => []];
            }
            if ($difference < 0) {
                $blockers[] = ['code' => 'under_reserved', 'params' => []];
            }
            if (InventoryQuantity::compare($expected, (string) $balance->on_hand) > 0) {
                $blockers[] = ['code' => 'exceeds_on_hand', 'params' => []];
            }
            $unheld = $this->openOrdersWithoutHold($balance);
            if ($unheld !== []) {
                $blockers[] = ['code' => 'open_orders_without_hold', 'params' => ['orders' => implode(', ', $unheld)]];
            }
        }

        return ['expected' => $expected, 'active_count' => $active->count(), 'discrepancy' => $difference !== 0, 'blockers' => $blockers];
    }

    /**
     * @param  string|null  $reviewed  fingerprint of the previewed figures (null: nothing previewed to compare with)
     * @return array{before: string, after: string, audit_id: int}|null null when the balance is already consistent
     */
    public function execute(User $actor, Organization $organization, int $balanceId, string $reason, ?string $reviewed = null): ?array
    {
        $this->authorize($actor, $organization);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('inventory_integrity.reason_required')]);
        }

        return DB::transaction(function () use ($actor, $organization, $balanceId, $reason, $reviewed) {
            // Ledger lock order: balance, then reservations. The balance lock is the
            // FIRST statement, so every later read sees what was committed before it,
            // and reserve / release / consume of this identity wait for us.
            $balance = InventoryBalance::query()->where('organization_id', $organization->getKey())
                ->whereKey($balanceId)->lockForUpdate()->firstOrFail();
            $assessment = $this->assess($balance, lock: true);
            if (! $assessment['discrepancy']) {
                return null;
            }
            if ($assessment['blockers'] !== []) {
                throw ValidationException::withMessages(['balance' => self::describe($assessment['blockers'])]);
            }
            if ($reviewed !== null && ! hash_equals(self::fingerprint($balance, $assessment['expected']), $reviewed)) {
                throw ValidationException::withMessages(['fingerprint' => __('inventory_integrity.changed_since_preview')]);
            }

            $before = ['on_hand' => $balance->on_hand, 'reserved' => $balance->reserved, 'available' => $balance->available];
            $balance->reserved = $assessment['expected'];
            $balance->save();
            $log = $this->audit->record('inventory.balance.reserved_reconciled', $actor, $organization, auditable: $balance, oldValues: $before, newValues: [
                'on_hand' => $balance->on_hand, 'reserved' => $balance->reserved, 'available' => $balance->available,
                'warehouse_id' => $balance->warehouse_id, 'product_variant_id' => $balance->product_variant_id,
                'anomaly_type' => $assessment['active_count'] === 0 ? 'reserved_without_holds' : 'reserved_mismatch',
                'active_reservations' => $assessment['active_count'], 'channel' => app()->runningInConsole() ? 'console' : 'web',
                'reason' => $reason,
            ]);

            return ['before' => $before['reserved'], 'after' => $balance->reserved, 'audit_id' => (int) $log->getKey()];
        });
    }

    /** @return list<string> order numbers */
    private function openOrdersWithoutHold(InventoryBalance $balance): array
    {
        $allocations = SalesOrderInventoryAllocation::environmentTable();
        $reservations = InventoryReservation::environmentTable();

        return SalesOrderInventoryAllocation::query()->from("{$allocations} as a")
            ->join('sales_order_lines as l', 'l.id', '=', 'a.sales_order_line_id')
            ->join('sales_orders as o', 'o.id', '=', 'l.sales_order_id')
            ->leftJoin("{$reservations} as r", 'r.id', '=', 'a.inventory_reservation_id')
            ->where('a.organization_id', $balance->organization_id)
            ->where('a.warehouse_id', $balance->warehouse_id)
            ->where('l.product_variant_id', $balance->product_variant_id)
            ->where('o.status', SalesOrderStatus::Confirmed->value)
            ->where('o.fulfillment_status', '!=', SalesOrderFulfillmentStatus::Fulfilled->value)
            ->where(fn ($query) => $query->whereNull('r.id')->orWhere('r.status', InventoryReservationStatus::Released->value))
            ->distinct()->orderBy('o.order_number')->pluck('o.order_number')->all();
    }
}
