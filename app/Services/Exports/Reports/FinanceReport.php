<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;

/** Finance registers: reading the dashboard is not enough, downloading needs finance.export too. */
abstract class FinanceReport extends BaseReport
{
    public function allows(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'finance.view') && $user->hasPermission($organization, 'finance.export');
    }
}
