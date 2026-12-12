<?php

namespace App\Services\Exports\Reports;

use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\Export\FinancialAccountMovementExport;
use App\Services\Finance\FinancialAccountMovementJournal;
use Illuminate\Support\Facades\Gate;

/**
 * The movement journal of one financial account (FinancialAccountMovementJournal): same query, order and running balance
 * as the screen. No totals: the journal lists reversals and entries outside the balance, which must not be added up.
 */
class AccountMovementsReport extends FinanceReport
{
    public function __construct(
        private readonly FinancialAccountMovementJournal $journal,
        private readonly FinancialAccountMovementExport $labels,
    ) {}

    public function key(): string
    {
        return 'account_movements';
    }

    public function label(): string
    {
        return 'Mouvements de compte';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return parent::allows($user, $organization) && $user->hasPermission($organization, 'financial_accounts.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('type', 'Type', ExportColumn::WRAP, 20, simple: true, groupable: true),
            new ExportColumn('reference', 'Référence', width: 16, simple: true),
            new ExportColumn('external_reference', 'Référence externe', width: 16, full: false),
            new ExportColumn('description', 'Description', ExportColumn::WRAP, 30),
            new ExportColumn('method', 'Mode de paiement', width: 16, groupable: true),
            new ExportColumn('money_in', 'Entrée', ExportColumn::MONEY, 14, simple: true),
            new ExportColumn('money_out', 'Sortie', ExportColumn::MONEY, 14, simple: true),
            new ExportColumn('running_balance', 'Solde courant du journal', ExportColumn::MONEY, 16, simple: true),
            new ExportColumn('currency', 'Devise', width: 8, full: false),
            new ExportColumn('status', 'Statut', width: 13),
            new ExportColumn('scope', 'Position vs solde', ExportColumn::WRAP, 24, full: false),
            new ExportColumn('user', 'Utilisateur', ExportColumn::WRAP, 18, full: false),
            new ExportColumn('store', 'Magasin', ExportColumn::WRAP, 18, full: false),
            new ExportColumn('reason', 'Motif', ExportColumn::WRAP, 24, full: false),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($input);
        $accounts = FinancialAccount::query()->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all();

        return [
            $this->selectFilter('account', 'Compte financier', $this->account($user, $organization, $input)->getKey(), $accounts),
            $this->inputFilter('date_from', 'Du', $filters['date_from'] ?? null, 'date'),
            $this->inputFilter('date_to', 'Au', $filters['date_to'] ?? null, 'date'),
            $this->selectFilter('type', 'Type', $filters['type'] ?? null, array_intersect_key(FinancialAccountMovementExport::TYPE_LABELS, array_flip(FinancialAccountMovementJournal::TYPES))),
            $this->inputFilter('reference', 'Référence', $filters['reference'] ?? null),
            $this->storeFilter($organization, $input),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $account = $this->account($user, $organization, $input);
        $filters = $this->validated($input);
        $store = $this->store($organization, $input);
        if ($store !== null) {
            $filters['store_id'] = $store->getKey();
        }

        $context = $this->journal->context($organization, $account, now());
        $this->within($this->journal->count($organization, $account, $context, $filters), min($limit, FinancialAccountMovementJournal::EXPORT_MAX_ROWS));
        $reconciled = $context['configured'] && $this->journal->reconcile($organization, $account, $context)['reconciled'];

        $records = [];
        foreach ($this->journal->stream($organization, $account, $context, $filters, $user, $reconciled) as $row) {
            $records[] = [
                'currency' => $row['currency_code'],
                'cells' => [
                    'date' => substr((string) $row['date'], 0, 10),
                    'type' => FinancialAccountMovementExport::TYPE_LABELS[$row['type']] ?? $row['type'],
                    'reference' => $row['reference'],
                    'external_reference' => $row['external_reference'],
                    'description' => $this->labels->description($row),
                    'method' => $this->labels->method($row['method']),
                    'money_in' => $row['money_in'],
                    'money_out' => $row['money_out'],
                    'running_balance' => $reconciled ? $row['running_balance'] : null,
                    'currency' => $row['currency_code'],
                    'status' => FinancialAccountMovementExport::STATUS_LABELS[$row['status']] ?? $row['status'],
                    'scope' => FinancialAccountMovementExport::SCOPE_LABELS[$row['balance_scope']] ?? '',
                    'user' => $row['user'] ?? null,
                    'store' => $row['store'] ?? null,
                    'reason' => $row['reason'] ?? null,
                ],
            ];
        }

        $facts = [['Compte', $account->name.' ('.$account->code.')'], ['Devise', $account->currency_code]];
        if (isset($filters['date_from']) || isset($filters['date_to'])) {
            $facts[] = ['Période', ($filters['date_from'] ?? '…').' — '.($filters['date_to'] ?? '…')];
        }
        if (isset($filters['type'])) {
            $facts[] = ['Type', FinancialAccountMovementExport::TYPE_LABELS[$filters['type']] ?? $filters['type']];
        }
        if (isset($filters['reference'])) {
            $facts[] = ['Référence', $filters['reference']];
        }
        if ($store !== null) {
            $facts[] = ['Magasin', $store->name];
        }

        return new ExportDataset($records, $facts, 'mouvements-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $account->code).'-'.now()->format('Ymd'),
            notes: $reconciled ? [] : ['Solde courant indisponible : compte non configuré ou non rapproché.']);
    }

    private function account(User $user, Organization $organization, array $input): FinancialAccount
    {
        $id = $this->text($input, 'account');
        $query = FinancialAccount::query()->where('organization_id', $organization->getKey());
        $account = $id === null ? $query->orderBy('name')->first() : $query->whereKey(ctype_digit($id) ? (int) $id : 0)->first();
        abort_if($account === null, 404);
        Gate::forUser($user)->authorize('view', $account);

        return $account;
    }

    /** @return array<string, string> only the filters actually applied */
    private function validated(array $input): array
    {
        $from = $this->date($input, 'date_from');
        $to = $this->date($input, 'date_to');
        if ($from !== null && $to !== null && $from > $to) {
            $this->invalid('date_to', 'La date de fin précède la date de début.');
        }

        return array_filter([
            'date_from' => $from,
            'date_to' => $to,
            'type' => $this->choice($input, 'type', FinancialAccountMovementJournal::TYPES),
            'reference' => $this->text($input, 'reference'),
        ], fn (?string $value) => $value !== null);
    }
}
