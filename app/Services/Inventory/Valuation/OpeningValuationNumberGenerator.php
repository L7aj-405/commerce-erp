<?php

namespace App\Services\Inventory\Valuation;

use App\Models\Organization;
use App\Support\LockedRow;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PUR-06: opening-valuation numbers `VO-000001`, one gap-free sequence per organisation. Live only (no Test Mode
 * branch). Sequences come last in the canonical lock order.
 */
class OpeningValuationNumberGenerator
{
    public function next(Organization $organization): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Opening-valuation numbers may only be allocated inside a database transaction.');
        }

        LockedRow::claim('inventory_opening_valuation_sequences', ['organization_id' => $organization->getKey()], ['next_number' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $number = (int) DB::table('inventory_opening_valuation_sequences')->where('organization_id', $organization->getKey())->lockForUpdate()->value('next_number');
        DB::table('inventory_opening_valuation_sequences')->where('organization_id', $organization->getKey())->update(['next_number' => $number + 1, 'updated_at' => now()]);

        return 'VO-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
