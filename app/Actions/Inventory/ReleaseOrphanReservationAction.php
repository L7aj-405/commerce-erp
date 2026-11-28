<?php

namespace App\Actions\Inventory;

use App\Actions\Inventory\Concerns\AuthorizesInventoryAction;
use App\Enums\InventoryReservationStatus;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\ProcurementReceipt;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryBalanceLocker;
use App\Services\InventoryReservationManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recovery for a PROVEN orphan: an active reservation whose Sales owner no
 * longer exists, so no Sales lifecycle can ever release or consume it.
 *
 * It is released through the reservation ledger (the row stays as history, only
 * `reserved` moves, on hand never changes). Anything that still has, or might
 * have, an owner is refused: an allocation pointing at it, an existing
 * referenced allocation or requirement, a supplier receipt of a live
 * requirement, or a reference this rule does not know (manual holds).
 */
class ReleaseOrphanReservationAction
{
    use AuthorizesInventoryAction;

    private const OWNERS = [SalesOrderInventoryAllocation::class, SalesOrderProcurement::class];

    public function __construct(
        private readonly InventoryReservationManager $reservations,
        private readonly InventoryBalanceLocker $balances,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> why this reservation is NOT a proven orphan (empty: it is one) */
    public function blockers(InventoryReservation $reservation): array
    {
        $organizationId = $reservation->organization_id;
        $blockers = [];
        if ($reservation->status !== InventoryReservationStatus::Active) {
            $blockers[] = "status is {$reservation->status->value}, not active";
        }
        if (SalesOrderInventoryAllocation::query()->where('organization_id', $organizationId)
            ->where('inventory_reservation_id', $reservation->getKey())->exists()) {
            $blockers[] = 'a sales order allocation is linked to it';
        }
        if (! in_array($reservation->reference_type, self::OWNERS, true) || $reservation->reference_id === null) {
            $blockers[] = 'its reference is not a sales allocation or supplier requirement (possibly a deliberate manual hold)';
        } elseif ($reservation->reference_type::query()->where('organization_id', $organizationId)->whereKey($reservation->reference_id)->exists()) {
            $blockers[] = 'the referenced '.class_basename($reservation->reference_type).' still exists';
        }
        $requirements = ProcurementReceipt::query()->where('organization_id', $organizationId)
            ->where('inventory_reservation_id', $reservation->getKey())->pluck('sales_order_procurement_id');
        if ($requirements->isNotEmpty() && SalesOrderProcurement::query()->where('organization_id', $organizationId)->whereIn('id', $requirements)->exists()) {
            $blockers[] = 'a supplier receipt of an existing requirement points at it';
        }

        return $blockers;
    }

    public function execute(User $actor, Organization $organization, InventoryReservation $reservation, string $reason): InventoryReservation
    {
        $this->authorizeInventory($actor, $organization, 'inventory.release');
        abort_unless($reservation->organization_id === $organization->getKey(), 404);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A recovery reason is required.']);
        }

        return DB::transaction(function () use ($actor, $organization, $reservation, $reason) {
            // Ledger lock order: balance, then reservation. Ownership is judged on the locked row.
            $balance = $this->balances->lock($organization, $reservation->warehouse, $reservation->productVariant);
            $before = ['on_hand' => $balance->on_hand, 'reserved' => $balance->reserved, 'available' => $balance->available];
            $locked = InventoryReservation::query()->where('organization_id', $organization->getKey())
                ->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();
            $blockers = $this->blockers($locked);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['reservation' => 'Not a proven orphan: '.implode('; ', $blockers).'.']);
            }
            $released = $this->reservations->release($actor, $organization, $locked);
            $balance->refresh();
            $this->audit->record('inventory.reservation.orphan_released', $actor, $organization, auditable: $released, oldValues: $before, newValues: [
                'on_hand' => $balance->on_hand, 'reserved' => $balance->reserved, 'available' => $balance->available,
                'anomaly_type' => 'orphan_reservation', 'warehouse_id' => $released->warehouse_id, 'product_variant_id' => $released->product_variant_id,
                'quantity' => $released->quantity, 'reference_type' => $released->reference_type,
                'reference_id' => $released->reference_id, 'reason' => $reason,
            ]);

            return $released;
        });
    }
}
