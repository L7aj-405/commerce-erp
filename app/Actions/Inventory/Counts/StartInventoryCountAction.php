<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Enums\WarehouseStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountFreeze;
use App\Services\Inventory\Counts\InventoryCountQuantities;
use App\Services\InventoryBalanceLocker;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-01 step 3: freeze the theoretical snapshot. Locks every balance of the scope (level 9, canonical order) so that no
 * writer is half-way, reads on_hand / reserved / in-transit / quarantine / average, creates one line per variant, sets the
 * freeze marker in frozen mode, then locks the session (12). The count date becomes the snapshot day (movements of the
 * posting are dated on it).
 */
class StartInventoryCountAction
{
    use ManagesInventoryCount;

    public const MAX_LINES = 20000;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly InventoryCountQuantities $quantities,
        private readonly InventoryCountFreeze $freeze,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $actor, InventoryCountSession $session, ?int $rowVersion = null): InventoryCountSession
    {
        $session->loadMissing(['organization', 'warehouse']);
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.manage');
        if ($session->warehouse->status !== WarehouseStatus::Active) {
            throw ValidationException::withMessages(['warehouse_id' => 'L’entrepôt de cet inventaire n’est plus actif.']);
        }
        $orgId = (int) $organization->getKey();
        $warehouseId = (int) $session->warehouse_id;

        return DB::transaction(function () use ($actor, $organization, $session, $rowVersion, $orgId, $warehouseId) {
            $variantIds = $this->quantities->scopeVariantIds($session);
            if ($variantIds === []) {
                throw ValidationException::withMessages(['scope' => 'Aucun article de cet entrepôt ne correspond au périmètre choisi.']);
            }
            if (count($variantIds) > self::MAX_LINES) {
                throw ValidationException::withMessages(['scope' => 'Le périmètre dépasse '.self::MAX_LINES.' articles : découpez l’inventaire par catégorie ou par marque.']);
            }
            $variants = ProductVariant::query()->withoutGlobalScopes()->where('organization_id', $orgId)->whereIn('id', $variantIds)->get()->keyBy('id');
            $warehouse = $session->warehouse;

            // Level 9 first: every balance of the scope, ascending (warehouse, variant). A frozen balance of ANOTHER session
            // is refused here by the locker, so two frozen sessions never overlap.
            $locked = $this->freeze->within((int) $session->getKey(), fn () => $this->balances->lockMany(
                $organization, $variants->map(fn (ProductVariant $variant) => [$warehouse, $variant])->values()->all(),
            ));
            $locked = collect($locked)->keyBy(fn (InventoryBalance $balance) => (int) $balance->product_variant_id);

            $session = $this->lockSession($organization, (int) $session->getKey());
            $this->assertStatus($session, [InventoryCountStatus::Draft], 'Seul un inventaire en brouillon peut être démarré.');
            $this->assertVersion($session, $rowVersion);
            if ($session->mode === InventoryCountMode::Frozen) {
                $this->assertNoOpenCountOverlap($session, $variantIds);
            }

            $inTransit = $this->quantities->inTransitOut($orgId, $warehouseId, $variantIds);
            $quarantine = $this->quantities->quarantine($orgId, $warehouseId, $variantIds);
            $averages = $this->quantities->averages($orgId, $variantIds);
            $now = now();
            $rows = [];
            foreach ($variantIds as $variantId) {
                $balance = $locked[$variantId];
                $rows[] = [
                    'organization_id' => $orgId,
                    'inventory_count_session_id' => $session->getKey(),
                    'product_variant_id' => $variantId,
                    'round' => 1,
                    'status' => InventoryCountLineStatus::Pending->value,
                    'added_during_count' => false,
                    'snapshot_on_hand' => InventoryQuantity::normalize($balance->on_hand),
                    'snapshot_reserved' => InventoryQuantity::normalize($balance->reserved),
                    'snapshot_in_transit' => $inTransit[$variantId] ?? InventoryQuantity::ZERO,
                    'snapshot_quarantine' => $quarantine[$variantId] ?? InventoryQuantity::ZERO,
                    'snapshot_average_cost' => $averages[$variantId] ?? null,
                    'approvals_required' => 0,
                    'row_version' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                // Every row is forced into the session's organisation (defence in depth on the bulk insert).
                InventoryCountLine::query()->insert(array_map(fn (array $row) => ['organization_id' => $orgId] + $row, $chunk));
            }
            if ($session->mode === InventoryCountMode::Frozen) {
                foreach (array_chunk($locked->map(fn (InventoryBalance $balance) => (int) $balance->getKey())->values()->all(), 500) as $ids) {
                    DB::table('inventory_balances')->where('organization_id', $orgId)->whereIn('id', $ids)->update(['count_freeze_session_id' => $session->getKey()]);
                }
            }

            $plannedDate = $session->count_date?->toDateString();
            $session->status = InventoryCountStatus::Counting;
            $session->count_date = $now->toDateString();
            $session->started_at = $now;
            $session->started_by_user_id = $actor->getKey();
            $session->line_count = count($rows);
            $session->row_version = (int) $session->row_version + 1;
            $session->save();
            $this->audit->record('inventory_count.started', $actor, $organization, auditable: $session, newValues: [
                'mode' => $session->mode->value, 'lines' => count($rows), 'planned_date' => $plannedDate, 'count_date' => $session->count_date->toDateString(),
            ]);

            return $session;
        });
    }

    /**
     * Frozen sessions on the same warehouse must not overlap: the freeze marker holds one session id per balance. (Cut-off
     * sessions may overlap: they never mark balances.)
     *
     * @param  list<int>  $variantIds
     */
    private function assertNoOpenCountOverlap(InventoryCountSession $session, array $variantIds): void
    {
        $overlap = DB::table('inventory_count_lines as l')
            ->join('inventory_count_sessions as s', 's.id', '=', 'l.inventory_count_session_id')
            ->where('s.organization_id', $session->organization_id)
            ->where('s.warehouse_id', $session->warehouse_id)
            ->where('s.id', '!=', $session->getKey())
            ->where('s.mode', InventoryCountMode::Frozen->value)
            ->whereIn('s.status', [InventoryCountStatus::Counting->value, InventoryCountStatus::Review->value, InventoryCountStatus::Approved->value])
            ->whereIn('l.product_variant_id', $variantIds)
            ->value('s.session_number');
        if ($overlap !== null) {
            throw ValidationException::withMessages(['scope' => "Des articles du périmètre sont déjà gelés par l’inventaire {$overlap}."]);
        }
    }
}
