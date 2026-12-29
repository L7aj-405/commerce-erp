<?php

namespace App\Actions\Procurement\Returns\Concerns;

use App\Actions\Concerns\MatchesActorTenant;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;

/** PUR-07: supplier documents are live only (P7-8) and need an active member of the order's store with the permission. */
trait AuthorizesSupplierReturn
{
    use MatchesActorTenant;

    private function authorizeSupplierDocument(User $actor, Organization $organization, Store $store, string $permission): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless($this->actorTenantMatches($actor, $organization, $store)
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $store->getKey())->exists()
            && $actor->hasPermission($organization, $permission), 403);
    }
}
