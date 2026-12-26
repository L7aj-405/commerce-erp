<?php

namespace App\Actions\Procurement\Concerns;

use App\Models\Organization;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;

/** PUR-03 T05: replenishment rules and purchase requests are live-only and organisation-scoped. */
trait AuthorizesReplenishment
{
    /** @param list<string> $anyOf the actor needs at least one of these permissions */
    private function authorizeReplenishment(User $actor, Organization $organization, array $anyOf): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless((int) $actor->active_organization_id === (int) $organization->getKey()
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && collect($anyOf)->contains(fn (string $permission) => $actor->hasPermission($organization, $permission)), 403);
    }
}
