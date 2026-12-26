<?php

namespace App\Services\Inventory\Counts;

use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\User;

/** INV-01 C1-6: what one member may see of a session. Decided server-side; restricted data is never sent. */
final class InventoryCountVisibility
{
    /** Blind session and a member who neither manages nor approves: no expected, snapshot, variance or others' counts. */
    public static function blind(User $user, Organization $organization, InventoryCountSession $session): bool
    {
        return (bool) $session->blind
            && ! $user->hasPermission($organization, 'inventory.counts.manage')
            && ! $user->hasPermission($organization, 'inventory.counts.approve');
    }

    public static function costs(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'product_cost.view');
    }
}
