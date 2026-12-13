<?php

namespace App\Services\Returns;

use App\Enums\InventoryMovementType;
use App\Enums\WarehouseStatus;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnLine;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\InventoryBalanceLocker;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CP-06 — returned units by condition. Per return line:
 *
 *   resalable   back into sellable on-hand at reception (historical "restock")
 *   quarantine  held outside sellable stock until inspected: released into on-hand (inventory movement) and/or written off
 *   damaged     held outside sellable stock until written off (never released)
 *   no_return   nothing physical comes back (credit / refund only)
 *
 * Holding never touches sellable balances. Each return line is received, released and written off at most once (unique
 * index), so a replayed request can never move stock twice.
 */
class ReturnConditionStock
{
    public const DISPOSITIONS = ['resalable', 'damaged', 'quarantine', 'no_return'];

    public function __construct(private readonly InventoryBalanceLocker $balances, private readonly AuditLogger $audit) {}

    /** The physical outcome of a line: its own disposition, or the historical header rule. */
    public static function effective(CustomerReturn $return, CustomerReturnLine $line): string
    {
        return $line->disposition ?? ($return->disposition === 'restock' ? 'resalable' : 'legacy_damaged');
    }

    /** Hold a quarantine / damaged line at reception (inside the reception transaction). */
    public function hold(User $actor, CustomerReturn $return, CustomerReturnLine $line, Warehouse $warehouse, string $condition): void
    {
        if (DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)->where('customer_return_line_id', $line->getKey())->where('kind', 'received')->exists()) {
            return;
        }
        $this->insert($line, $warehouse->getKey(), $condition, 'received', InventoryQuantity::normalize((string) $line->quantity), null, $return->reason, $actor);
    }

    /** @return string quantity still held for a return line */
    public function held(CustomerReturnLine $line): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)
            ->where('customer_return_line_id', $line->getKey())->sum('quantity') ?: '0'));
    }

    /**
     * Inspection outcome of one held line, decided once for all its units: `release` units go back to sellable stock
     * (quarantine only), the rest is written off. Authorized by inventory.adjust.
     */
    public function inspect(User $actor, CustomerReturnLine $line, string $release, string $reason): void
    {
        abort_unless($actor->active_organization_id === $line->organization_id && $actor->hasPermission($line->organization_id, 'inventory.adjust'), 403);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Le motif d’inspection est obligatoire.']);
        }
        DB::transaction(function () use ($actor, $line, $release, $reason) {
            $line = CustomerReturnLine::query()->where('organization_id', $line->organization_id)->whereKey($line->getKey())->lockForUpdate()->with(['customerReturn', 'productVariant'])->firstOrFail();
            $received = DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)->where('customer_return_line_id', $line->getKey())
                ->where('kind', 'received')->lockForUpdate()->first();
            if ($received === null) {
                throw ValidationException::withMessages(['line' => 'Cette ligne n’est pas en quarantaine ni en stock endommagé.']);
            }
            $held = $this->held($line);
            if (InventoryQuantity::compare($held, '0') <= 0) {
                return; // already inspected: a replay changes nothing
            }
            $release = InventoryQuantity::normalize($release);
            if (InventoryQuantity::compare($release, '0') < 0 || InventoryQuantity::compare($release, $held) > 0) {
                throw ValidationException::withMessages(['release' => "La quantité remise en stock doit être comprise entre 0 et {$held}."]);
            }
            if ($received->condition === 'damaged' && InventoryQuantity::compare($release, '0') > 0) {
                throw ValidationException::withMessages(['release' => 'Un article endommagé ne revient jamais en stock vendable : passez-le en perte.']);
            }
            $warehouse = Warehouse::query()->where('organization_id', $line->organization_id)->whereKey($received->warehouse_id)->firstOrFail();
            if (InventoryQuantity::compare($release, '0') > 0) {
                if ($warehouse->status !== WarehouseStatus::Active) {
                    throw ValidationException::withMessages(['release' => 'L’entrepôt de quarantaine est inactif.']);
                }
                $balance = $this->balances->lock($warehouse->organization, $warehouse, $line->productVariant);
                $before = $balance->on_hand;
                $after = Decimal::add($before, $release);
                $movement = new InventoryMovement;
                $movement->organization_id = $line->organization_id;
                $movement->warehouse_id = $warehouse->getKey();
                $movement->product_variant_id = $line->product_variant_id;
                $movement->movement_type = InventoryMovementType::CustomerReturn;
                $movement->quantity = $release;
                $movement->quantity_before = $before;
                $movement->quantity_after = $after;
                $movement->reference_type = CustomerReturn::class;
                $movement->reference_id = $line->customer_return_id;
                $movement->reference = $line->customerReturn->return_number;
                $movement->reason = trim($reason);
                $movement->metadata = ['customer_return_line_id' => $line->getKey(), 'disposition' => 'quarantine_release'];
                $movement->performed_by_user_id = $actor->getKey();
                $movement->save();
                $balance->on_hand = $after;
                $balance->save();
                $this->insert($line, $warehouse->getKey(), $received->condition, 'released', Decimal::subtract('0', $release), $movement->getKey(), trim($reason), $actor);
            }
            $writeOff = InventoryQuantity::subtract($held, $release);
            if (InventoryQuantity::compare($writeOff, '0') > 0) {
                $this->insert($line, $warehouse->getKey(), $received->condition, 'written_off', Decimal::subtract('0', $writeOff), null, trim($reason), $actor);
            }
            $this->audit->record('customer_return.condition_inspected', $actor, $line->customerReturn->organization, $line->customerReturn->store, $line->customerReturn, newValues: [
                'customer_return_line_id' => $line->getKey(), 'condition' => $received->condition, 'released' => $release, 'written_off' => $writeOff, 'reason' => trim($reason),
            ]);
        }, 3);
    }

    /** @return array<string, string> condition => held quantity for one warehouse and variant */
    public function balances(int $organizationId, int $warehouseId, int $variantId): array
    {
        return DB::table('inventory_condition_movements')->where('organization_id', $organizationId)->where('warehouse_id', $warehouseId)->where('product_variant_id', $variantId)
            ->groupBy('condition')->selectRaw('`condition`, SUM(quantity) as qty')->pluck('qty', 'condition')
            ->map(fn ($v) => InventoryQuantity::normalize((string) $v))->all();
    }

    private function insert(CustomerReturnLine $line, int $warehouseId, string $condition, string $kind, string $quantity, ?int $movementId, ?string $reason, User $actor): void
    {
        DB::table('inventory_condition_movements')->insert([
            'organization_id' => $line->organization_id, 'warehouse_id' => $warehouseId, 'product_variant_id' => $line->product_variant_id,
            'customer_return_line_id' => $line->getKey(), 'condition' => $condition, 'kind' => $kind, 'quantity' => $quantity,
            'inventory_movement_id' => $movementId, 'reason' => $reason, 'performed_by_user_id' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
