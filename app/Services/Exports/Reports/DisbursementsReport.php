<?php

namespace App\Services\Exports\Reports;

use App\Enums\FinancePaymentMethod;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\FinanceDisbursementRegister;

/** « Décaissements »: posted outgoing payments of the month, the same rows as the accountant package. */
class DisbursementsReport extends MonthEndReport
{
    public function __construct(private readonly FinanceDisbursementRegister $register) {}

    public function key(): string
    {
        return 'disbursements';
    }

    public function label(): string
    {
        return 'Décaissements';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('number', 'Paiement', width: 18, simple: true),
            new ExportColumn('beneficiary', 'Bénéficiaire / fournisseur', ExportColumn::WRAP, 28, simple: true, groupable: true),
            new ExportColumn('method', 'Mode', width: 18, groupable: true),
            new ExportColumn('account', 'Compte financier', ExportColumn::WRAP, 22, groupable: true),
            new ExportColumn('amount', 'Montant', ExportColumn::MONEY, 16, simple: true, summable: true),
            new ExportColumn('settled', 'Charges / obligations réglées', ExportColumn::WRAP, 40),
            new ExportColumn('reference', 'Référence', width: 20),
            new ExportColumn('currency', 'Devise', width: 8, full: false),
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
        $payments = $this->register->posted($organization, $period, $store);
        $this->within($payments->count(), $limit);

        return new ExportDataset(
            records: $payments->map(fn (object $payment) => ['currency' => (string) $payment->currency_code, 'cells' => [
                'date' => substr((string) $payment->payment_date, 0, 10),
                'number' => $payment->payment_number,
                'beneficiary' => $payment->supplier ?: $payment->beneficiary_name ?: '—',
                'method' => FinancePaymentMethod::tryFrom((string) $payment->payment_method)?->label() ?? $payment->payment_method,
                'account' => $payment->account,
                'amount' => (string) $payment->amount,
                'settled' => $payment->settled,
                'reference' => $payment->reference,
                'currency' => (string) $payment->currency_code,
            ]])->values()->all(),
            facts: [['Période', $period->label()], ['Magasin', $store?->name ?? 'Tous les magasins']],
            fileStem: 'decaissements-'.$period->month,
            notes: ['Paiements sortants enregistrés dans le mois, à leur date de paiement. Les paiements inversés n’y figurent pas.'],
        );
    }
}
