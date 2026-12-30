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
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Carbon;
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
 * Holding never touches sellable balances. A line is received once; each inspection carries its own operation key (unique
 * per line × kind × key), so a replayed inspection can never move stock twice. UAT-FIX-01 T24: every inspected quantity is
 * decided explicitly (released, written off, or still held); nothing is ever written off implicitly.
 */
class ReturnConditionStock
{
    public const DISPOSITIONS = ['resalable', 'damaged', 'quarantine', 'no_return'];

    /** operation_key of the reception row (one per line). */
    private const RECEPTION_KEY = 'reception';

    public function __construct(private readonly InventoryBalanceLocker $balances, private readonly AuditLogger $audit, private readonly InventoryCostEngine $costs) {}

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
        $this->insert($line, $warehouse->getKey(), $condition, 'received', InventoryQuantity::normalize((string) $line->quantity), null, $return->reason, $actor, self::RECEPTION_KEY);
    }

    /** @return string quantity still held for a return line */
    public function held(CustomerReturnLine $line): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)
            ->where('customer_return_line_id', $line->getKey())->sum('quantity') ?: '0'));
    }

    /**
     * Inspection of the units held for one return line (UAT-FIX-01 T24). Each quantity is decided explicitly:
     *   $release   units go back into sellable stock through an inventory movement (quarantine only);
     *   $writeOff  units are recorded as a LOSS: requires $confirmLoss, inventory.adjust and a reason; audited as a loss;
     *   the rest STAYS held (quarantine / damaged) until a later inspection decides it.
     * $operationKey identifies this inspection: a replay with the same key changes nothing.
     *
     * @return array{released: string, written_off: string, held: string}
     */
    public function inspect(User $actor, CustomerReturnLine $line, string $release, string $writeOff, string $reason, string $operationKey, bool $confirmLoss = false): array
    {
        abort_unless($actor->active_organization_id === $line->organization_id && $actor->hasPermission($line->organization_id, 'inventory.adjust'), 403);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Le motif d’inspection est obligatoire.']);
        }
        $operationKey = trim($operationKey);
        if ($operationKey === '' || mb_strlen($operationKey) > 64 || in_array($operationKey, ['legacy', self::RECEPTION_KEY], true)) {
            throw ValidationException::withMessages(['operation_key' => 'Identifiant d’inspection invalide.']);
        }
        foreach (['release' => $release, 'write_off' => $writeOff] as $field => $quantity) {
            if (! is_numeric($quantity) || InventoryQuantity::compare(InventoryQuantity::normalize($quantity), '0') < 0) {
                throw ValidationException::withMessages([$field => 'La quantité doit être un nombre positif ou nul.']);
            }
        }
        $release = InventoryQuantity::normalize($release);
        $writeOff = InventoryQuantity::normalize($writeOff);
        $decided = InventoryQuantity::add($release, $writeOff);
        if (InventoryQuantity::compare($decided, '0') <= 0) {
            throw ValidationException::withMessages(['release' => 'Indiquez la quantité à remettre en stock et/ou à passer en perte ; le reste reste en quarantaine.']);
        }

        return DB::transaction(function () use ($actor, $line, $release, $writeOff, $decided, $reason, $operationKey, $confirmLoss) {
            $line = CustomerReturnLine::query()->where('organization_id', $line->organization_id)->whereKey($line->getKey())->lockForUpdate()->with(['customerReturn', 'productVariant'])->firstOrFail();
            $received = DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)->where('customer_return_line_id', $line->getKey())
                ->where('kind', 'received')->lockForUpdate()->first();
            if ($received === null) {
                throw ValidationException::withMessages(['line' => 'Cette ligne n’est pas en quarantaine ni en stock endommagé.']);
            }
            $replayed = DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)->where('customer_return_line_id', $line->getKey())
                ->where('operation_key', $operationKey)->exists();
            if ($replayed) {
                return ['released' => '0.0000', 'written_off' => '0.0000', 'held' => $this->held($line)]; // a replay changes nothing
            }
            $held = $this->held($line);
            if (InventoryQuantity::compare($decided, $held) > 0) {
                throw ValidationException::withMessages(['release' => "Les quantités remises en stock et passées en perte ne peuvent dépasser les {$held} unité(s) encore en quarantaine."]);
            }
            if ($received->condition === 'damaged' && InventoryQuantity::compare($release, '0') > 0) {
                throw ValidationException::withMessages(['release' => 'Un article endommagé ne revient jamais en stock vendable : passez-le en perte ou laissez-le en stock endommagé.']);
            }
            if (InventoryQuantity::compare($writeOff, '0') > 0 && ! $confirmLoss) {
                throw ValidationException::withMessages(['confirm_write_off' => "Confirmez la perte de {$writeOff} unité(s) : elle sort définitivement du stock et est tracée."]);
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
                $movement->reason = $reason;
                $movement->metadata = ['customer_return_line_id' => $line->getKey(), 'disposition' => 'quarantine_release', 'operation_key' => $operationKey];
                $movement->performed_by_user_id = $actor->getKey();
                $movement->save();
                $this->costs->recordMovement($movement, CostBasis::average(), $actor); // PUR-06: released at the average (P6-2, P6-4)
                $balance->on_hand = $after;
                $balance->save();
                $this->insert($line, $warehouse->getKey(), $received->condition, 'released', Decimal::subtract('0', $release), $movement->getKey(), $reason, $actor, $operationKey);
            }
            if (InventoryQuantity::compare($writeOff, '0') > 0) {
                $this->insert($line, $warehouse->getKey(), $received->condition, 'written_off', Decimal::subtract('0', $writeOff), null, $reason, $actor, $operationKey);
                // The loss has its own audit trail (who, how many, why), distinct from the inspection.
                $this->audit->record('customer_return.condition_written_off', $actor, $line->customerReturn->organization, $line->customerReturn->store, $line->customerReturn, newValues: [
                    'customer_return_line_id' => $line->getKey(), 'product_variant_id' => $line->product_variant_id, 'warehouse_id' => $warehouse->getKey(),
                    'condition' => $received->condition, 'quantity' => $writeOff, 'reason' => $reason, 'operation_key' => $operationKey,
                ]);
            }
            $remaining = InventoryQuantity::subtract($held, $decided);
            $this->audit->record('customer_return.condition_inspected', $actor, $line->customerReturn->organization, $line->customerReturn->store, $line->customerReturn, newValues: [
                'customer_return_line_id' => $line->getKey(), 'condition' => $received->condition, 'released' => $release, 'written_off' => $writeOff,
                'still_held' => $remaining, 'reason' => $reason, 'operation_key' => $operationKey,
            ]);

            return ['released' => $release, 'written_off' => $writeOff, 'held' => $remaining];
        }, 3);
    }

    /**
     * Loss / release history of one return line, newest first (who, when, how many, why).
     *
     * @return list<array{kind: string, quantity: string, reason: ?string, by: ?string, at: ?string}>
     */
    public function history(CustomerReturnLine $line): array
    {
        return DB::table('inventory_condition_movements as m')->leftJoin('users as u', 'u.id', '=', 'm.performed_by_user_id')
            ->where('m.organization_id', $line->organization_id)->where('m.customer_return_line_id', $line->getKey())->whereIn('m.kind', ['released', 'written_off'])
            ->orderByDesc('m.id')->limit(50)->get(['m.kind', 'm.quantity', 'm.reason', 'u.name as by', 'm.created_at as at'])
            ->map(fn ($row) => ['kind' => $row->kind, 'quantity' => ltrim(InventoryQuantity::normalize((string) $row->quantity), '-'), 'reason' => $row->reason,
                'by' => $row->by, 'at' => $row->at === null ? null : Carbon::parse($row->at)->toIso8601String()])->all();
    }

    /** @return array<string, string> condition => held quantity for one warehouse and variant */
    public function balances(int $organizationId, int $warehouseId, int $variantId): array
    {
        return DB::table('inventory_condition_movements')->where('organization_id', $organizationId)->where('warehouse_id', $warehouseId)->where('product_variant_id', $variantId)
            ->groupBy('condition')->selectRaw('`condition`, SUM(quantity) as qty')->pluck('qty', 'condition')
            ->map(fn ($v) => InventoryQuantity::normalize((string) $v))->all();
    }

    private function insert(CustomerReturnLine $line, int $warehouseId, string $condition, string $kind, string $quantity, ?int $movementId, ?string $reason, User $actor, string $operationKey): void
    {
        DB::table('inventory_condition_movements')->insert([
            'organization_id' => $line->organization_id, 'warehouse_id' => $warehouseId, 'product_variant_id' => $line->product_variant_id,
            'customer_return_line_id' => $line->getKey(), 'condition' => $condition, 'kind' => $kind, 'operation_key' => $operationKey, 'quantity' => $quantity,
            'inventory_movement_id' => $movementId, 'reason' => $reason, 'performed_by_user_id' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
