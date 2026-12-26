<?php

namespace App\Services\Finance;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Enums\SupplierCreditNoteStatus;
use App\Models\Organization;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PUR-08 T02 (P8-6): supplier aging as of a date, per supplier and currency (currencies are never summed).
 *
 * Open remaining of an obligation at D = planned − cash allocations effective at D − credit allocations effective at D,
 * for obligations that existed at D and were not cancelled at D. Documents are dated as on the supplier statement: an
 * invoice installment by its invoice date, a manual obligation by its creation day, a credit note by its credit-note date;
 * cancellations, voids and reversals by the business day they happened (half-open UTC bound: before the next local day). A cash allocation is effective at D when its payment was
 * dated ≤ D, the allocation took effect ≤ D (COALESCE(effective_date, payment_date)) and the payment was not reversed at D.
 * A credit allocation is effective when allocated ≤ D and not reversed at D. Buckets by days past due at D. Unallocated
 * advances and credits at D are listed apart; nothing is netted silently.
 * F-3: for D = today the open remaining equals FinanceObligationCalculator::values() remaining (instruments aside).
 */
class SupplierAgingReport
{
    public const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];

    /**
     * @param  ?list<int>  $storeIds  stores the viewer may see (null = all)
     * @return array{as_of:string, rows:list<array<string,mixed>>, totals:array<string,array<string,string>>}
     */
    public function build(Organization $organization, string $asOf, ?int $supplierId = null, ?array $storeIds = null): array
    {
        $orgId = (int) $organization->getKey();
        // Everything that happened up to the end of D in the organization's time zone: strictly before the next local day.
        $endUtc = BusinessTime::localToUtc($organization, CarbonImmutable::parse($asOf)->addDay()->toDateString())
            ->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $stores = fn ($query, string $column) => $storeIds === null ? $query : $query->whereIn($column, $storeIds === [] ? [0] : $storeIds);

        $obligations = $stores(DB::table('finance_obligations as o')
            ->leftJoin('supplier_invoice_installments as i', fn ($join) => $join->on('i.id', '=', 'o.supplier_invoice_installment_id')->on('i.organization_id', '=', 'o.organization_id'))
            ->leftJoin('supplier_invoices as v', fn ($join) => $join->on('v.id', '=', 'i.supplier_invoice_id')->on('v.organization_id', '=', 'i.organization_id'))
            ->where('o.organization_id', $orgId)->whereNotNull('o.supplier_id')
            ->when($supplierId !== null, fn ($query) => $query->where('o.supplier_id', $supplierId))
            ->where(fn ($query) => $query->where(fn ($manual) => $manual->whereNull('o.supplier_invoice_installment_id')->where('o.created_at', '<', $endUtc))
                ->orWhere(fn ($invoice) => $invoice->whereNotNull('o.supplier_invoice_installment_id')->whereDate('v.invoice_date', '<=', $asOf)))
            ->where(fn ($query) => $query->whereNull('o.cancelled_at')->orWhere('o.cancelled_at', '>=', $endUtc)), 'o.store_id')
            ->get(['o.id', 'o.supplier_id', 'o.currency_code', 'o.due_date', 'o.planned_amount']);
        $ids = $obligations->pluck('id')->all();
        $cash = $ids === [] ? collect() : DB::table('finance_outgoing_payment_allocations as a')
            ->join('finance_outgoing_payments as p', fn ($join) => $join->on('p.id', '=', 'a.outgoing_payment_id')->on('p.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $orgId)->whereIn('a.obligation_id', $ids)
            ->whereDate('p.payment_date', '<=', $asOf)->whereRaw('DATE(COALESCE(a.effective_date, p.payment_date)) <= ?', [$asOf])
            ->where(fn ($query) => $query->where('p.status', FinanceOutgoingPaymentStatus::Posted->value)->orWhere('p.reversed_at', '>=', $endUtc))
            ->groupBy('a.obligation_id')->selectRaw('a.obligation_id, SUM(a.amount) as total')->pluck('total', 'obligation_id');
        $credit = $ids === [] ? collect() : DB::table('supplier_credit_allocations')->where('organization_id', $orgId)->whereIn('obligation_id', $ids)
            ->whereDate('allocated_on', '<=', $asOf)->where(fn ($query) => $query->whereNull('reversed_at')->orWhere('reversed_at', '>=', $endUtc))
            ->groupBy('obligation_id')->selectRaw('obligation_id, SUM(amount) as total')->pluck('total', 'obligation_id');

        $date = CarbonImmutable::parse($asOf);
        $rows = [];
        foreach ($obligations as $obligation) {
            $remaining = Decimal::subtract(Decimal::subtract(Decimal::normalize((string) $obligation->planned_amount),
                Decimal::normalize((string) ($cash[$obligation->id] ?? '0'))), Decimal::normalize((string) ($credit[$obligation->id] ?? '0')));
            if (Decimal::compare($remaining, '0') <= 0) {
                continue;
            }
            $late = (int) CarbonImmutable::parse(substr((string) $obligation->due_date, 0, 10))->diffInDays($date, false);
            $bucket = match (true) {
                $late <= 0 => 'current', $late <= 30 => 'd1_30', $late <= 60 => 'd31_60', $late <= 90 => 'd61_90', default => 'd90_plus',
            };
            $key = $obligation->supplier_id.'|'.strtoupper((string) $obligation->currency_code);
            $rows[$key] ??= $this->emptyRow((int) $obligation->supplier_id, strtoupper((string) $obligation->currency_code));
            $rows[$key]['buckets'][$bucket] = Decimal::add($rows[$key]['buckets'][$bucket], $remaining);
            $rows[$key]['open'] = Decimal::add($rows[$key]['open'], $remaining);
            $rows[$key]['obligations']++;
        }

        // Unallocated advances at D (posted at D, minus allocations effective at D).
        $advances = $stores(DB::table('finance_outgoing_payments as p')->where('p.organization_id', $orgId)->where('p.is_advance', true)
            ->when($supplierId !== null, fn ($query) => $query->where('p.supplier_id', $supplierId))->whereDate('p.payment_date', '<=', $asOf)
            ->where(fn ($query) => $query->where('p.status', FinanceOutgoingPaymentStatus::Posted->value)->orWhere('p.reversed_at', '>=', $endUtc)), 'p.store_id')
            ->get(['p.id', 'p.supplier_id', 'p.currency_code', 'p.amount']);
        $advanceUsed = $advances->isEmpty() ? collect() : DB::table('finance_outgoing_payment_allocations as a')
            ->join('finance_outgoing_payments as p', fn ($join) => $join->on('p.id', '=', 'a.outgoing_payment_id')->on('p.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $orgId)->whereIn('a.outgoing_payment_id', $advances->pluck('id'))
            ->whereRaw('DATE(COALESCE(a.effective_date, p.payment_date)) <= ?', [$asOf])
            ->groupBy('a.outgoing_payment_id')->selectRaw('a.outgoing_payment_id, SUM(a.amount) as total')->pluck('total', 'outgoing_payment_id');
        foreach ($advances as $advance) {
            $left = Decimal::subtract(Decimal::normalize((string) $advance->amount), Decimal::normalize((string) ($advanceUsed[$advance->id] ?? '0')));
            if (Decimal::compare($left, '0') > 0) {
                $key = $advance->supplier_id.'|'.strtoupper((string) $advance->currency_code);
                $rows[$key] ??= $this->emptyRow((int) $advance->supplier_id, strtoupper((string) $advance->currency_code));
                $rows[$key]['advances'] = Decimal::add($rows[$key]['advances'], $left);
            }
        }

        // Unallocated supplier credits at D (approved at D and not voided at D, minus allocations effective at D).
        $notes = $stores(DB::table('supplier_credit_notes')->where('organization_id', $orgId)
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->whereIn('status', [SupplierCreditNoteStatus::Approved->value, SupplierCreditNoteStatus::Void->value])
            ->whereNotNull('approved_at')->whereDate('credit_note_date', '<=', $asOf)
            ->where(fn ($query) => $query->whereNull('voided_at')->orWhere('voided_at', '>=', $endUtc)), 'store_id')
            ->get(['id', 'supplier_id', 'currency_code', 'total_ttc']);
        $noteUsed = $notes->isEmpty() ? collect() : DB::table('supplier_credit_allocations')->where('organization_id', $orgId)->whereIn('supplier_credit_note_id', $notes->pluck('id'))
            ->whereDate('allocated_on', '<=', $asOf)->where(fn ($query) => $query->whereNull('reversed_at')->orWhere('reversed_at', '>=', $endUtc))
            ->groupBy('supplier_credit_note_id')->selectRaw('supplier_credit_note_id, SUM(amount) as total')->pluck('total', 'supplier_credit_note_id');
        foreach ($notes as $note) {
            $left = Decimal::subtract(Decimal::normalize((string) $note->total_ttc), Decimal::normalize((string) ($noteUsed[$note->id] ?? '0')));
            if (Decimal::compare($left, '0') > 0) {
                $key = $note->supplier_id.'|'.strtoupper((string) $note->currency_code);
                $rows[$key] ??= $this->emptyRow((int) $note->supplier_id, strtoupper((string) $note->currency_code));
                $rows[$key]['credits'] = Decimal::add($rows[$key]['credits'], $left);
            }
        }

        $names = DB::table('suppliers')->where('organization_id', $orgId)->whereIn('id', collect($rows)->pluck('supplier_id')->unique()->values())->pluck('name', 'id');
        $totals = [];
        foreach ($rows as &$row) {
            $row['supplier_name'] = (string) ($names[$row['supplier_id']] ?? '');
            $row['net'] = Decimal::subtract(Decimal::subtract($row['open'], $row['advances']), $row['credits']);
            $currency = $row['currency_code'];
            $totals[$currency] ??= array_fill_keys([...self::BUCKETS, 'open', 'advances', 'credits', 'net'], '0.0000');
            foreach (self::BUCKETS as $bucket) {
                $totals[$currency][$bucket] = Decimal::add($totals[$currency][$bucket], $row['buckets'][$bucket]);
            }
            foreach (['open', 'advances', 'credits', 'net'] as $field) {
                $totals[$currency][$field] = Decimal::add($totals[$currency][$field], $row[$field]);
            }
        }
        unset($row);
        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => [$a['currency_code'], mb_strtolower($a['supplier_name'])] <=> [$b['currency_code'], mb_strtolower($b['supplier_name'])]);

        return ['as_of' => $asOf, 'rows' => $rows, 'totals' => $totals];
    }

    private function emptyRow(int $supplierId, string $currency): array
    {
        return ['supplier_id' => $supplierId, 'supplier_name' => '', 'currency_code' => $currency, 'obligations' => 0,
            'buckets' => array_fill_keys(self::BUCKETS, '0.0000'), 'open' => '0.0000', 'advances' => '0.0000', 'credits' => '0.0000', 'net' => '0.0000'];
    }
}
