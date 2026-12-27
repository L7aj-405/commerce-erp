<?php

namespace App\Services\Exports\Reports;

use App\Enums\SupplierCreditNoteStatus;
use App\Models\Organization;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PUR-08 P8-7: the documents of the purchase journal and the purchase VAT. An approved supplier invoice is positive on its
 * invoice date, an approved credit note negative on its date. A void is a separate reversal entry on its void date
 * (business day); the original entry is never removed, so a past period does not change.
 */
abstract class PurchaseDocumentsReport extends SupplierReport
{
    protected const TYPES = [
        'invoice' => 'Facture', 'credit_note' => 'Avoir',
        'invoice_void' => 'Annulation facture', 'credit_note_void' => 'Annulation avoir',
    ];

    /**
     * @param  ?list<int>  $storeIds
     * @return list<array{kind: string, date: string, sign: int, source: string, id: int, row: object}> sorted by date
     */
    protected function documents(Organization $organization, string $from, string $to, ?array $storeIds, ?int $supplierId, int $limit): array
    {
        $orgId = (int) $organization->getKey();
        $start = BusinessTime::localToUtc($organization, $from);
        $end = BusinessTime::localToUtc($organization, CarbonImmutable::parse($to)->addDay()->toDateString());
        $scope = fn (Builder $query, string $dateColumn) => $query
            ->whereNotNull('d.approved_at')
            ->when($storeIds !== null, fn (Builder $query) => $query->whereIn('d.store_id', $storeIds === [] ? [0] : $storeIds))
            ->when($supplierId !== null, fn (Builder $query) => $query->where('d.supplier_id', $supplierId))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereDate($dateColumn, '>=', $from)->whereDate($dateColumn, '<=', $to))
                ->orWhere(fn (Builder $query) => $query->where('d.voided_at', '>=', $start)->where('d.voided_at', '<', $end)));
        $join = fn (Builder $query) => $query->join('suppliers as s', fn ($join) => $join->on('s.id', '=', 'd.supplier_id')->on('s.organization_id', '=', 'd.organization_id'));

        $invoices = $scope($join(DB::table('supplier_invoices as d')->where('d.organization_id', $orgId)), 'd.invoice_date');
        $notes = $scope($join(DB::table('supplier_credit_notes as d')->where('d.organization_id', $orgId)), 'd.credit_note_date')
            ->whereIn('d.status', [SupplierCreditNoteStatus::Approved->value, SupplierCreditNoteStatus::Void->value]);
        $this->within((clone $invoices)->count() + (clone $notes)->count(), $limit);

        $columns = ['d.id', 'd.internal_number', 'd.currency_code', 'd.exchange_rate', 'd.subtotal_ht', 'd.total_tva', 'd.total_ttc', 'd.voided_at', 's.name as supplier_name', 's.ice as supplier_ice'];
        $sources = [
            'invoice' => [1, $invoices->get([...$columns, 'd.invoice_number as supplier_number', 'd.invoice_date as document_date', 'd.supplier_name_snapshot', 'd.supplier_ice_snapshot'])],
            'credit_note' => [-1, $notes->get([...$columns, 'd.credit_note_number as supplier_number', 'd.credit_note_date as document_date'])],
        ];

        $entries = [];
        foreach ($sources as $source => [$sign, $rows]) {
            foreach ($rows as $row) {
                $date = substr((string) $row->document_date, 0, 10);
                if ($date >= $from && $date <= $to) {
                    $entries[] = ['kind' => $source, 'date' => $date, 'sign' => $sign, 'source' => $source, 'id' => (int) $row->id, 'row' => $row];
                }
                $void = $this->businessDay($organization, $row->voided_at);
                if ($void !== null && $void >= $from && $void <= $to) {
                    $entries[] = ['kind' => $source.'_void', 'date' => $void, 'sign' => -$sign, 'source' => $source, 'id' => (int) $row->id, 'row' => $row];
                }
            }
        }
        $this->within(count($entries), $limit);
        $order = array_flip(array_keys(self::TYPES));
        usort($entries, fn (array $a, array $b) => [$a['date'], $order[$a['kind']], $a['id']] <=> [$b['date'], $order[$b['kind']], $b['id']]);

        return $entries;
    }

    protected function signed(int $sign, mixed $amount): string
    {
        $amount = Decimal::normalize((string) $amount);

        return $sign > 0 ? $amount : Decimal::subtract('0', $amount);
    }
}
