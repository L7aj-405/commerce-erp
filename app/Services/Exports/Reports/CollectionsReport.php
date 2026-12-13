<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\FinanceCaEncaisseService;

/**
 * « CA encaissé »: one record per payment allocation of the month (FinanceCaEncaisseService), the sold articles as detail
 * lines so an amount is never repeated per article. The total is the service's own aggregate.
 */
class CollectionsReport extends FinanceReport
{
    public function __construct(private readonly FinanceCaEncaisseService $caEncaisse) {}

    public function key(): string
    {
        return 'collections';
    }

    public function label(): string
    {
        return 'CA encaissé';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('payment_date', 'Date de paiement', ExportColumn::DATE, 13, simple: true, groupable: true),
            new ExportColumn('payment_number', 'N° paiement', width: 16),
            new ExportColumn('reference', 'N° facture / commande', width: 21, simple: true),
            new ExportColumn('nature', 'Nature', width: 17, groupable: true),
            new ExportColumn('customer', 'Client', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('method', 'Mode de paiement', width: 17, simple: true, groupable: true),
            new ExportColumn('quantity', 'Qté', ExportColumn::QUANTITY, 7, line: true),
            new ExportColumn('designation', 'Désignation', ExportColumn::WRAP, 36, line: true),
            new ExportColumn('article_reference', 'Référence article', width: 16, full: false, line: true),
            new ExportColumn('sale_date', 'Date de vente', ExportColumn::DATE, 13, full: false, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, full: false),
            new ExportColumn('amount', 'Montant encaissé', ExportColumn::MONEY, 17, simple: true, summable: true),
            new ExportColumn('status', 'Statut paiement', width: 20),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        return [$this->monthFilter($organization, $input), $this->storeFilter($organization, $input)];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $period = $this->period($organization, $input);
        $store = $this->store($organization, $input);

        $records = [];
        foreach ($this->caEncaisse->cursor($organization, $period, $store) as $row) {
            $this->within(count($records) + 1, $limit);
            $lines = array_map(fn (array $line) => [
                'quantity' => $line['quantity'],
                'designation' => $line['designation'].($line['variant'] ? ' — '.$line['variant'] : ''),
                'article_reference' => $line['reference'],
            ], $row['lines']);
            $records[] = [
                'currency' => $row['currency_code'],
                'cells' => [
                    'payment_date' => substr($row['payment_date'], 0, 10),
                    'payment_number' => $row['payment_number'],
                    'reference' => $row['reference'],
                    'nature' => $row['nature_label'],
                    'customer' => $row['customer'],
                    'method' => $row['method_label'],
                    'sale_date' => substr($row['sale_date'], 0, 10),
                    'currency' => $row['currency_code'],
                    'amount' => $row['amount'],
                    'status' => $row['status_label'],
                ] + ($lines[0] ?? []),
                'lines' => array_slice($lines, 1),
            ];
        }
        usort($records, fn (array $a, array $b) => [$a['cells']['payment_date'], $a['cells']['payment_number']] <=> [$b['cells']['payment_date'], $b['cells']['payment_number']]);

        return new ExportDataset(
            records: $records,
            facts: [['Période', $period->label()], ['Magasin', $store?->name ?? 'Tous les magasins']],
            fileStem: 'CA-encaisse-'.$period->month,
            totals: array_map(fn (string $total) => ['amount' => $total], $this->caEncaisse->totalsByCurrency($organization, $period, $store)),
        );
    }
}
