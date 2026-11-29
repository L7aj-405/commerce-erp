<?php

namespace App\Services\Mcp;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;

/**
 * Mirror of McpConnectionController's administrator rule (owner, or an active member holding the `owner` or `admin`
 * role), for the shared prop that decides whether the organization-level AI/MCP menu entry is shown. The controller
 * keeps authorizing on its own; NavigationDestinationAuthorizationTest fails if the two ever disagree.
 */
final class McpAdministration
{
    public static function isAdministrator(User $user, Organization $organization): bool
    {
        if ((int) $organization->owner_id === (int) $user->getKey()) {
            return true;
        }

        return OrganizationMembership::query()->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())->where('status', 'active')
            ->whereHas('role', fn ($query) => $query->whereIn('slug', ['owner', 'admin']))->exists();
    }
}
