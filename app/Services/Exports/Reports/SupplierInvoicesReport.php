<?php

namespace App\Services\Exports\Reports;

use App\Enums\SupplierInvoiceStatus;
use App\Models\Organization;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;

/**
 * PUR-08 T03: the supplier invoice register with what was paid in cash, credited and remains, summed over each invoice's
 * obligations in one query (same rules as FinanceObligationCalculator). Only approved invoices are totalled.
 */
class SupplierInvoicesReport extends SupplierReport
{
    private const STATUS_LABELS = ['draft' => 'Brouillon', 'approved' => 'Approuvée', 'void' => 'Annulée'];

    public function key(): string
    {
        return 'supplier_invoices';
    }

    public function label(): string
    {
        return 'Registre des factures fournisseurs';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('number', 'N° interne', width: 14, simple: true),
            new ExportColumn('supplier_number', 'N° fournisseur', width: 16, simple: true),
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('store', 'Magasin', ExportColumn::WRAP, 16, full: false, groupable: true),
            new ExportColumn('status', 'Statut', width: 12, simple: true, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
            new ExportColumn('rate', 'Taux de change', width: 12, full: false),
            new ExportColumn('ht', 'HT', ExportColumn::MONEY, 13, summable: true),
            new ExportColumn('tva', 'TVA', ExportColumn::MONEY, 12, summable: true),
            new ExportColumn('ttc', 'TTC', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('approved_on', 'Approuvée le', ExportColumn::DATE, 12),
            new ExportColumn('paid', 'Payé', ExportColumn::MONEY, 13, simple: true, summable: true),
            new ExportColumn('credited', 'Avoirs imputés', ExportColumn::MONEY, 13, summable: true),
            new ExportColumn('remaining', 'Reste', ExportColumn::MONEY, 14, simple: true, summable: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [
            ...$this->rangeFilters($organization, $input),
            $this->selectFilter('status', 'Statut', $this->choice($input, 'status', array_keys(self::STATUS_LABELS)), self::STATUS_LABELS),
            $this->visibleStoreFilter($user, $organization, $input),
            $this->supplierFilter($organization, $input),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        [$from, $to] = $this->range($organization, $input);
        $status = $this->choice($input, 'status', array_keys(self::STATUS_LABELS));
        $storeIds = $this->storeIds($user, $organization, $input);
        $supplierId = $this->supplierId($organization, $input);
        $orgId = (int) $organization->getKey();

        $query = SupplierInvoice::query()->withoutGlobalScopes()->where('organization_id', $orgId)
            ->when($storeIds !== null, fn (Builder $query) => $query->whereIn('store_id', $storeIds))
            ->when($supplierId !== null, fn (Builder $query) => $query->where('supplier_id', $supplierId))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to);
        $this->within((clone $query)->count(), $limit);
        $invoices = $query->with(['supplier:id,name', 'store:id,name'])->orderBy('invoice_date')->orderBy('id')->get();
        $amounts = $this->settlement($orgId, $invoices->modelKeys());

        $records = $invoices->map(function (SupplierInvoice $invoice) use ($organization, $amounts) {
            $sum = $amounts[$invoice->getKey()] ?? ['paid' => '0.0000', 'credited' => '0.0000', 'remaining' => '0.0000'];

            return ['currency' => $invoice->currency_code, 'cells' => [
                'number' => $invoice->internal_number,
                'supplier_number' => $invoice->invoice_number,
                'date' => $invoice->invoice_date->toDateString(),
                'supplier' => $invoice->supplier_name_snapshot ?: $invoice->supplier?->name,
                'store' => $invoice->store?->name,
                'status' => self::STATUS_LABELS[$invoice->status->value],
                'currency' => $invoice->currency_code,
                'rate' => $invoice->exchange_rate === null ? null : (string) $invoice->exchange_rate,
                'ht' => (string) $invoice->subtotal_ht,
                'tva' => (string) $invoice->total_tva,
                'ttc' => (string) $invoice->total_ttc,
                'approved_on' => $this->businessDay($organization, $invoice->getRawOriginal('approved_at')),
                'paid' => $sum['paid'],
                'credited' => $sum['credited'],
                'remaining' => $sum['remaining'],
            ], 'counted' => $invoice->status === SupplierInvoiceStatus::Approved];
        })->all();

        $facts = [['Période', $from.' → '.$to], ['Statut', $status === null ? 'Tous' : self::STATUS_LABELS[$status]]];

        return new ExportDataset($records, $facts, 'factures-fournisseurs-'.$from.'-'.$to,
            notes: ['Seules les factures approuvées sont additionnées. Payé et reste à la date de l’export.']);
    }

    /**
     * @param  list<int>  $invoiceIds
     * @return array<int, array{paid: string, credited: string, remaining: string}>
     */
    private function settlement(int $orgId, array $invoiceIds): array
    {
        $totals = [];
        foreach (array_chunk($invoiceIds, 1000) as $chunk) {
            $obligations = ObligationAmounts::query($orgId)
                ->join('supplier_invoice_installments as i', fn ($join) => $join->on('i.id', '=', 'finance_obligations.supplier_invoice_installment_id')
                    ->on('i.organization_id', '=', 'finance_obligations.organization_id'))
                ->whereIn('i.supplier_invoice_id', $chunk)->addSelect('i.supplier_invoice_id')->get();
            foreach ($obligations as $obligation) {
                $amounts = ObligationAmounts::of($obligation);
                $id = (int) $obligation->supplier_invoice_id;
                $totals[$id] ??= ['paid' => '0.0000', 'credited' => '0.0000', 'remaining' => '0.0000'];
                foreach (['paid', 'credited', 'remaining'] as $field) {
                    $totals[$id][$field] = Decimal::add($totals[$id][$field], $amounts[$field]);
                }
            }
        }

        return $totals;
    }
}
