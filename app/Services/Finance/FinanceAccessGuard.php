<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\Store;
use App\Models\User;

/**
 * Finance's own authorization path — deliberately independent of
 * ActiveTenantContext and of InvoicePolicy/PaymentPolicy.
 *
 * Those existing policies hard-require the user's currently active STORE to
 * match the record being viewed (see InvoicePolicy::scope() /
 * PaymentPolicy::scope()), because ordinary Sales/POS access is scoped to one
 * store at a time. Finance reporting is inherently cross-store — a Finance
 * user must be able to see the whole organization's numbers, or pick any one
 * store, without touching their global "active store" switcher. Reusing the
 * existing policies here would either wrongly 404/403 a legitimate Finance
 * request or (if "fixed" by loosening those policies) leak cross-store access
 * to every Sales/POS user too. So every Finance controller authorizes through
 * here instead: organization + explicit permission only, never the active
 * store.
 */
class FinanceAccessGuard
{
    public function authorizeView(User $user, Organization $organization): void
    {
        abort_unless($user->hasPermission($organization, 'finance.view'), 403);
    }

    public function authorizeReceivables(User $user, Organization $organization): void
    {
        abort_unless(
            $user->hasPermission($organization, 'finance.receivables.view')
                || $user->hasPermission($organization, 'finance.view'),
            403,
        );
    }

    public function authorizeExport(User $user, Organization $organization): void
    {
        abort_unless($user->hasPermission($organization, 'finance.export'), 403);
    }

    public function authorizeMonthlySituation(User $user, Organization $organization): void
    {
        abort_unless($user->hasPermission($organization, 'finance.monthly_situation.view'), 403);
    }

    public function authorizeMonthlySituationManage(User $user, Organization $organization): void
    {
        abort_unless($user->hasPermission($organization, 'finance.monthly_situation.manage'), 403);
    }

    public function authorizeMonthlySituationExport(User $user, Organization $organization): void
    {
        abort_unless($user->hasPermission($organization, 'finance.monthly_situation.export'), 403);
    }

    /**
     * The accountant package's « Décaissements et charges » sheet lists outgoing payments and the obligations they settle: month-end
     * data. It is added only for a member who may read that data AND export it (the same pair the month-end Excel export demands),
     * on every entry point (dossier, full package, personalised package); everybody else gets the package they always got.
     */
    public function mayExportDisbursements(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'finance.monthly_situation.view')
            && $user->hasPermission($organization, 'finance.monthly_situation.export');
    }

    public function authorizeOutgoingPaymentManage(User $user, Organization $organization): void
    {
        abort_unless($user->hasPermission($organization, 'finance.outgoing_payments.manage'), 403);
    }

    /**
     * Resolve an optional `store_id` request input into a Store guaranteed to
     * belong to the given organization — never trusting the id alone. `null`
     * means "all stores belonging to the organization."
     */
    public function resolveStore(Organization $organization, int|string|null $storeId): ?Store
    {
        if ($storeId === null || $storeId === '') {
            return null;
        }

        return Store::query()
            ->where('organization_id', $organization->getKey())
            ->whereKey($storeId)
            ->firstOrFail();
    }
}
