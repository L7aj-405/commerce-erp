<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountApprovalPolicy;
use App\Services\Inventory\Counts\InventoryCountQuantities;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-01 step 6: close counting and compute discrepancies. variance = counted − expected; value = variance × current
 * average, NULL when the average is unknown (D-C7d); approvals required from the D-C7 policy. A session whose lines need
 * no approval (all zero) goes straight to `approved`.
 */
class SubmitInventoryCountAction
{
    use ManagesInventoryCount;

    public function __construct(
        private readonly InventoryCountQuantities $quantities,
        private readonly InventoryCountApprovalPolicy $policy,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $actor, InventoryCountSession $session, ?int $rowVersion = null): InventoryCountSession
    {
        $session->loadMissing('organization');
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.manage');

        return DB::transaction(function () use ($actor, $organization, $session, $rowVersion) {
            $session = $this->lockSession($organization, (int) $session->getKey());
            $this->assertStatus($session, [InventoryCountStatus::Counting], 'Seul un inventaire en cours de comptage peut être soumis.');
            $this->assertVersion($session, $rowVersion);
            $lines = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('inventory_count_session_id', $session->getKey())->orderBy('id')->lockForUpdate()->get();
            // Lines approved before a partial recount keep their variance and approvals; every other line must be counted.
            $uncounted = $lines->filter(fn (InventoryCountLine $line) => $line->status !== InventoryCountLineStatus::Approved
                && ($line->status !== InventoryCountLineStatus::Counted || $line->counted_quantity === null));
            if ($uncounted->isNotEmpty()) {
                throw ValidationException::withMessages(['lines' => sprintf('%d ligne(s) ne sont pas comptées. Comptez-les (0 si l’article est absent) avant de soumettre.', $uncounted->count())]);
            }
            $averages = $this->quantities->averages((int) $organization->getKey(), $lines->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all());
            $toApprove = 0;
            foreach ($lines as $line) {
                if ($line->status === InventoryCountLineStatus::Approved) {
                    continue;
                }
                $variance = InventoryQuantity::subtract($line->counted_quantity, $line->expected_quantity);
                $unit = $averages[(int) $line->product_variant_id] ?? null;
                $value = $unit === null ? null : ValuationMath::mul($variance, $unit);
                $line->variance_quantity = $variance;
                $line->variance_unit_cost = $unit;
                $line->variance_value = $value;
                $line->approvals_required = $this->policy->required($organization, $variance, $value);
                $line->row_version = (int) $line->row_version + 1;
                $line->save();
                $toApprove += $line->approvals_required > 0 ? 1 : 0;
            }
            $now = now();
            $session->status = $toApprove === 0 ? InventoryCountStatus::Approved : InventoryCountStatus::Review;
            $session->submitted_at = $now;
            $session->submitted_by_user_id = $actor->getKey();
            $session->approved_at = $toApprove === 0 ? $now : null;
            $session->row_version = (int) $session->row_version + 1;
            $session->save();
            $this->audit->record('inventory_count.submitted', $actor, $organization, auditable: $session, newValues: [
                'lines' => $lines->count(), 'lines_with_variance' => $toApprove,
                'two_level_lines' => $lines->where('approvals_required', 2)->count(),
            ]);

            return $session;
        });
    }
}
