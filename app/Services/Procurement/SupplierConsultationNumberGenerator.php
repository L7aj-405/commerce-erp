<?php

namespace App\Services\Procurement;

use App\Models\Organization;
use App\Support\LockedRow;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PUR-04: supplier-consultation numbers `CF-000001` (consultation fournisseur), one gap-free sequence per organisation.
 * Consultations are Production-only, so there is no Test Mode branch. Sequences come last in the canonical lock order.
 */
class SupplierConsultationNumberGenerator
{
    public function next(Organization $organization): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Supplier-consultation numbers may only be allocated inside a database transaction.');
        }

        LockedRow::claim('supplier_consultation_sequences', ['organization_id' => $organization->getKey()], ['next_number' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $number = (int) DB::table('supplier_consultation_sequences')->where('organization_id', $organization->getKey())->lockForUpdate()->value('next_number');
        DB::table('supplier_consultation_sequences')->where('organization_id', $organization->getKey())->update(['next_number' => $number + 1, 'updated_at' => now()]);

        return 'CF-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
