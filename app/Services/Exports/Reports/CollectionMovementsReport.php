<?php

namespace App\Services\Exports\Reports;

use App\Enums\PaymentMethod;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\FinanceCustomerMovementRegister;
use Illuminate\Support\Facades\DB;

/** Customer money in and out (FinanceCustomerMovementRegister), with the filters of the monthly analysis page. */
class CollectionMovementsReport extends FinanceReport
{
    private const TYPE_LABELS = ['collection' => 'Encaissement', 'advance' => 'Avance client', 'refund' => 'Remboursement'];

    private const DIRECTION_LABELS = ['in' => 'Entrées', 'out' => 'Sorties'];

    public function __construct(private readonly FinanceCustomerMovementRegister $register) {}

    public function key(): string
    {
        return 'collection_movements';
    }

    public function label(): string
    {
        return 'Mouvements d’encaissement';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('reference', 'Référence', width: 16, simple: true),
            new ExportColumn('type', 'Type', width: 16, simple: true, groupable: true),
            new ExportColumn('customer', 'Client', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('store', 'Magasin', ExportColumn::WRAP, 16, full: false, groupable: true),
            new ExportColumn('orders', 'Commandes', ExportColumn::WRAP, 18),
            new ExportColumn('invoices', 'Factures', ExportColumn::WRAP, 18),
            new ExportColumn('credit_notes', 'Avoirs', ExportColumn::WRAP, 16, full: false),
            new ExportColumn('method', 'Mode de paiement', width: 17, simple: true, groupable: true),
            new ExportColumn('account', 'Compte financier', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('incoming', 'Entrée', ExportColumn::MONEY, 15, simple: true, summable: true),
            new ExportColumn('outgoing', 'Sortie', ExportColumn::MONEY, 15, simple: true, summable: true),
            new ExportColumn('external_reference', 'Référence externe', width: 18, full: false),
            new ExportColumn('reason', 'Motif', ExportColumn::WRAP, 24, full: false),
            new ExportColumn('currency', 'Devise', width: 8, full: false),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($input);

        return [
            $this->monthFilter($organization, $input),
            $this->storeFilter($organization, $input),
            $this->selectFilter('financial_account_id', 'Compte financier', $filters['financial_account_id'], $this->accounts($organization)),
            $this->selectFilter('method', 'Mode de paiement', $filters['method'], $this->methods()),
            $this->selectFilter('direction', 'Sens', $filters['direction'], self::DIRECTION_LABELS),
            $this->selectFilter('type', 'Type', $filters['type'], self::TYPE_LABELS),
            $this->inputFilter('search', 'Recherche', $filters['search']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $period = $this->period($organization, $input);
        $store = $this->store($organization, $input);
        $filters = $this->validated($input);

        $records = [];
        foreach ($this->register->cursor($organization, $period, $store, $filters) as $row) {
            $this->within(count($records) + 1, $limit);
            $records[] = [
                'currency' => $row['currency_code'],
                'cells' => [
                    'date' => $row['date'],
                    'reference' => $row['reference'],
                    'type' => $row['type_label'],
                    'customer' => $row['customer'],
                    'store' => $row['store'],
                    'orders' => implode(', ', $row['order_numbers']),
                    'invoices' => implode(', ', $row['invoice_numbers']),
                    'credit_notes' => implode(', ', $row['credit_note_numbers']),
                    'method' => $row['method_label'],
                    'account' => $row['account'],
                    'incoming' => $row['incoming'],
                    'outgoing' => $row['outgoing'],
                    'external_reference' => $row['external_reference'],
                    'reason' => $row['reason'],
                    'currency' => $row['currency_code'],
                ],
            ];
        }

        $totals = $this->register->totals($organization, $period, $store, $filters);
        $authoritative = [];
        foreach ($totals['refunds_by_currency'] as $currency => $refunds) {
            $authoritative[$currency] = ['incoming' => $totals['gross_by_currency'][$currency] ?? '0.0000', 'outgoing' => $refunds];
        }

        $facts = [['Période', $period->label()], ['Magasin', $store?->name ?? 'Tous les magasins']];
        foreach ([
            ['Compte financier', $filters['financial_account_id'] === null ? null : ($this->accounts($organization)[$filters['financial_account_id']] ?? '—')],
            ['Mode de paiement', $filters['method'] === null ? null : $this->methods()[$filters['method']]],
            ['Sens', self::DIRECTION_LABELS[$filters['direction']] ?? null],
            ['Type', self::TYPE_LABELS[$filters['type']] ?? null],
            ['Recherche', $filters['search']],
        ] as [$name, $value]) {
            if ($value !== null) {
                $facts[] = [$name, $value];
            }
        }

        return new ExportDataset($records, $facts, 'Mouvements-encaissement-'.$period->month, $authoritative);
    }

    /** @return array{financial_account_id: ?int, method: ?string, direction: ?string, type: ?string, search: ?string, status: ?string} */
    private function validated(array $input): array
    {
        $account = $this->text($input, 'financial_account_id');
        if ($account !== null && ! ctype_digit($account)) {
            $this->invalid('financial_account_id', 'Compte inconnu.');
        }

        return $this->register->filters([
            'financial_account_id' => $account,
            'method' => $this->choice($input, 'method', array_keys($this->methods())),
            'direction' => $this->choice($input, 'direction', FinanceCustomerMovementRegister::DIRECTIONS),
            'type' => $this->choice($input, 'type', FinanceCustomerMovementRegister::TYPES),
            'search' => $this->text($input, 'search'),
        ]);
    }

    /** @return array<int, string> */
    private function accounts(Organization $organization): array
    {
        return DB::table('financial_accounts')->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> */
    private function methods(): array
    {
        $methods = [];
        foreach (PaymentMethod::cases() as $method) {
            $methods[$method->value] = $method->operationalLabel();
        }

        return $methods;
    }
}
