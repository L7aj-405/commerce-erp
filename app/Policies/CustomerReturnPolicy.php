<?php

namespace App\Policies;

use App\Models\CustomerReturn;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\ActiveTenantContext;
use App\Services\Sandbox\SandboxContext;

class CustomerReturnPolicy
{
    public function __construct(private readonly ActiveTenantContext $context) {}

    public function viewAny(User $user, Organization $organization, Store $store): bool
    {
        return $this->scope($organization->id, $store->id) && $user->hasPermission($organization, 'sales_returns.view');
    }

    public function view(User $user, CustomerReturn $return): bool
    {
        return $this->allowed($user, $return, 'sales_returns.view');
    }

    public function receive(User $user, CustomerReturn $return): bool
    {
        return $return->status === 'draft' && $this->allowed($user, $return, 'sales_returns.receive');
    }

    public function cancel(User $user, CustomerReturn $return): bool
    {
        return $return->status === 'draft' && $this->allowed($user, $return, 'sales_returns.cancel');
    }

    /** R04: issuing the credit note of a received return. */
    public function processFinancials(User $user, CustomerReturn $return): bool
    {
        return $return->status === 'received' && $this->allowed($user, $return, 'credit_notes.issue');
    }

    /** R04: amounts are shown only to users who may already see sales or finance figures; warehouse staff do not. */
    public static function seesAmounts(User $user, int $organizationId): bool
    {
        return collect(['sales_orders.view', 'invoices.view', 'credit_notes.view', 'credit_notes.issue', 'payments.view', 'payments.refund'])
            ->contains(fn (string $permission) => $user->hasPermission($organizationId, $permission));
    }

    public function refund(User $user, CustomerReturn $return): bool
    {
        return $return->status === 'received' && $this->allowed($user, $return, 'payments.refund');
    }

    private function allowed(User $user, CustomerReturn $return, string $permission): bool
    {
        return (string) $return->sandbox_id === (string) app(SandboxContext::class)->id() && $this->scope($return->organization_id, $return->store_id) && $user->hasPermission($return->organization_id, $permission);
    }

    private function scope(int $organizationId, int $storeId): bool
    {
        return $this->context->organization()?->id === $organizationId && $this->context->store()?->id === $storeId;
    }
}
