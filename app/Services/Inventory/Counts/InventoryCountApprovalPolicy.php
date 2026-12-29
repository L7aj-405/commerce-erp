<?php

namespace App\Services\Inventory\Counts;

use App\Models\InventoryCountLine;
use App\Models\Organization;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\Policies\PolicyResolver;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;

/**
 * INV-01 D-C7: how many independent approvals a line needs and who may give them.
 * - zero variance → 0; otherwise 1;
 * - 2 when |variance qty| ≥ quantity threshold, or |variance value| ≥ value threshold, or the value is unknown while a value
 *   threshold is configured (unknown is never treated as zero);
 * - an approver never recorded (or voided) an entry of the line's current round; level 2 differs from level 1.
 */
class InventoryCountApprovalPolicy
{
    public function __construct(private readonly PolicyResolver $policies) {}

    public function required(Organization $organization, string $varianceQuantity, ?string $varianceValue): int
    {
        if (InventoryQuantity::compare($varianceQuantity, InventoryQuantity::ZERO) === 0) {
            return 0;
        }
        $quantityThreshold = $this->policies->inventoryCountQuantityThreshold($organization);
        if ($quantityThreshold !== null && ValuationMath::cmp(ValuationMath::abs($varianceQuantity), $quantityThreshold) >= 0) {
            return 2;
        }
        $valueThreshold = $this->policies->inventoryCountValueThreshold($organization);
        if ($valueThreshold !== null && ($varianceValue === null || ValuationMath::cmp(ValuationMath::abs($varianceValue), $valueThreshold) >= 0)) {
            return 2;
        }

        return 1;
    }

    /** @return list<int> users who recorded or voided an entry of the line's current round */
    public function counters(InventoryCountLine $line): array
    {
        return DB::table('inventory_count_entries')->where('organization_id', $line->organization_id)
            ->where('inventory_count_line_id', $line->getKey())->where('round', $line->round)
            ->whereNotNull('counted_by_user_id')->distinct()->pluck('counted_by_user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Why $userId may not give the next approval of the line, or null when allowed.
     *
     * @param  list<int>  $approverIds  approvers of the current round, in level order
     */
    public function refusal(InventoryCountLine $line, int $userId, array $approverIds): ?string
    {
        if ((int) $line->approvals_required === 0) {
            return 'no_variance';
        }
        if (count($approverIds) >= (int) $line->approvals_required) {
            return 'already_approved';
        }
        if (in_array($userId, $this->counters($line), true)) {
            return 'own_count';
        }
        if (in_array($userId, $approverIds, true)) {
            return 'already_approved_by_you';
        }

        return null;
    }
}
