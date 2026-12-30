<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Enums\InventoryMovementType;
use App\Enums\WarehouseStatus;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountFreeze;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-01 step 8 (C1-8): post the approved variances in one transaction.
 *
 * Lock order: balances (9) — every line in frozen mode (to lift the marker), the variance lines otherwise — then the cost
 * states of the variance variants (11), then the session (12) and its lines. The status re-check under the session lock
 * plus `posted_movement_id` make a second posting impossible (INV-C4). Each non-zero line becomes one adjustment through
 * AdjustInventoryAction::record() (reserved stock protected, average valuation, unknown → unvalued), dated on the count
 * date. If one line cannot be posted (it would remove reserved stock), nothing is posted.
 */
class PostInventoryCountAction
{
    use ManagesInventoryCount;

    public const REFERENCE_TYPE = 'inventory_count_line';

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly InventoryCostEngine $costs,
        private readonly InventoryCountFreeze $freeze,
        private readonly AdjustInventoryAction $adjust,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $actor, InventoryCountSession $session, ?int $rowVersion = null): InventoryCountSession
    {
        $session->loadMissing(['organization', 'warehouse']);
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.post');
        if ($session->warehouse->status !== WarehouseStatus::Active) {
            throw ValidationException::withMessages(['warehouse_id' => 'L’entrepôt de cet inventaire n’est plus actif.']);
        }
        $orgId = (int) $organization->getKey();
        $sessionId = (int) $session->getKey();

        return $this->freeze->within($sessionId, fn () => DB::transaction(function () use ($actor, $organization, $session, $rowVersion, $orgId, $sessionId) {
            // Unlocked read only to know which rows to lock; everything is re-checked under the locks.
            $all = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $orgId)->where('inventory_count_session_id', $sessionId)->get(['id', 'product_variant_id', 'variance_quantity']);
            $variance = $all->filter(fn (InventoryCountLine $line) => $line->variance_quantity !== null && InventoryQuantity::compare($line->variance_quantity, InventoryQuantity::ZERO) !== 0);
            $lockLines = $session->mode === InventoryCountMode::Frozen ? $all : $variance;
            $variants = ProductVariant::query()->withoutGlobalScopes()->where('organization_id', $orgId)
                ->whereIn('id', $lockLines->pluck('product_variant_id')->all())->get()->keyBy('id');
            $balances = collect($this->balances->lockMany($organization, $lockLines->map(fn (InventoryCountLine $line) => [$session->warehouse, $variants[$line->product_variant_id]])->values()->all()))
                ->keyBy(fn ($balance) => (int) $balance->product_variant_id);
            $this->costs->lockStates($organization, $variance->pluck('product_variant_id')->all());

            $session = $this->lockSession($organization, $sessionId);
            if ($session->status === InventoryCountStatus::Posted || $session->status === InventoryCountStatus::Closed) {
                throw ValidationException::withMessages(['status' => 'Cet inventaire est déjà comptabilisé.']);
            }
            $this->assertStatus($session, [InventoryCountStatus::Approved], 'Seul un inventaire approuvé peut être comptabilisé.');
            $this->assertVersion($session, $rowVersion);
            $lines = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $orgId)->where('inventory_count_session_id', $sessionId)->orderBy('id')->lockForUpdate()->get();

            $blocked = [];
            $toPost = [];
            foreach ($lines as $line) {
                if ($line->posted_movement_id !== null || $line->variance_quantity === null) {
                    throw ValidationException::withMessages(['lines' => "La ligne #{$line->getKey()} n’est pas comptabilisable."]);
                }
                if (InventoryQuantity::compare($line->variance_quantity, InventoryQuantity::ZERO) === 0) {
                    continue;
                }
                if ($line->status !== InventoryCountLineStatus::Approved) {
                    throw ValidationException::withMessages(['lines' => 'Tous les écarts doivent être approuvés avant la comptabilisation.']);
                }
                $balance = $balances[(int) $line->product_variant_id] ?? null;
                if ($balance === null) {
                    throw ValidationException::withMessages(['lines' => 'Le stock a changé pendant la comptabilisation. Réessayez.']);
                }
                if (str_starts_with((string) $line->variance_quantity, '-')) {
                    $available = InventoryQuantity::subtract($balance->on_hand, $balance->reserved);
                    if (InventoryQuantity::compare($available, ltrim((string) $line->variance_quantity, '-')) < 0) {
                        $variant = $variants[$line->product_variant_id];
                        $blocked[] = sprintf('%s (écart %s, disponible %s)', $variant->sku ?: '#'.$variant->getKey(), InventoryQuantity::normalize($line->variance_quantity), $available);

                        continue;
                    }
                }
                $toPost[] = $line;
            }
            if ($blocked !== []) {
                throw ValidationException::withMessages(['lines' => 'Comptabilisation impossible : ces écarts négatifs dépassent le stock disponible (stock réservé). Libérez ou réaffectez les réservations, puis réessayez : '.implode(' ; ', $blocked)]);
            }

            $date = $session->count_date->toDateString();
            foreach ($toPost as $line) {
                $negative = str_starts_with((string) $line->variance_quantity, '-');
                $movement = $this->adjust->record(
                    $actor, $organization, $balances[(int) $line->product_variant_id], $session->warehouse, $variants[$line->product_variant_id],
                    $negative ? InventoryMovementType::AdjustmentOut : InventoryMovementType::AdjustmentIn,
                    ltrim((string) $line->variance_quantity, '-'),
                    "Écart d’inventaire physique {$session->session_number}",
                    $session->session_number,
                    [
                        'reference_type' => self::REFERENCE_TYPE,
                        'reference_id' => (int) $line->getKey(),
                        'occurred_at' => $date,
                        'metadata' => ['inventory_count_session_id' => $sessionId, 'counted' => (string) $line->counted_quantity, 'expected' => (string) $line->expected_quantity, 'round' => $line->round],
                        'audit_event' => 'inventory_count.line_posted',
                    ],
                );
                $line->posted_movement_id = $movement->getKey();
            }
            foreach ($lines as $line) {
                $line->status = InventoryCountLineStatus::Posted;
                $line->row_version = (int) $line->row_version + 1;
                $line->save();
            }
            if ($session->mode === InventoryCountMode::Frozen) {
                DB::table('inventory_balances')->where('organization_id', $orgId)->where('count_freeze_session_id', $sessionId)->update(['count_freeze_session_id' => null]);
            }
            $session->status = InventoryCountStatus::Posted;
            $session->posted_at = now();
            $session->posted_by_user_id = $actor->getKey();
            $session->row_version = (int) $session->row_version + 1;
            $session->save();
            $this->audit->record('inventory_count.posted', $actor, $organization, auditable: $session, newValues: [
                'session_number' => $session->session_number, 'movements' => count($toPost), 'count_date' => $date,
            ]);

            return $session;
        }));
    }
}
