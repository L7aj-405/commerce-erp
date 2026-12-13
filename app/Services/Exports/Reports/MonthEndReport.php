<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Finance\FinanceAccessGuard;

/** Supplier obligations and outgoing money are month-end data: the same pair as the month-end Excel export. */
abstract class MonthEndReport extends BaseReport
{
    public function allows(User $user, Organization $organization): bool
    {
        return app(FinanceAccessGuard::class)->mayExportDisbursements($user, $organization);
    }
}
