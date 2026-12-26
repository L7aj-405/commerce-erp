<?php

namespace App\Services\Finance;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Enums\FinancePaymentMethod;
use App\Enums\SupplierCreditNoteStatus;
use App\Models\Organization;
use App\Models\Supplier;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PUR-08 T02 (P8-5): supplier statement for one currency and period. A positive balance is owed to the supplier, a
 * negative one is prepaid / credit to receive. Every movement is dated by its own document date; a later reversal is a
 * movement of its own date (history is never rewritten):
 *   + approved supplier invoice (invoice date), − its void (void date);
 *   + manual supplier obligation (creation date), − its cancellation;
 *   − approved credit note (credit-note date), + its void;
 *   − posted outgoing payment incl. advances (payment date), + its reversal (reversal date).
 * Credit allocations and advance allocations only settle documents already on the statement: they are not movements.
 */
class SupplierStatementService
{
    /**
     * @param  ?list<int>  $storeIds  stores the viewer may see (null = all)
     * @return array{supplier: array{id:int,name:string}, currency:string, from:string, to:string, opening:string, closing:string, debit:string, credit:string, rows: list<array<string,mixed>>}
     */
    public function build(Organization $organization, Supplier $supplier, string $currency, string $from, string $to, ?array $storeIds = null): array
    {
        $movements = $this->movements($organization, (int) $supplier->getKey(), strtoupper($currency), $to, $storeIds);
        $opening = '0.0000';
        $rows = [];
        $debit = $credit = '0.0000';
        foreach ($movements as $movement) {
            $signed = Decimal::subtract($movement['debit'], $movement['credit']);
            if ($movement['date'] < $from) {
                $opening = Decimal::add($opening, $signed);

                continue;
            }
            $rows[] = $movement;
            $debit = Decimal::add($debit, $movement['debit']);
            $credit = Decimal::add($credit, $movement['credit']);
        }
        $balance = $opening;
        foreach ($rows as &$row) {
            $balance = Decimal::add($balance, Decimal::subtract($row['debit'], $row['credit']));
            $row['balance'] = $balance;
        }
        unset($row);

        return [
            'supplier' => ['id' => (int) $supplier->getKey(), 'name' => (string) $supplier->name],
            'currency' => strtoupper($currency), 'from' => $from, 'to' => $to,
            'opening' => $opening, 'closing' => $balance, 'debit' => $debit, 'credit' => $credit, 'rows' => $rows,
        ];
    }

    /**
     * Every movement up to $to (inclusive), sorted by date, then kind, then id.
     *
     * @return list<array{date:string, kind:string, number:?string, label:string, debit:string, credit:string, url:?string}>
     */
    public function movements(Organization $organization, int $supplierId, string $currency, string $to, ?array $storeIds = null): array
    {
        $orgId = (int) $organization->getKey();
        // Timestamps (void, cancellation, reversal, creation) become the organisation's business day.
        $day = fn ($instant) => $instant === null ? null : BusinessTime::toLocal($organization, CarbonImmutable::parse((string) $instant, config('app.timezone')))->toDateString();
        $stores = fn ($query, string $column) => $storeIds === null ? $query : $query->whereIn($column, $storeIds === [] ? [0] : $storeIds);
        $out = [];

        $invoices = $stores(DB::table('supplier_invoices')->where('organization_id', $orgId)->where('supplier_id', $supplierId)
            ->where('currency_code', $currency)->whereNotNull('approved_at'), 'store_id')
            ->get(['id', 'internal_number', 'invoice_number', 'invoice_date', 'total_ttc', 'voided_at']);
        foreach ($invoices as $invoice) {
            $date = substr((string) $invoice->invoice_date, 0, 10);
            if ($date <= $to) {
                $out[] = $this->row($date, 'invoice', $invoice->internal_number, "Facture {$invoice->invoice_number}", (string) $invoice->total_ttc, '0', "/finance/factures-fournisseurs/{$invoice->id}", (int) $invoice->id);
            }
            $void = $day($invoice->voided_at);
            if ($void !== null && $void <= $to) {
                $out[] = $this->row($void, 'invoice_void', $invoice->internal_number, "Annulation de la facture {$invoice->invoice_number}", '0', (string) $invoice->total_ttc, "/finance/factures-fournisseurs/{$invoice->id}", (int) $invoice->id);
            }
        }

        $manual = $stores(DB::table('finance_obligations')->where('organization_id', $orgId)->where('supplier_id', $supplierId)
            ->where('currency_code', $currency)->whereNull('supplier_invoice_installment_id'), 'store_id')
            ->get(['id', 'obligation_number', 'label', 'planned_amount', 'created_at', 'cancelled_at']);
        foreach ($manual as $obligation) {
            $date = $day($obligation->created_at);
            if ($date <= $to) {
                $out[] = $this->row($date, 'obligation', $obligation->obligation_number, (string) $obligation->label, (string) $obligation->planned_amount, '0', null, (int) $obligation->id);
            }
            $cancel = $day($obligation->cancelled_at);
            if ($cancel !== null && $cancel <= $to) {
                $out[] = $this->row($cancel, 'obligation_cancel', $obligation->obligation_number, "Annulation : {$obligation->label}", '0', (string) $obligation->planned_amount, null, (int) $obligation->id);
            }
        }

        $notes = $stores(DB::table('supplier_credit_notes')->where('organization_id', $orgId)->where('supplier_id', $supplierId)
            ->where('currency_code', $currency)->whereNotNull('approved_at')
            ->whereIn('status', [SupplierCreditNoteStatus::Approved->value, SupplierCreditNoteStatus::Void->value]), 'store_id')
            ->get(['id', 'internal_number', 'credit_note_number', 'credit_note_date', 'total_ttc', 'voided_at']);
        foreach ($notes as $note) {
            $date = substr((string) $note->credit_note_date, 0, 10);
            if ($date <= $to) {
                $out[] = $this->row($date, 'credit_note', $note->internal_number, "Avoir {$note->credit_note_number}", '0', (string) $note->total_ttc, "/finance/supplier-credit-notes/{$note->id}", (int) $note->id);
            }
            $void = $day($note->voided_at);
            if ($void !== null && $void <= $to) {
                $out[] = $this->row($void, 'credit_note_void', $note->internal_number, "Annulation de l’avoir {$note->credit_note_number}", (string) $note->total_ttc, '0', "/finance/supplier-credit-notes/{$note->id}", (int) $note->id);
            }
        }

        $payments = $stores(DB::table('finance_outgoing_payments')->where('organization_id', $orgId)->where('supplier_id', $supplierId)
            ->where('currency_code', $currency)
            ->whereIn('status', [FinanceOutgoingPaymentStatus::Posted->value, FinanceOutgoingPaymentStatus::Reversed->value]), 'store_id')
            ->get(['id', 'payment_number', 'payment_method', 'payment_date', 'amount', 'is_advance', 'reversed_at']);
        foreach ($payments as $payment) {
            $date = substr((string) $payment->payment_date, 0, 10);
            $method = FinancePaymentMethod::tryFrom((string) $payment->payment_method)?->label() ?? (string) $payment->payment_method;
            $label = ((bool) $payment->is_advance ? 'Avance' : 'Règlement')." ({$method})";
            if ($date <= $to) {
                $out[] = $this->row($date, (bool) $payment->is_advance ? 'advance' : 'payment', $payment->payment_number, $label, '0', (string) $payment->amount, null, (int) $payment->id);
            }
            $reversed = $day($payment->reversed_at);
            if ($reversed !== null && $reversed <= $to) {
                $out[] = $this->row($reversed, 'payment_reversal', $payment->payment_number, "Annulation : {$label}", (string) $payment->amount, '0', null, (int) $payment->id);
            }
        }

        $order = ['invoice' => 1, 'obligation' => 2, 'credit_note' => 3, 'advance' => 4, 'payment' => 5, 'invoice_void' => 6, 'obligation_cancel' => 7, 'credit_note_void' => 8, 'payment_reversal' => 9];
        usort($out, fn (array $a, array $b) => [$a['date'], $order[$a['kind']], $a['id']] <=> [$b['date'], $order[$b['kind']], $b['id']]);

        return $out;
    }

    private function row(string $date, string $kind, ?string $number, string $label, string $debit, string $credit, ?string $url, int $id): array
    {
        return ['date' => $date, 'kind' => $kind, 'id' => $id, 'number' => $number, 'label' => $label,
            'debit' => Decimal::normalize($debit), 'credit' => Decimal::normalize($credit), 'url' => $url];
    }
}
