<?php

namespace App\Actions\Inventory\Valuation\Concerns;

use App\Models\InventoryOpeningValuation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;

/** PUR-06: opening valuations are live-only (P6-5), organisation-level and need product_cost.view to see costs. */
trait AuthorizesValuationAction
{
    private function authorizeValuation(User $actor, Organization $organization, string $permission): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless(
            (int) $actor->active_organization_id === (int) $organization->getKey()
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->hasPermission($organization, $permission)
            && $actor->hasPermission($organization, 'product_cost.view'),
            403
        );
    }

    private function lockedValuation(InventoryOpeningValuation $valuation): InventoryOpeningValuation
    {
        return InventoryOpeningValuation::query()->where('organization_id', $valuation->organization_id)->whereKey($valuation->getKey())
            ->lockForUpdate()->firstOrFail();
    }
}
