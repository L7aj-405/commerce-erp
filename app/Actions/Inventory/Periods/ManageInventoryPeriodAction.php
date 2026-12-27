<?php

namespace App\Actions\Inventory\Periods;

use App\Enums\InventoryCountStatus;
use App\Models\InventoryPeriodClosure;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\History\InventoryHistoryService;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use App\Support\LockedRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-02 (R-20, R-21): close an inventory period (period-end snapshot, backdated stock writes refused afterwards) and reopen
 * the last closing (mandatory reason, audited). The period lock row is claimed exclusively as the FIRST statement of the
 * transaction, so the snapshot read after it includes every write that passed the guard before (see
 * InventoryClosedPeriodGuard). Live only.
 */
class ManageInventoryPeriodAction
{
    public function __construct(private readonly InventoryHistoryService $history, private readonly AuditLogger $audit) {}

    public function close(User $actor, Organization $organization, string $periodEnd, ?string $notes = null): InventoryPeriodClosure
    {
        $this->authorize($actor, $organization, 'inventory.periods.close');
        try {
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $periodEnd);
        } catch (\Throwable) {
            $end = false;
        }
        if ($end === false) {
            throw ValidationException::withMessages(['period_end' => 'Date de clôture invalide.']);
        }
        $end = $end->toDateString();
        if ($end >= now()->toDateString()) {
            throw ValidationException::withMessages(['period_end' => 'Seule une journée passée peut être clôturée (au plus tard hier).']);
        }
        $notes = mb_substr(trim((string) $notes), 0, 1000) ?: null;
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $end, $notes) {
            $closedThrough = $this->lockPeriodRow($orgId);
            if ($closedThrough !== null && $end <= $closedThrough) {
                throw ValidationException::withMessages(['period_end' => 'Cette date est déjà clôturée (clôture jusqu’au '.CarbonImmutable::parse($closedThrough)->format('d/m/Y').').']);
            }
            $open = DB::table('inventory_count_sessions')->where('organization_id', $orgId)
                ->whereIn('status', [InventoryCountStatus::Counting->value, InventoryCountStatus::Review->value, InventoryCountStatus::Approved->value])
                ->whereDate('count_date', '<=', $end)->value('session_number');
            if ($open !== null) {
                throw ValidationException::withMessages(['period_end' => "L’inventaire physique {$open} est daté dans cette période : comptabilisez-le ou annulez-le avant de clôturer."]);
            }

            $quantities = $this->history->quantitiesAsOf($orgId, $end);
            $quarantine = $this->history->quarantineAsOf($orgId, $end);
            $variants = [];
            foreach (array_merge(array_keys($quantities), array_keys($quarantine)) as $key) {
                $variants[(int) explode(':', $key)[1]] = true;
            }
            $variantIds = array_keys($variants);
            $valuation = $this->history->valuationAsOf($orgId, $end, $variantIds);

            $closure = new InventoryPeriodClosure;
            $closure->organization_id = $orgId;
            $closure->period_start = $closedThrough === null ? null : CarbonImmutable::parse($closedThrough)->addDay()->toDateString();
            $closure->period_end = $end;
            $closure->status = 'closed';
            $closure->notes = $notes;
            $closure->closed_by_user_id = $actor->getKey();
            $closure->closed_at = now();
            $closure->save();

            $now = now();
            $rows = [];
            $byVariant = [];
            foreach (array_unique(array_merge(array_keys($quantities), array_keys($quarantine))) as $key) {
                [$wh, $variant] = array_map('intval', explode(':', $key));
                $qty = $quantities[$key] ?? InventoryQuantity::ZERO;
                $byVariant[$variant] = InventoryQuantity::add($byVariant[$variant] ?? InventoryQuantity::ZERO, $qty);
                $rows[] = ['organization_id' => $orgId, 'inventory_period_closure_id' => $closure->getKey(), 'warehouse_id' => $wh, 'product_variant_id' => $variant,
                    'quantity' => $qty, 'quarantine_quantity' => $quarantine[$key] ?? InventoryQuantity::ZERO, 'valued_quantity' => null, 'unvalued_quantity' => null,
                    'untracked_quantity' => null, 'value' => null, 'average_cost' => null, 'valuation_available' => false, 'created_at' => $now];
            }
            $totals = ['qty' => '0.0000', 'valued' => '0.0000', 'unvalued' => '0.0000', 'untracked' => '0.0000', 'value' => '0.0000'];
            ksort($byVariant);
            foreach ($byVariant as $variant => $qty) {
                $v = $valuation[$variant] ?? null;
                $tracked = $v === null ? '0.0000' : ValuationMath::add($v['valued'], $v['unvalued']);
                $untracked = ValuationMath::sub(ValuationMath::round4($qty), $tracked);
                $rows[] = ['organization_id' => $orgId, 'inventory_period_closure_id' => $closure->getKey(), 'warehouse_id' => null, 'product_variant_id' => $variant,
                    'quantity' => $qty, 'quarantine_quantity' => InventoryQuantity::ZERO, 'valued_quantity' => $v['valued'] ?? null, 'unvalued_quantity' => $v['unvalued'] ?? null,
                    'untracked_quantity' => $untracked, 'value' => $v === null || (ValuationMath::isZero($v['valued']) && ! ValuationMath::isZero(ValuationMath::round4($qty))) ? null : $v['value'], 'average_cost' => $v['average'] ?? null, 'valuation_available' => $v !== null, 'created_at' => $now];
                $totals['qty'] = ValuationMath::add($totals['qty'], ValuationMath::round4($qty));
                $totals['valued'] = ValuationMath::add($totals['valued'], $v['valued'] ?? '0.0000');
                $totals['unvalued'] = ValuationMath::add($totals['unvalued'], $v['unvalued'] ?? '0.0000');
                $totals['untracked'] = ValuationMath::add($totals['untracked'], $untracked);
                $totals['value'] = ValuationMath::add($totals['value'], $v['value'] ?? '0.0000');
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                // Every row is forced into the closing's organisation (defence in depth on the bulk insert).
                DB::table('inventory_period_snapshots')->insert(array_map(fn (array $row) => ['organization_id' => $orgId] + $row, $chunk));
            }
            // Snapshot totals are written once, through the query builder: the model only allows a reopening afterwards.
            DB::table('inventory_period_closures')->where('organization_id', $orgId)->where('id', $closure->getKey())->update([
                'total_quantity' => $totals['qty'], 'valued_quantity' => $totals['valued'], 'unvalued_quantity' => $totals['unvalued'],
                'untracked_quantity' => $totals['untracked'], 'total_value' => $totals['value'], 'snapshot_rows' => count($rows),
            ]);
            DB::table('inventory_period_locks')->where('organization_id', $orgId)->update(['closed_through' => $end, 'updated_at' => $now]);
            $this->audit->record('inventory_period.closed', $actor, $organization, auditable: $closure, newValues: [
                'period_end' => $end, 'previous_closed_through' => $closedThrough, 'snapshot_rows' => count($rows),
                'total_quantity' => $totals['qty'], 'total_value' => $totals['value'], 'unvalued_quantity' => $totals['unvalued'], 'untracked_quantity' => $totals['untracked'],
            ]);

            return $closure->refresh();
        });
    }

    public function reopen(User $actor, InventoryPeriodClosure $closure, string $reason): InventoryPeriodClosure
    {
        $organization = Organization::query()->findOrFail($closure->organization_id);
        $this->authorize($actor, $organization, 'inventory.periods.reopen');
        $reason = mb_substr(trim($reason), 0, 1000);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de la réouverture.']);
        }
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $closure, $reason) {
            $closedThrough = $this->lockPeriodRow($orgId);
            $closure = InventoryPeriodClosure::query()->withoutGlobalScopes()->where('organization_id', $orgId)->whereKey($closure->getKey())->lockForUpdate()->firstOrFail();
            if ($closure->status !== 'closed' || $closedThrough === null || $closure->period_end->toDateString() !== $closedThrough) {
                throw ValidationException::withMessages(['closure' => 'Seule la dernière clôture d’inventaire peut être réouverte.']);
            }
            $previous = InventoryPeriodClosure::query()->withoutGlobalScopes()->where('organization_id', $orgId)->where('status', 'closed')
                ->whereKeyNot($closure->getKey())->orderByDesc('period_end')->value('period_end');
            $closure->status = 'reopened';
            $closure->reopened_by_user_id = $actor->getKey();
            $closure->reopened_at = now();
            $closure->reopen_reason = $reason;
            $closure->save();
            $newThrough = $previous === null ? null : CarbonImmutable::parse((string) $previous)->toDateString();
            DB::table('inventory_period_locks')->where('organization_id', $orgId)->update(['closed_through' => $newThrough, 'updated_at' => now()]);
            $this->audit->record('inventory_period.reopened', $actor, $organization, auditable: $closure, newValues: [
                'period_end' => $closure->period_end->toDateString(), 'closed_through' => $newThrough, 'reason' => $reason,
            ]);

            return $closure;
        });
    }

    /** Claim the organisation's lock row exclusively (first statement of the transaction) and return closed_through. */
    private function lockPeriodRow(int $orgId): ?string
    {
        LockedRow::claim('inventory_period_locks', ['organization_id' => $orgId], ['closed_through' => null, 'created_at' => now(), 'updated_at' => now()]);
        $value = DB::table('inventory_period_locks')->where('organization_id', $orgId)->lockForUpdate()->value('closed_through');

        return $value === null ? null : CarbonImmutable::parse((string) $value)->toDateString();
    }

    private function authorize(User $actor, Organization $organization, string $permission): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless((int) $actor->active_organization_id === (int) $organization->getKey() && $organization->status === 'active'
            && $actor->hasPermission($organization, $permission), 403);
    }
}
