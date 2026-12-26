<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Database\Query\Builder;

/**
 * PUR-08 T03: the supplier payment schedule — obligations generated from supplier-invoice installments or supplier
 * installment plans, with cash paid, credit, cheques / drafts in progress and what remains (statuses as values()).
 */
class SupplierInstallmentPlansReport extends SupplierMoneyReport
{
    private const STATUS_LABELS = ['upcoming' => 'À venir', 'partial' => 'Partiellement payée', 'paid' => 'Payée', 'overdue' => 'En retard', 'cancelled' => 'Annulée'];

    private const COMMITTED_SQL = "COALESCE((SELECT SUM(fpi.amount) FROM finance_payment_instruments fpi WHERE fpi.organization_id = finance_obligations.organization_id AND fpi.obligation_id = finance_obligations.id AND fpi.state IN ('issued', 'presented')), 0)";

    public function key(): string
    {
        return 'supplier_installment_plans';
    }

    public function label(): string
    {
        return 'Échéanciers fournisseurs';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('number', 'N° échéance', width: 16, simple: true),
            new ExportColumn('invoice', 'Facture', width: 14, simple: true, groupable: true),
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('due_date', 'Échéance', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('planned', 'Prévu', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('paid', 'Payé', ExportColumn::MONEY, 13, summable: true),
            new ExportColumn('credited', 'Avoirs imputés', ExportColumn::MONEY, 13, summable: true),
            new ExportColumn('committed', 'Engagé chèques / traites', ExportColumn::MONEY, 14, summable: true),
            new ExportColumn('remaining', 'Reste', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('status', 'Statut', width: 16, simple: true, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($input);

        return [
            $this->inputFilter('from', 'Échéance du (AAAA-MM-JJ)', $filters['from']),
            $this->inputFilter('to', 'Échéance au (AAAA-MM-JJ)', $filters['to']),
            $this->selectFilter('status', 'Statut', $filters['status'], self::STATUS_LABELS),
            $this->visibleStoreFilter($user, $organization, $input),
            $this->supplierFilter($organization, $input),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($input);
        $storeIds = $this->storeIds($user, $organization, $input);
        $supplierId = $this->supplierId($organization, $input);
        $today = BusinessTime::today($organization);

        $rows = ObligationAmounts::query((int) $organization->getKey())
            ->leftJoin('supplier_invoice_installments as i', fn ($join) => $join->on('i.id', '=', 'finance_obligations.supplier_invoice_installment_id')
                ->on('i.organization_id', '=', 'finance_obligations.organization_id'))
            ->leftJoin('supplier_invoices as v', fn ($join) => $join->on('v.id', '=', 'i.supplier_invoice_id')->on('v.organization_id', '=', 'i.organization_id'))
            ->leftJoin('suppliers as s', fn ($join) => $join->on('s.id', '=', 'finance_obligations.supplier_id')->on('s.organization_id', '=', 'finance_obligations.organization_id'))
            ->where(fn (Builder $query) => $query->whereNotNull('finance_obligations.supplier_invoice_installment_id')
                ->orWhereNotNull('finance_obligations.supplier_installment_plan_id'))
            ->when($storeIds !== null, fn (Builder $query) => $query->whereIn('finance_obligations.store_id', $storeIds === [] ? [0] : $storeIds))
            ->when($supplierId !== null, fn (Builder $query) => $query->where('finance_obligations.supplier_id', $supplierId))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->whereDate('finance_obligations.due_date', '>=', $from))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->whereDate('finance_obligations.due_date', '<=', $to))
            ->addSelect('finance_obligations.obligation_number', 'finance_obligations.due_date', 'finance_obligations.currency_code',
                'v.internal_number as invoice_number', 's.name as supplier_name')
            ->selectRaw(self::COMMITTED_SQL.' as committed_amount')
            ->orderBy('finance_obligations.due_date')->orderBy('finance_obligations.id')->cursor();

        $records = [];
        foreach ($rows as $row) {
            $amounts = ObligationAmounts::of($row);
            $due = substr((string) $row->due_date, 0, 10);
            $status = match (true) {
                $row->cancelled_at !== null => 'cancelled',
                Decimal::compare($amounts['remaining'], '0') === 0 => 'paid',
                $due < $today => 'overdue',
                Decimal::compare(Decimal::add($amounts['paid'], $amounts['credited']), '0') > 0 => 'partial',
                default => 'upcoming',
            };
            if ($filters['status'] !== null && $status !== $filters['status']) {
                continue;
            }
            $this->within(count($records) + 1, $limit);
            $currency = strtoupper((string) $row->currency_code);
            $records[] = ['currency' => $currency, 'cells' => [
                'number' => $row->obligation_number,
                'invoice' => $row->invoice_number,
                'supplier' => $row->supplier_name,
                'due_date' => $due,
                'planned' => $amounts['planned'],
                'paid' => $amounts['paid'],
                'credited' => $amounts['credited'],
                'committed' => Decimal::normalize((string) $row->committed_amount),
                'remaining' => $amounts['remaining'],
                'status' => self::STATUS_LABELS[$status],
                'currency' => $currency,
            ], 'counted' => $status !== 'cancelled'];
        }

        return new ExportDataset($records, [['Statut', $filters['status'] === null ? 'Tous' : self::STATUS_LABELS[$filters['status']]]],
            'echeanciers-fournisseurs-'.$today, notes: ['Les échéances annulées sont listées mais ne sont pas additionnées.']);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{from: ?string, to: ?string, status: ?string}
     */
    private function validated(array $input): array
    {
        $from = $this->date($input, 'from');
        $to = $this->date($input, 'to');
        if ($from !== null && $to !== null && $to < $from) {
            $this->invalid('to', 'La date de fin précède la date de début.');
        }

        return ['from' => $from, 'to' => $to, 'status' => $this->choice($input, 'status', array_keys(self::STATUS_LABELS))];
    }
}
