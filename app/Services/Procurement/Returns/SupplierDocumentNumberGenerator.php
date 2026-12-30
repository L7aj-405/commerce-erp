<?php

namespace App\Services\Procurement\Returns;

use App\Models\Organization;
use App\Support\LockedRow;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PUR-07: gap-free numbers per organisation for supplier returns (`RF-000001`) and supplier credit notes
 * (`AVF-000001`). Live only. Sequences come last in the canonical lock order.
 */
class SupplierDocumentNumberGenerator
{
    private const SEQUENCES = ['RF' => 'supplier_return_sequences', 'AVF' => 'supplier_credit_note_sequences'];

    public function nextReturn(Organization $organization): string
    {
        return $this->next($organization, 'RF');
    }

    public function nextCreditNote(Organization $organization): string
    {
        return $this->next($organization, 'AVF');
    }

    private function next(Organization $organization, string $prefix): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Supplier document numbers may only be allocated inside a database transaction.');
        }
        $table = self::SEQUENCES[$prefix];
        LockedRow::claim($table, ['organization_id' => $organization->getKey()], ['next_number' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $number = (int) DB::table($table)->where('organization_id', $organization->getKey())->lockForUpdate()->value('next_number');
        DB::table($table)->where('organization_id', $organization->getKey())->update(['next_number' => $number + 1, 'updated_at' => now()]);

        return $prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
