<?php

namespace App\Actions\Inventory;

use App\Actions\Inventory\Concerns\AuthorizesInventoryAction;
use App\Enums\InventoryReservationStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Integrity\CommitmentCoverage;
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
 * larger than the stock on hand, or an order that expects this product without
 * anything covering it (see CommitmentCoverage).
 */
class ReconcileReservedBalanceAction
{
    use AuthorizesInventoryAction;

    public function __construct(private readonly AuditLogger $audit, private readonly CommitmentCoverage $coverage) {}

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

    /**
     * Any open demand for this product that nothing covers, in whatever warehouse: the stranded
     * quantity might be meant for it.
     *
     * @return list<string> order numbers
     */
    private function openOrdersWithoutHold(InventoryBalance $balance): array
    {
        return $this->coverage->shortfalls((int) $balance->organization_id, [(int) $balance->product_variant_id])
            ->pluck('order_number')->unique()->sort()->values()->all();
    }
}
