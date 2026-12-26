<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Finance\FinanceAccessGuard;

/**
 * PUR-08 T03: reports that also show outgoing money (payments, advances, obligations). Both pairs are required: the
 * supplier-invoice view and the month-end disbursement export — never wider than either source.
 */
abstract class SupplierMoneyReport extends SupplierReport
{
    public function allows(User $user, Organization $organization): bool
    {
        return parent::allows($user, $organization) && app(FinanceAccessGuard::class)->mayExportDisbursements($user, $organization);
    }
}
