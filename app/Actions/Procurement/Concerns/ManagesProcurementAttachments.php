<?php

namespace App\Actions\Procurement\Concerns;

use App\Actions\Concerns\MatchesActorTenant;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;

/**
 * PUR-04 T06: attachment writes are live-only, need `procurement.attachments.manage` and act in the target document's
 * store (the actor's active store and a store membership). `procurement.all_stores` does not replace the store here.
 */
trait ManagesProcurementAttachments
{
    use MatchesActorTenant;

    private function authorizeAttachments(User $actor, Organization $organization): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless($this->actorOrganizationMatches($actor, $organization)
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->hasPermission($organization, 'procurement.attachments.manage'), 403);
    }

    private function assertAttachmentStore(User $actor, Organization $organization, int $storeId): Store
    {
        $store = Store::query()->where('organization_id', $organization->getKey())->whereKey($storeId)->firstOrFail();
        abort_unless($this->actorTenantMatches($actor, $organization, $store)
            && $actor->storeMemberships()->where('store_id', $storeId)->exists(), 403);

        return $store;
    }
}
