<?php

namespace App\Services\Procurement;

use App\Models\Organization;
use App\Support\LockedRow;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PUR-03: purchase-request numbers `DA-000001` (demande d'achat), one gap-free sequence per organisation. Purchase requests
 * are Production-only, so there is no Test Mode branch. Sequences come last in the canonical lock order.
 */
class PurchaseRequestNumberGenerator
{
    public function next(Organization $organization): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Purchase-request numbers may only be allocated inside a database transaction.');
        }

        LockedRow::claim('purchase_request_sequences', ['organization_id' => $organization->getKey()], ['next_number' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $number = (int) DB::table('purchase_request_sequences')->where('organization_id', $organization->getKey())->lockForUpdate()->value('next_number');
        DB::table('purchase_request_sequences')->where('organization_id', $organization->getKey())->update(['next_number' => $number + 1, 'updated_at' => now()]);

        return 'DA-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
