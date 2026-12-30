<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\ProcurementAttachment;
use App\Models\User;
use App\Services\ActiveTenantContext;
use App\Services\Procurement\ProcurementAttachmentTargets;

/**
 * PUR-04 T06: reading an attachment follows the visibility of its document (procurement.view and a visible store).
 * Writes are authorized by the attach / remove actions.
 */
class ProcurementAttachmentPolicy
{
    public function __construct(
        private readonly ActiveTenantContext $context,
        private readonly ProcurementAttachmentTargets $targets,
    ) {}

    public function view(User $user, ProcurementAttachment $attachment): bool
    {
        $organization = $this->context->organization();
        if (! $organization instanceof Organization
            || (int) $organization->getKey() !== (int) $attachment->organization_id
            || ! $user->hasPermission($organization, 'procurement.view')) {
            return false;
        }
        $visible = PurchaseOrderPolicy::visibleStoreIds($user, $organization);

        return $visible === null || in_array($this->targets->storeId(
            $this->targets->resolve($organization, $attachment->attachable_type, (int) $attachment->attachable_id),
        ), $visible, true);
    }
}
