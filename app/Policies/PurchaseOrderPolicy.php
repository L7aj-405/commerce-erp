<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ActiveTenantContext;

/** Supplier purchase orders reuse the procurement permissions (procurement.view / procurement.manage). */
class PurchaseOrderPolicy
{
    public function __construct(private readonly ActiveTenantContext $context) {}

    public function viewAny(User $user, Organization $organization): bool
    {
        return $this->allowed($user, $organization->getKey(), 'procurement.view');
    }

    /** PUR-03 T06 (D-A2): a purchase order of another store is visible only with organisation-wide purchasing access. */
    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->allowed($user, $purchaseOrder->organization_id, 'procurement.view')
            && ($user->hasPermission($purchaseOrder->organization_id, 'procurement.all_stores')
                || $user->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists());
    }

    /**
     * Store ids whose purchasing documents the user may list; null = every store (organisation-wide access).
     *
     * @return list<int>|null
     */
    public static function visibleStoreIds(User $user, Organization $organization): ?array
    {
        if ($user->hasPermission($organization, 'procurement.all_stores')) {
            return null;
        }

        return $user->storeMemberships()->where('organization_id', $organization->getKey())->pluck('store_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Create from requirements, cancel. */
    public function manage(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->allowed($user, $purchaseOrder->organization_id, 'procurement.manage');
    }

    /** PUR-03: create / edit draft purchase orders for stock or new products (no sales order). */
    public function createIndependent(User $user, Organization $organization): bool
    {
        return $this->allowed($user, $organization->getKey(), 'procurement.orders.create');
    }

    /** Record the physical receipt of supplier goods (the existing procurement.receive permission). */
    public function receive(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->allowed($user, $purchaseOrder->organization_id, 'procurement.receive');
    }

    private function allowed(User $user, int $organizationId, string $permission): bool
    {
        return $this->context->organization()?->getKey() === $organizationId
            && $user->hasPermission($organizationId, $permission);
    }
}
