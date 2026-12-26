<?php

namespace App\Services;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\CatalogStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\WarehouseStatus;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryReservationManager
{
    use MatchesActorTenant;

    public function __construct(private readonly InventoryBalanceLocker $balances, private readonly AuditLogger $audit, private readonly InventoryCostEngine $costs) {}

    public function reserve(User $actor, Organization $organization, Warehouse $warehouse, ProductVariant $variant, int|float|string $quantity, ?string $referenceType = null, ?int $referenceId = null, ?string $reference = null, mixed $expiresAt = null): InventoryReservation
    {
        $this->assertContext($actor, $organization);
        abort_unless($warehouse->organization_id === $organization->getKey() && $variant->organization_id === $organization->getKey(), 404);
        if ($warehouse->status !== WarehouseStatus::Active || $variant->status !== CatalogStatus::Active) {
            throw ValidationException::withMessages(['warehouse_id' => 'Reservations require an active warehouse and variant.']);
        }
        $quantity = InventoryQuantity::positive($quantity);

        return DB::transaction(function () use ($actor, $organization, $warehouse, $variant, $quantity, $referenceType, $referenceId, $reference, $expiresAt) {
            $balance = $this->balances->lock($organization, $warehouse, $variant);
            if ($referenceType !== null && $referenceId !== null) {
                $existing = InventoryReservation::query()
                    ->where('organization_id', $organization->getKey())->where('warehouse_id', $warehouse->getKey())
                    ->where('product_variant_id', $variant->getKey())->where('reference_type', $referenceType)
                    ->where('reference_id', $referenceId)->lockForUpdate()->first();
                if ($existing) {
                    // Only a live reservation is an idempotent hit. A released or
                    // consumed one must never be handed back as if stock were held:
                    // the caller would believe it reserved stock the balance does not.
                    if ($existing->status !== InventoryReservationStatus::Active) {
                        throw ValidationException::withMessages(['reference_id' => 'This reference already identifies a reservation that is no longer active.']);
                    }
                    if (InventoryQuantity::compare($existing->quantity, $quantity) !== 0) {
                        throw ValidationException::withMessages(['reference_id' => 'This reference already identifies a reservation with a different quantity.']);
                    }

                    return $existing;
                }
            }
            $available = InventoryQuantity::subtract($balance->on_hand, $balance->reserved);
            if (InventoryQuantity::compare($available, $quantity) < 0) {
                throw ValidationException::withMessages(['quantity' => 'The requested quantity exceeds available stock.']);
            }

            $reservation = new InventoryReservation;
            $reservation->organization_id = $organization->getKey();
            $reservation->warehouse_id = $warehouse->getKey();
            $reservation->product_variant_id = $variant->getKey();
            $reservation->quantity = $quantity;
            $reservation->status = InventoryReservationStatus::Active;
            $reservation->reference_type = $referenceType;
            $reservation->reference_id = $referenceId;
            $reservation->reference = $reference;
            $reservation->expires_at = $expiresAt;
            $reservation->created_by_user_id = $actor->getKey();
            $reservation->save();
            $balance->reserved = InventoryQuantity::add($balance->reserved, $quantity);
            $balance->save();
            $this->audit->record('inventory.reservation.created', $actor, $organization, auditable: $reservation, newValues: [
                'warehouse_id' => $warehouse->getKey(), 'product_variant_id' => $variant->getKey(),
                'quantity' => $quantity, 'reference_type' => $referenceType, 'reference_id' => $referenceId, 'reference' => $reference,
            ]);

            return $reservation;
        });
    }

    /**
     * Grow an existing active reservation by `$delta` at its own warehouse — used
     * when a received internal transfer merges an Order's remote earmark into the
     * Order's existing operational-warehouse reservation. Balance-locked and
     * checked against `on_hand - reserved`; quantity is conserved by the caller
     * (the paired release + physical move happen in the same transaction).
     */
    public function increase(User $actor, Organization $organization, InventoryReservation $reservation, int|float|string $delta): InventoryReservation
    {
        $this->assertContext($actor, $organization);
        abort_unless($reservation->organization_id === $organization->getKey(), 404);
        $delta = InventoryQuantity::positive($delta);

        return DB::transaction(function () use ($actor, $organization, $reservation, $delta) {
            $balance = $this->balances->lock($organization, $reservation->warehouse, $reservation->productVariant);
            $reservation = InventoryReservation::query()->whereKey($reservation->getKey())
                ->where('organization_id', $organization->getKey())->lockForUpdate()->firstOrFail();
            if ($reservation->status !== InventoryReservationStatus::Active) {
                throw ValidationException::withMessages(['reservation' => 'Only an active reservation can be increased.']);
            }
            $available = InventoryQuantity::subtract($balance->on_hand, $balance->reserved);
            if (InventoryQuantity::compare($available, $delta) < 0) {
                throw ValidationException::withMessages(['quantity' => 'The requested quantity exceeds available stock.']);
            }
            $reservation->quantity = InventoryQuantity::add($reservation->quantity, $delta);
            $reservation->save();
            $balance->reserved = InventoryQuantity::add($balance->reserved, $delta);
            $balance->save();
            $this->audit->record('inventory.reservation.increased', $actor, $organization, auditable: $reservation, newValues: [
                'warehouse_id' => $reservation->warehouse_id, 'product_variant_id' => $reservation->product_variant_id,
                'delta' => $delta, 'quantity' => $reservation->quantity,
            ]);

            return $reservation;
        });
    }

    /**
     * Shrink an active reservation by `$delta`, keeping the remainder held —
     * used when only part of an Order's earmark leaves its warehouse. Removing
     * the whole quantity is a release(), which keeps the row's quantity intact.
     */
    public function decrease(User $actor, Organization $organization, InventoryReservation $reservation, int|float|string $delta): InventoryReservation
    {
        $this->assertContext($actor, $organization);
        abort_unless($reservation->organization_id === $organization->getKey(), 404);
        $delta = InventoryQuantity::positive($delta);

        return DB::transaction(function () use ($actor, $organization, $reservation, $delta) {
            $balance = $this->balances->lock($organization, $reservation->warehouse, $reservation->productVariant);
            $reservation = InventoryReservation::query()->whereKey($reservation->getKey())
                ->where('organization_id', $organization->getKey())->lockForUpdate()->firstOrFail();
            if ($reservation->status !== InventoryReservationStatus::Active) {
                throw ValidationException::withMessages(['reservation' => 'Only an active reservation can be decreased.']);
            }
            if (InventoryQuantity::compare($delta, $reservation->quantity) >= 0) {
                throw ValidationException::withMessages(['quantity' => 'The decrease must be smaller than the reservation.']);
            }
            if (InventoryQuantity::compare($balance->reserved, $delta) < 0) {
                throw ValidationException::withMessages(['reservation' => 'The reserved balance is inconsistent with this reservation.']);
            }
            $reservation->quantity = InventoryQuantity::subtract($reservation->quantity, $delta);
            $reservation->save();
            $balance->reserved = InventoryQuantity::subtract($balance->reserved, $delta);
            $balance->save();
            $this->audit->record('inventory.reservation.decreased', $actor, $organization, auditable: $reservation, newValues: [
                'warehouse_id' => $reservation->warehouse_id, 'product_variant_id' => $reservation->product_variant_id,
                'delta' => $delta, 'quantity' => $reservation->quantity,
            ]);

            return $reservation;
        });
    }

    public function release(User $actor, Organization $organization, InventoryReservation $reservation): InventoryReservation
    {
        $this->assertContext($actor, $organization);
        abort_unless($reservation->organization_id === $organization->getKey(), 404);

        return DB::transaction(function () use ($actor, $organization, $reservation) {
            $balance = $this->balances->lock($organization, $reservation->warehouse, $reservation->productVariant);
            $reservation = InventoryReservation::query()->whereKey($reservation->getKey())
                ->where('organization_id', $organization->getKey())->lockForUpdate()->firstOrFail();
            if ($reservation->status !== InventoryReservationStatus::Active) {
                throw ValidationException::withMessages(['reservation' => 'Only an active reservation can be released.']);
            }
            if (InventoryQuantity::compare($balance->reserved, $reservation->quantity) < 0) {
                throw ValidationException::withMessages(['reservation' => 'The reserved balance is inconsistent with this reservation.']);
            }
            $balance->reserved = InventoryQuantity::subtract($balance->reserved, $reservation->quantity);
            $balance->save();
            $reservation->status = InventoryReservationStatus::Released;
            $reservation->save();
            $this->audit->record('inventory.reservation.released', $actor, $organization, auditable: $reservation, oldValues: ['status' => InventoryReservationStatus::Active->value], newValues: [
                'status' => InventoryReservationStatus::Released->value, 'warehouse_id' => $reservation->warehouse_id,
                'product_variant_id' => $reservation->product_variant_id, 'quantity' => $reservation->quantity,
            ]);

            return $reservation;
        });
    }

    public function consume(User $actor, Organization $organization, InventoryReservation $reservation): InventoryReservation
    {
        $this->assertContext($actor, $organization);
        abort_unless($reservation->organization_id === $organization->getKey(), 404);

        return DB::transaction(function () use ($actor, $organization, $reservation) {
            $balance = $this->balances->lock($organization, $reservation->warehouse, $reservation->productVariant);
            $reservation = InventoryReservation::query()->whereKey($reservation->getKey())
                ->where('organization_id', $organization->getKey())->lockForUpdate()->firstOrFail();
            if ($reservation->status !== InventoryReservationStatus::Active) {
                throw ValidationException::withMessages(['reservation' => 'Only an active reservation can be consumed.']);
            }
            if (InventoryQuantity::compare($balance->reserved, $reservation->quantity) < 0 || InventoryQuantity::compare($balance->on_hand, $reservation->quantity) < 0) {
                throw ValidationException::withMessages(['reservation' => 'The inventory balance is inconsistent with this reservation.']);
            }

            $before = $balance->on_hand;
            $after = InventoryQuantity::subtract($before, $reservation->quantity);
            $movement = new InventoryMovement;
            $movement->organization_id = $organization->getKey();
            $movement->warehouse_id = $reservation->warehouse_id;
            $movement->product_variant_id = $reservation->product_variant_id;
            $movement->movement_type = InventoryMovementType::ReservationConsumed;
            $movement->quantity = '-'.$reservation->quantity;
            $movement->quantity_before = $before;
            $movement->quantity_after = $after;
            $movement->reference_type = InventoryReservation::class;
            $movement->reference_id = $reservation->getKey();
            $movement->reference = $reservation->reference;
            $movement->reason = 'Reservation consumed';
            $movement->performed_by_user_id = $actor->getKey();
            $movement->metadata = ['source_reference_type' => $reservation->reference_type, 'source_reference_id' => $reservation->reference_id];
            $movement->save();
            $this->costs->recordMovement($movement, CostBasis::average(), $actor); // PUR-06: outbound at the average (P6-1)
            $balance->on_hand = $after;
            $balance->reserved = InventoryQuantity::subtract($balance->reserved, $reservation->quantity);
            $balance->save();
            $reservation->status = InventoryReservationStatus::Consumed;
            $reservation->save();
            $this->audit->record('inventory.reservation.consumed', $actor, $organization, auditable: $reservation, oldValues: ['status' => InventoryReservationStatus::Active->value], newValues: [
                'status' => InventoryReservationStatus::Consumed->value, 'warehouse_id' => $reservation->warehouse_id,
                'product_variant_id' => $reservation->product_variant_id, 'quantity' => $reservation->quantity,
                'movement_id' => $movement->getKey(),
            ]);

            return $reservation;
        });
    }

    /**
     * Consume PART of an active reservation (F1.1 partial shipments). The
     * consumed portion becomes its own `consumed` reservation owned by
     * $referenceType/$referenceId — the single movement references it — and
     * the original reservation stays active with the remainder. The caller
     * shrinks whatever records the original quantity (e.g. the Sales Order
     * allocation) in the same transaction. Consuming the full quantity is a
     * plain consume() of the original reservation.
     */
    public function consumeQuantity(User $actor, Organization $organization, InventoryReservation $reservation, int|float|string $quantity, string $referenceType, int $referenceId, ?string $reference = null): InventoryReservation
    {
        $this->assertContext($actor, $organization);
        abort_unless($reservation->organization_id === $organization->getKey(), 404);
        $quantity = InventoryQuantity::positive($quantity);

        return DB::transaction(function () use ($actor, $organization, $reservation, $quantity, $referenceType, $referenceId, $reference) {
            $balance = $this->balances->lock($organization, $reservation->warehouse, $reservation->productVariant);
            $reservation = InventoryReservation::query()->whereKey($reservation->getKey())
                ->where('organization_id', $organization->getKey())->lockForUpdate()->firstOrFail();
            if ($reservation->status !== InventoryReservationStatus::Active) {
                throw ValidationException::withMessages(['reservation' => 'Only an active reservation can be consumed.']);
            }
            $comparison = InventoryQuantity::compare($quantity, $reservation->quantity);
            if ($comparison > 0) {
                throw ValidationException::withMessages(['quantity' => 'The quantity exceeds the reservation.']);
            }
            if ($comparison === 0) {
                return $this->consume($actor, $organization, $reservation);
            }
            if (InventoryQuantity::compare($balance->reserved, $quantity) < 0 || InventoryQuantity::compare($balance->on_hand, $quantity) < 0) {
                throw ValidationException::withMessages(['reservation' => 'The inventory balance is inconsistent with this reservation.']);
            }

            $consumed = new InventoryReservation;
            $consumed->organization_id = $organization->getKey();
            $consumed->warehouse_id = $reservation->warehouse_id;
            $consumed->product_variant_id = $reservation->product_variant_id;
            $consumed->quantity = $quantity;
            $consumed->status = InventoryReservationStatus::Consumed;
            $consumed->reference_type = $referenceType;
            $consumed->reference_id = $referenceId;
            $consumed->reference = $reference ?? $reservation->reference;
            $consumed->created_by_user_id = $actor->getKey();
            $consumed->save();
            $reservation->quantity = InventoryQuantity::subtract($reservation->quantity, $quantity);
            $reservation->save();

            $before = $balance->on_hand;
            $after = InventoryQuantity::subtract($before, $quantity);
            $movement = new InventoryMovement;
            $movement->organization_id = $organization->getKey();
            $movement->warehouse_id = $consumed->warehouse_id;
            $movement->product_variant_id = $consumed->product_variant_id;
            $movement->movement_type = InventoryMovementType::ReservationConsumed;
            $movement->quantity = '-'.$quantity;
            $movement->quantity_before = $before;
            $movement->quantity_after = $after;
            $movement->reference_type = InventoryReservation::class;
            $movement->reference_id = $consumed->getKey();
            $movement->reference = $consumed->reference;
            $movement->reason = 'Reservation partially consumed';
            $movement->performed_by_user_id = $actor->getKey();
            $movement->metadata = ['source_reference_type' => $referenceType, 'source_reference_id' => $referenceId, 'split_from_reservation_id' => $reservation->getKey()];
            $movement->save();
            $this->costs->recordMovement($movement, CostBasis::average(), $actor); // PUR-06: outbound at the average (P6-1)
            $balance->on_hand = $after;
            $balance->reserved = InventoryQuantity::subtract($balance->reserved, $quantity);
            $balance->save();
            $this->audit->record('inventory.reservation.partially_consumed', $actor, $organization, auditable: $consumed, newValues: [
                'warehouse_id' => $consumed->warehouse_id, 'product_variant_id' => $consumed->product_variant_id,
                'quantity' => $quantity, 'remaining_reservation_id' => $reservation->getKey(), 'remaining_quantity' => $reservation->quantity,
                'movement_id' => $movement->getKey(),
            ]);

            return $consumed;
        });
    }

    private function assertContext(User $actor, Organization $organization): void
    {
        abort_unless(
            $this->actorOrganizationMatches($actor, $organization)
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists(),
            403
        );
    }
}
