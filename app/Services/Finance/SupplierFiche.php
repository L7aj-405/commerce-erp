<?php

namespace App\Services\Finance;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Enums\FinancePaymentMethod;
use App\Enums\SupplierCreditNoteStatus;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\User;
use App\Services\SupplierInvoices\SupplierInvoiceSettings;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PUR-08 T04: what the finance tabs of the supplier fiche may show to one viewer. Permissions are those of the month-end
 * situation (obligations and payments) and of the supplier invoice screens (invoices and credit notes); everything is
 * limited to the stores the viewer is a member of. Each tab is computed only when it is asked for.
 */
class SupplierFiche
{
    public const TABS = ['statement', 'aging', 'advances', 'credits'];

    /** Payment methods that move money directly (cheques and traites go through the instrument lifecycle). */
    public const DIRECT_METHODS = [FinancePaymentMethod::Cash, FinancePaymentMethod::Card, FinancePaymentMethod::BankTransfer];

    public function __construct(
        private readonly SupplierInvoiceStoreAccess $stores,
        private readonly SupplierStatementService $statements,
        private readonly SupplierAgingReport $aging,
        private readonly FinanceObligationCalculator $calculator,
        private readonly FinanceInstrumentCommitmentService $commitments,
        private readonly SupplierInvoiceSettings $invoiceSettings,
    ) {}

    /** @return array{statement: bool, aging: bool, advances: bool, credits: bool, pay: bool} */
    public function access(User $user, Organization $organization): array
    {
        $situation = $user->hasPermission($organization, 'finance.monthly_situation.view');
        $invoices = $user->hasPermission($organization, 'supplier_invoices.view');

        return [
            // The statement lists both kinds of documents, so it needs both readings.
            'statement' => $situation && $invoices,
            'aging' => $situation,
            'advances' => $situation,
            'credits' => $invoices,
            'pay' => $situation && $user->hasPermission($organization, 'finance.outgoing_payments.manage'),
        ];
    }

    /**
     * Stores the viewer may read; null when they are a member of every store, so that records carried by the whole
     * organisation (no store) stay on the statement and aging of those who see everything.
     *
     * @return ?list<int>
     */
    public function storeScope(User $user, Organization $organization): ?array
    {
        $visible = $this->stores->visibleStoreIds($user, $organization);
        $all = Store::query()->where('organization_id', $organization->getKey())->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_diff($all, $visible) === [] ? null : $visible;
    }

    /** @param array<string, mixed> $filters  validated currency / from / to / as_of */
    public function tab(User $user, Supplier $supplier, string $tab, array $filters): array
    {
        $organization = $supplier->organization;
        $scope = $this->storeScope($user, $organization);

        return match ($tab) {
            'statement' => $this->statement($organization, $supplier, $filters, $scope),
            'aging' => $this->aging->build($organization, min($filters['as_of'] ?? BusinessTime::today($organization), BusinessTime::today($organization)), (int) $supplier->getKey(), $scope),
            'advances' => ['rows' => $this->advances($organization, $supplier, $scope)],
            'credits' => ['rows' => $this->credits($organization, $supplier, $scope)],
        };
    }

    /**
     * Open obligations and payment choices for the pay / advance / allocate dialogs.
     *
     * @return array<string, mixed>
     */
    public function payables(User $user, Supplier $supplier): array
    {
        $organization = $supplier->organization;
        $orgId = (int) $organization->getKey();
        $scope = $this->storeScope($user, $organization);
        $today = BusinessTime::today($organization);
        $asOf = Carbon::parse($today);

        $obligations = FinanceObligation::query()->where('organization_id', $orgId)->where('supplier_id', $supplier->getKey())
            ->whereNull('cancelled_at')
            ->when($scope !== null, fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNull('store_id')->orWhereIn('store_id', $scope)))
            ->with('store:id,name')->orderBy('due_date')->orderBy('id')->limit(500)->get()
            ->map(fn (FinanceObligation $obligation) => [
                'id' => $obligation->id, 'number' => $obligation->obligation_number, 'label' => $obligation->label,
                'due_date' => $obligation->due_date?->toDateString(), 'currency_code' => $obligation->currency_code,
                'store_id' => $obligation->store_id, 'store' => $obligation->store?->name,
                'open' => Decimal::subtract($this->calculator->values($obligation, $asOf)['remaining'], $this->commitments->committed($obligation)),
            ])
            ->filter(fn (array $row) => Decimal::compare($row['open'], '0') > 0)->values();

        return [
            'obligations' => $obligations,
            'stores' => Store::query()->where('organization_id', $orgId)->where('status', 'active')
                ->whereIn('id', $this->stores->visibleStoreIds($user, $organization))->orderBy('name')->get(['id', 'name']),
            'accounts' => FinancialAccount::query()->where('organization_id', $orgId)->where('status', 'active')->orderBy('name')
                ->get(['id', 'name', 'code', 'currency_code', 'accepted_methods']),
            'methods' => array_map(fn (FinancePaymentMethod $method) => $method->value, self::DIRECT_METHODS),
            'today' => $today,
        ];
    }

    /** @return list<string> */
    public function currencies(Supplier $supplier): array
    {
        $orgId = (int) $supplier->organization_id;
        $found = collect(['finance_obligations', 'finance_outgoing_payments', 'supplier_invoices', 'supplier_credit_notes'])
            ->flatMap(fn (string $table) => DB::table($table)->where('organization_id', $orgId)->where('supplier_id', $supplier->getKey())->distinct()->pluck('currency_code'));

        return $found->push($supplier->default_currency_code, config('platform.currency_code', 'MAD'))
            ->filter()->map(fn ($code) => strtoupper((string) $code))->unique()->sort()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  ?list<int>  $scope
     */
    private function statement(Organization $organization, Supplier $supplier, array $filters, ?array $scope): array
    {
        $today = BusinessTime::today($organization);
        $currency = strtoupper((string) ($filters['currency'] ?? $supplier->default_currency_code ?: config('platform.currency_code', 'MAD')));
        $to = $filters['to'] ?? $today;
        $from = $filters['from'] ?? substr($to, 0, 4).'-01-01';
        $statement = $this->statements->build($organization, $supplier, $currency, $from, $to, $scope);
        // Invoice screens are behind a kill switch: without it the source link would answer 404.
        if (! $this->invoiceSettings->enabledFor($organization)) {
            $statement['rows'] = array_map(fn (array $row) => in_array($row['kind'], ['invoice', 'invoice_void'], true) ? ['url' => null] + $row : $row, $statement['rows']);
        }

        return $statement + ['currencies' => $this->currencies($supplier)];
    }

    /** @param ?list<int> $scope */
    private function advances(Organization $organization, Supplier $supplier, ?array $scope): array
    {
        $orgId = (int) $organization->getKey();
        $available = SupplierAdvanceBalance::available($orgId, (int) $supplier->getKey());

        return FinanceOutgoingPayment::query()->where('organization_id', $orgId)->where('supplier_id', $supplier->getKey())->where('is_advance', true)
            ->when($scope !== null, fn (Builder $query) => $query->whereIn('store_id', $scope))
            ->with(['store:id,name', 'allocations.obligation:id,obligation_number'])
            ->orderByDesc('payment_date')->orderByDesc('id')->limit(200)->get()
            ->map(function (FinanceOutgoingPayment $payment) use ($available) {
                $posted = $payment->status === FinanceOutgoingPaymentStatus::Posted;
                $allocated = $payment->allocations->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->amount), '0.0000');

                return [
                    'id' => $payment->id, 'number' => $payment->payment_number, 'date' => $payment->payment_date->toDateString(),
                    'status' => $payment->status->value, 'method' => $payment->payment_method->value, 'reference' => $payment->reference,
                    'store_id' => $payment->store_id, 'store' => $payment->store?->name, 'currency_code' => $payment->currency_code,
                    'amount' => (string) $payment->amount, 'allocated' => $allocated, 'available' => $available[$payment->id] ?? '0.0000',
                    'allocations' => $payment->allocations->sortBy('id')->map(fn ($row) => [
                        'id' => $row->id, 'obligation_id' => $row->obligation_id, 'obligation_number' => $row->obligation?->obligation_number,
                        'amount' => (string) $row->amount,
                        'effective_date' => ($row->effective_date ?? $payment->payment_date) instanceof \DateTimeInterface
                            ? ($row->effective_date ?? $payment->payment_date)->format('Y-m-d')
                            : substr((string) $row->effective_date, 0, 10),
                        // Only an allocation made after the payment can be taken back on its own (P8-3).
                        'removable' => $posted && $row->effective_date !== null,
                    ])->values()->all(),
                ];
            })->all();
    }

    /** @param ?list<int> $scope */
    private function credits(Organization $organization, Supplier $supplier, ?array $scope): array
    {
        $orgId = (int) $organization->getKey();
        $notes = SupplierCreditNote::query()->where('organization_id', $orgId)->where('supplier_id', $supplier->getKey())
            ->when($scope !== null, fn (Builder $query) => $query->whereIn('store_id', $scope))
            ->with('store:id,name')->orderByDesc('credit_note_date')->orderByDesc('id')->limit(200)->get();
        $allocated = DB::table('supplier_credit_allocations')->where('organization_id', $orgId)
            ->whereIn('supplier_credit_note_id', $notes->pluck('id'))->whereNull('reversed_at')
            ->get(['supplier_credit_note_id', 'amount'])->groupBy('supplier_credit_note_id')
            ->map(fn ($rows) => $rows->reduce(fn (string $sum, $row) => Decimal::add($sum, (string) $row->amount), '0.0000'));

        return $notes->map(function (SupplierCreditNote $note) use ($allocated) {
            $used = Decimal::normalize((string) ($allocated[$note->id] ?? '0'));

            return [
                'id' => $note->id, 'internal_number' => $note->internal_number, 'credit_note_number' => $note->credit_note_number,
                'date' => $note->credit_note_date?->toDateString(), 'status' => $note->status->value, 'store' => $note->store?->name,
                'currency_code' => $note->currency_code, 'total_ttc' => (string) $note->total_ttc, 'allocated' => $used,
                'available' => $note->status === SupplierCreditNoteStatus::Approved ? Decimal::subtract((string) $note->total_ttc, $used) : '0.0000',
            ];
        })->all();
    }
}
