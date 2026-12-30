<?php

namespace App\Actions\Inventory;

use App\Actions\Inventory\Concerns\AuthorizesInventoryAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class AdjustInventoryAction
{
    use AuthorizesInventoryAction;

    public function __construct(private readonly InventoryBalanceLocker $balances, private readonly AuditLogger $audit, private readonly InventoryCostEngine $costs) {}

    public function execute(User $actor, Organization $organization, Warehouse $warehouse, ProductVariant $variant, InventoryMovementType $type, int|float|string $quantity, string $reason, ?string $reference = null): InventoryMovement
    {
        $this->authorizeInventory($actor, $organization, 'inventory.adjust');
        $this->validateInventoryIdentity($organization, $warehouse, $variant);
        if (! in_array($type, [InventoryMovementType::AdjustmentIn, InventoryMovementType::AdjustmentOut], true)) {
            throw ValidationException::withMessages(['type' => 'Only inventory adjustments are accepted by this action.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }
        $quantity = InventoryQuantity::positive($quantity);

        return DB::transaction(function () use ($actor, $organization, $warehouse, $variant, $type, $quantity, $reason, $reference) {
            $balance = $this->balances->lock($organization, $warehouse, $variant);

            return $this->record($actor, $organization, $balance, $warehouse, $variant, $type, $quantity, $reason, $reference);
        });
    }

    /**
     * The guarded write shared by manual adjustments and INV-01 count posting: no negative stock, reserved stock never
     * removed, one immutable movement valued by the cost engine (average in and out), audit. The caller has already
     * authorised the operation, locked $balance (and, for several variants, every balance first and then the cost states
     * through InventoryCostEngine::lockStates()) inside the current transaction.
     *
     * @param  array{reference_type?: string, reference_id?: int, occurred_at?: string, metadata?: array<string, mixed>, audit_event?: string}  $context
     */
    public function record(User $actor, Organization $organization, InventoryBalance $balance, Warehouse $warehouse, ProductVariant $variant, InventoryMovementType $type, string $quantity, string $reason, ?string $reference = null, array $context = []): InventoryMovement
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Inventory adjustments are recorded inside a database transaction.');
        }
        if (! in_array($type, [InventoryMovementType::AdjustmentIn, InventoryMovementType::AdjustmentOut], true)) {
            throw ValidationException::withMessages(['type' => 'Only inventory adjustments are accepted by this action.']);
        }
        if ((int) $balance->organization_id !== (int) $organization->getKey() || (int) $balance->warehouse_id !== (int) $warehouse->getKey()
            || (int) $balance->product_variant_id !== (int) $variant->getKey()) {
            throw new LogicException('The locked balance does not match the adjusted warehouse and variant.');
        }
        $quantity = InventoryQuantity::positive($quantity);
        $before = $balance->on_hand;
        if ($type === InventoryMovementType::AdjustmentOut) {
            $available = InventoryQuantity::subtract($balance->on_hand, $balance->reserved);
            if (InventoryQuantity::compare($available, $quantity) < 0) {
                throw ValidationException::withMessages(['quantity' => 'The requested quantity exceeds available stock.']);
            }
            $after = InventoryQuantity::subtract($before, $quantity);
            $signedQuantity = '-'.$quantity;
        } else {
            $after = InventoryQuantity::add($before, $quantity);
            $signedQuantity = $quantity;
        }

        $movement = new InventoryMovement;
        $movement->organization_id = $organization->getKey();
        $movement->warehouse_id = $warehouse->getKey();
        $movement->product_variant_id = $variant->getKey();
        $movement->movement_type = $type;
        $movement->quantity = $signedQuantity;
        $movement->quantity_before = $before;
        $movement->quantity_after = $after;
        $movement->reference = $reference;
        $movement->reason = $reason;
        $movement->performed_by_user_id = $actor->getKey();
        if (isset($context['reference_type'], $context['reference_id'])) {
            $movement->reference_type = $context['reference_type'];
            $movement->reference_id = $context['reference_id'];
        }
        if (isset($context['occurred_at'])) {
            $movement->occurred_at = $context['occurred_at'];
        }
        if (isset($context['metadata'])) {
            $movement->metadata = $context['metadata'];
        }
        $movement->save();
        // PUR-06: in and out at the weighted average (P6-1, P6-2).
        $this->costs->recordMovement($movement, CostBasis::average(), $actor);

        $balance->on_hand = $after;
        $balance->save();
        $this->audit->record($context['audit_event'] ?? 'inventory.adjusted', $actor, $organization, auditable: $movement, newValues: [
            'warehouse_id' => $warehouse->getKey(), 'product_variant_id' => $variant->getKey(),
            'type' => $type->value, 'quantity' => $signedQuantity, 'quantity_before' => $before,
            'quantity_after' => $after, 'reason' => $reason, 'reference' => $reference,
        ] + (isset($context['reference_type']) ? ['reference_type' => $context['reference_type'], 'reference_id' => $context['reference_id'] ?? null] : []));

        return $movement;
    }
}
