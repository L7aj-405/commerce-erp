<?php

namespace App\Services\Procurement;

use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Services\Policies\PolicyResolver;
use App\Support\Decimal;

/**
 * PUR-03 (D-A4, Q-03-1): a purchase order needs approval when the organisation set a threshold and its total TTC is above
 * it, or unknown (an unpriced line). Applies to every purchase order, sales-driven ones included. No threshold = no approval.
 */
class PurchaseOrderApproval
{
    public function __construct(private readonly PolicyResolver $policies) {}

    public function required(PurchaseOrder $purchaseOrder): bool
    {
        // REGRESSION-FIX-01: the threshold is read from the stored organisation row, never from an Organization model the
        // caller loaded earlier (a sales-driven order used to inherit a stale in-memory model and skip approval).
        $organization = Organization::query()->whereKey($purchaseOrder->organization_id)->firstOrFail();
        $threshold = $this->policies->purchaseApprovalThreshold($organization);
        if ($threshold === null) {
            return false;
        }

        return $purchaseOrder->total_ttc === null || Decimal::compare((string) $purchaseOrder->total_ttc, $threshold) > 0;
    }
}
