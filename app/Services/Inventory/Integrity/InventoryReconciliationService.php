<?php

namespace App\Services\Inventory\Integrity;

use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Actions\Inventory\ReleaseOrphanReservationAction;
use App\Enums\InventoryReservationStatus;
use App\Models\AuditLog;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Preview and apply the corrections of selected anomalies. Each record is its
 * own transaction, revalidated under the ledger locks, and gets its own result:
 * a refusal never hides behind the success of another record.
 */
class InventoryReconciliationService
{
    public const APPLIED = 'applied';

    public const REFUSED = 'refused';

    public const RESOLVED = 'resolved';

    public const FAILED = 'failed';

    public function __construct(
        private readonly InventoryIntegrityScanner $scanner,
        private readonly ReconcileReservedBalanceAction $reconcile,
        private readonly ReleaseOrphanReservationAction $release,
    ) {}

    /**
     * Current anomalies for the selected keys, without writing anything. A key
     * that no longer matches an anomaly is reported as already resolved.
     *
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    public function preview(User $actor, Organization $organization, array $keys): array
    {
        $this->authorize($actor, $organization, 'inventory.integrity.preview');
        $current = $this->scanner->scan((int) $organization->getKey())->keyBy('key');

        return array_map(
            fn (string $key) => $current->has($key) ? $this->permitted($actor, $organization, $current->get($key)) : ['key' => $key, 'type' => null, 'repair' => null, 'resolved' => true],
            $this->ordered($keys),
        );
    }

    /**
     * @param  list<array{key: string, fingerprint: string}>  $selection  what the person reviewed
     * @return list<array<string, mixed>>
     */
    public function apply(User $actor, Organization $organization, array $selection, string $reason): array
    {
        $this->authorize($actor, $organization, 'inventory.integrity.apply');
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('inventory_integrity.reason_required')]);
        }
        $reviewed = collect($selection)->pluck('fingerprint', 'key');
        $current = $this->scanner->scan((int) $organization->getKey())->keyBy('key');

        $results = [];
        foreach ($this->ordered($reviewed->keys()->all()) as $key) {
            $anomaly = $current->get($key);
            if ($anomaly === null) {
                $results[] = $this->result($key, self::RESOLVED, __('inventory_integrity.already_resolved'));

                continue;
            }
            $anomaly = $this->permitted($actor, $organization, $anomaly);
            if ($anomaly['repair'] === null) {
                $results[] = $this->result($key, self::REFUSED, trim(__('inventory_integrity.not_repairable').' '.ReconcileReservedBalanceAction::describe($anomaly['blockers'])), $anomaly, code: 'not_repairable');

                continue;
            }
            try {
                $results[] = $anomaly['repair'] === 'reconcile_reserved'
                    ? $this->reconcileBalance($actor, $organization, $anomaly, (string) $reviewed[$key], $reason)
                    : $this->releaseOrphan($actor, $organization, $anomaly, (string) $reviewed[$key], $reason);
            } catch (ValidationException $exception) {
                $results[] = $this->result($key, self::REFUSED, collect($exception->errors())->flatten()->implode(' '), $anomaly,
                    code: array_key_exists('fingerprint', $exception->errors()) ? 'changed' : self::REFUSED);
            } catch (Throwable $exception) {
                report($exception);
                $results[] = $this->result($key, self::FAILED, __('inventory_integrity.failed'), $anomaly);
            }
        }

        return $results;
    }

    /**
     * Releasing an orphan goes through the reservation ledger, which has its own
     * permission: without it the record is shown as not applicable, with the reason.
     *
     * @param  array<string, mixed>  $anomaly
     * @return array<string, mixed>
     */
    private function permitted(User $actor, Organization $organization, array $anomaly): array
    {
        if ($anomaly['repair'] !== 'release_orphan' || $actor->hasPermission($organization, 'inventory.release')) {
            return $anomaly;
        }

        return array_replace($anomaly, [
            'repair' => null, 'proposed' => null, 'fingerprint' => null,
            'blockers' => [['code' => 'release_permission_required', 'params' => []]],
        ]);
    }

    /** @param array<string, mixed> $anomaly */
    private function reconcileBalance(User $actor, Organization $organization, array $anomaly, string $reviewed, string $reason): array
    {
        $done = $this->reconcile->execute($actor, $organization, $anomaly['balance_id'], $reason, $reviewed);
        if ($done === null) {
            return $this->result($anomaly['key'], self::RESOLVED, __('inventory_integrity.already_resolved'), $anomaly);
        }
        $log = AuditLog::query()->where('organization_id', $organization->getKey())->find($done['audit_id']);

        return $this->result($anomaly['key'], self::APPLIED, __('inventory_integrity.applied'), $anomaly, $log);
    }

    /** @param array<string, mixed> $anomaly */
    private function releaseOrphan(User $actor, Organization $organization, array $anomaly, string $reviewed, string $reason): array
    {
        $log = DB::transaction(function () use ($actor, $organization, $anomaly, $reviewed, $reason) {
            // Ledger lock order: balance, then reservation. The balance lock is the FIRST
            // statement, so the ownership checks below see everything committed before it.
            InventoryBalance::query()->where('organization_id', $organization->getKey())
                ->where('warehouse_id', $anomaly['warehouse_id'])->where('product_variant_id', $anomaly['product_variant_id'])
                ->lockForUpdate()->firstOrFail();
            $reservation = InventoryReservation::query()->where('organization_id', $organization->getKey())
                ->whereKey($anomaly['reservation_id'])->lockForUpdate()->first();
            if ($reservation === null || $reservation->status !== InventoryReservationStatus::Active) {
                return null;
            }
            if (! hash_equals(InventoryIntegrityScanner::reservationFingerprint((int) $reservation->getKey(), $reservation->quantity), $reviewed)) {
                throw ValidationException::withMessages(['fingerprint' => __('inventory_integrity.changed_since_preview')]);
            }
            $this->release->execute($actor, $organization, $reservation, $reason);

            return AuditLog::query()->where('organization_id', $organization->getKey())->where('event', 'inventory.reservation.orphan_released')
                ->where('auditable_id', $reservation->getKey())->latest('id')->first();
        });

        return $log === null
            ? $this->result($anomaly['key'], self::RESOLVED, __('inventory_integrity.already_resolved'), $anomaly)
            : $this->result($anomaly['key'], self::APPLIED, __('inventory_integrity.applied'), $anomaly, $log);
    }

    /**
     * Reserved-balance reconciliations first: releasing an orphan afterwards
     * subtracts from an already correct balance, while the reverse order would
     * invalidate the reviewed figures.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function ordered(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        usort($keys, fn (string $a, string $b) => [! str_starts_with($a, 'reserved:'), $a] <=> [! str_starts_with($b, 'reserved:'), $b]);

        return $keys;
    }

    private function authorize(User $actor, Organization $organization, string $permission): void
    {
        abort_unless(
            $actor->active_organization_id === $organization->getKey()
            && $organization->status === 'active'
            && $actor->hasPermission($organization, $permission),
            403
        );
    }

    /**
     * @param  array<string, mixed>|null  $anomaly
     * @return array<string, mixed>
     */
    private function result(string $key, string $status, string $message, ?array $anomaly = null, ?AuditLog $log = null, ?string $code = null): array
    {
        return [
            // `code` lets the interface translate the outcome; `message` is the server wording.
            'key' => $key, 'status' => $status, 'code' => $code ?? $status, 'message' => $message,
            'type' => $anomaly['type'] ?? null, 'sku' => $anomaly['sku'] ?? null, 'warehouse' => $anomaly['warehouse'] ?? null,
            'blockers' => $status === self::REFUSED ? ($anomaly['blockers'] ?? []) : [],
            'before' => $log === null ? null : array_intersect_key($log->old_values ?? [], array_flip(['on_hand', 'reserved', 'available'])),
            'after' => $log === null ? null : array_intersect_key($log->new_values ?? [], array_flip(['on_hand', 'reserved', 'available'])),
            'audit_id' => $log?->getKey(),
        ];
    }
}
