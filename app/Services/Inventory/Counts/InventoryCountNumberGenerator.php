<?php

namespace App\Services\Inventory\Counts;

use App\Models\Organization;
use App\Support\LockedRow;
use Illuminate\Support\Facades\DB;
use LogicException;

/** INV-01: count session numbers `INV-2027-0001`, one gap-free sequence per organisation and year. Lock level 14 (last). */
class InventoryCountNumberGenerator
{
    public function next(Organization $organization, int $year): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Inventory count numbers may only be allocated inside a database transaction.');
        }
        $identity = ['organization_id' => $organization->getKey(), 'year' => $year];
        LockedRow::claim('inventory_count_sequences', $identity, ['next_number' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $number = (int) DB::table('inventory_count_sequences')->where($identity)->lockForUpdate()->value('next_number');
        DB::table('inventory_count_sequences')->where($identity)->update(['next_number' => $number + 1, 'updated_at' => now()]);

        return sprintf('INV-%d-%s', $year, str_pad((string) $number, 4, '0', STR_PAD_LEFT));
    }
}
