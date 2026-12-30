<?php

namespace App\Services\Inventory;

use App\Enums\InventoryReservationStatus;
use App\Enums\TransferRequestReason;
use App\Models\InventoryReservation;
use App\Models\TransferRequest;
use App\Models\User;
use App\Services\InventoryBalanceLocker;
use App\Services\InventoryReservationManager;
use App\Support\InventoryQuantity;
use Illuminate\Validation\ValidationException;

/**
 * MA-00 (D-01). Free units (minimum replenishment / manual lines) of a SHIPPED transfer request have physically left the
 * source, but the ledger only moves them on reception. Until then they are held at the source by an ordinary inventory
 * reservation referencing the request, so they can no longer be sold, written off or transferred elsewhere; reception
 * releases the hold and moves the stock in the same transaction. ORDER_FULFILLMENT units are already held for their
 * customer order and are not held twice.
 *
 * Requests shipped before this hold existed carry no reservation: reception then simply finds nothing to release.
 * Callers run inside the request's locked transaction.
 */
final class TransferTransitHold
{
    public function __construct(
        private readonly InventoryReservationManager $reservations,
        private readonly InventoryBalanceLocker $balances,
    ) {}

    public function hold(User $actor, TransferRequest $request): void
    {
        $request->loadMissing(['organization', 'sourceWarehouse', 'lines.productVariant']);
        $free = [];
        foreach ($request->lines as $line) {
            if ($line->reason === TransferRequestReason::OrderFulfillment) {
                continue;
            }
            $variantId = (int) $line->product_variant_id;
            $free[$variantId] = InventoryQuantity::add($free[$variantId] ?? InventoryQuantity::ZERO, $line->quantity);
        }

        $free = array_filter($free, fn (string $quantity) => InventoryQuantity::compare($quantity, InventoryQuantity::ZERO) > 0);
        // Take every source balance first (canonical order); reserve() then re-locks rows already held.
        $this->balances->lockMany($request->organization, array_map(
            fn (int $variantId) => [$request->sourceWarehouse, $request->lines->firstWhere('product_variant_id', $variantId)->productVariant],
            array_keys($free),
        ));

        foreach ($free as $variantId => $quantity) {
            $variant = $request->lines->firstWhere('product_variant_id', $variantId)->productVariant;
            try {
                $this->reservations->reserve(
                    $actor, $request->organization, $request->sourceWarehouse, $variant, $quantity,
                    TransferRequest::class, (int) $request->getKey(), $request->request_number,
                );
            } catch (ValidationException) {
                throw ValidationException::withMessages(['quantity' => sprintf(
                    'Stock insuffisant à %s pour expédier %s × %s : ces unités ont été vendues ou sorties depuis la préparation. Ajustez la quantité préparée.',
                    $request->sourceWarehouse->name, InventoryQuantity::normalize($quantity), $variant->reference ?: ($variant->sku ?: '#'.$variant->getKey()),
                )]);
            }
        }
    }

    public function release(User $actor, TransferRequest $request): void
    {
        $holds = InventoryReservation::query()
            ->where('organization_id', $request->organization_id)
            ->where('warehouse_id', $request->source_warehouse_id)
            ->where('reference_type', TransferRequest::class)
            ->where('reference_id', $request->getKey())
            ->where('status', InventoryReservationStatus::Active->value)
            ->get();

        // All balances first (canonical order), then release() locks each reservation: the usual order.
        $holds->load(['warehouse', 'productVariant']);
        $this->balances->lockMany($request->organization, $holds->map(
            fn (InventoryReservation $hold) => [$hold->warehouse, $hold->productVariant],
        )->all());

        foreach ($holds as $hold) {
            $this->reservations->release($actor, $request->organization, $hold);
        }
    }
}
