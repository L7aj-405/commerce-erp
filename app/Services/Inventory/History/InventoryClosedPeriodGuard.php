<?php

namespace App\Services\Inventory\History;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-02 (R-21): a closed inventory period refuses every stock movement and valuation entry whose effective date falls in
 * it. Called from the `creating` hooks of InventoryMovement and InventoryValuationEntry, so every writer is covered.
 *
 * Concurrency (modelled on FinanceClosedPeriodGuard): `inventory_period_locks` is read with a SHARED lock inside the
 * writer's transaction; closing and reopening take the same row exclusively as the first statement of their transaction.
 * A backdated write and a closing therefore serialise: either the write commits first and is part of the snapshot, or it
 * sees the new `closed_through` and is refused. Live only: Test Mode tables are never guarded.
 */
class InventoryClosedPeriodGuard
{
    public function closedThrough(int $organizationId): ?string
    {
        $query = DB::table('inventory_period_locks')->where('organization_id', $organizationId);
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $value = $query->value('closed_through');

        return $value === null ? null : Carbon::parse((string) $value)->toDateString();
    }

    public function assertOpen(int $organizationId, string $effectiveDate, string $field = 'date'): void
    {
        $closedThrough = $this->closedThrough($organizationId);
        if ($closedThrough !== null && $effectiveDate <= $closedThrough) {
            throw ValidationException::withMessages([$field => sprintf(
                'La période d’inventaire est clôturée jusqu’au %s : aucun mouvement de stock daté du %s ne peut être enregistré. Pour corriger, réouvrez la dernière clôture d’inventaire (motif obligatoire, tracé dans l’audit).',
                Carbon::parse($closedThrough)->format('d/m/Y'), Carbon::parse($effectiveDate)->format('d/m/Y'),
            )]);
        }
    }
}
