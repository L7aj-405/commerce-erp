<?php

namespace App\Services\Exports\Reports;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Models\Organization;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\SupplierStatementService;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PUR-08 P8-5: the supplier ledger — one statement per supplier and currency (SupplierStatementService), with its opening
 * and closing balances as rows. Only the movements' debit and credit are summed.
 */
class SupplierLedgerReport extends SupplierMoneyReport
{
    private const KINDS = [
        'invoice' => 'Facture', 'invoice_void' => 'Annulation facture',
        'obligation' => 'Échéance manuelle', 'obligation_cancel' => 'Annulation échéance',
        'credit_note' => 'Avoir', 'credit_note_void' => 'Annulation avoir',
        'advance' => 'Avance', 'payment' => 'Règlement', 'payment_reversal' => 'Annulation règlement',
    ];

    public function __construct(private readonly SupplierStatementService $statements) {}

    public function key(): string
    {
        return 'supplier_ledger';
    }

    public function label(): string
    {
        return 'Grand livre fournisseurs';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true),
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('kind', 'Mouvement', width: 20, simple: true, groupable: true),
            new ExportColumn('number', 'N°', width: 16, simple: true),
            new ExportColumn('label', 'Libellé', ExportColumn::WRAP, 28),
            new ExportColumn('debit', 'Augmente le dû', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('credit', 'Diminue le dû', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('balance', 'Solde', ExportColumn::MONEY, 14, simple: true),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $currencies = $this->pairs($organization, null)->pluck('currency')->unique()->sort()->values()->all();

        return [
            $this->supplierFilter($organization, $input),
            $this->selectFilter('currency', 'Devise', $this->currency($input), array_combine($currencies, $currencies)),
            ...$this->rangeFilters($organization, $input),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        [$from, $to] = $this->range($organization, $input);
        $supplierId = $this->supplierId($organization, $input);
        $currency = $this->currency($input);
        $storeIds = $this->storeIds($user, $organization, $input);

        $pairs = $this->pairs($organization, $supplierId)->when($currency !== null, fn ($pairs) => $pairs->where('currency', $currency));
        $suppliers = Supplier::query()->where('organization_id', $organization->getKey())
            ->whereKey($pairs->pluck('supplier_id')->unique()->values()->all())->get(['id', 'name'])->keyBy('id');
        $pairs = $pairs->filter(fn (array $pair) => $suppliers->has($pair['supplier_id']))
            ->sortBy(fn (array $pair) => [mb_strtolower((string) $suppliers[$pair['supplier_id']]->name), $pair['supplier_id'], $pair['currency']]);

        $records = [];
        foreach ($pairs as $pair) {
            $statement = $this->statements->build($organization, $suppliers[$pair['supplier_id']], $pair['currency'], $from, $to, $storeIds);
            if ($statement['rows'] === [] && Decimal::compare($statement['opening'], '0') === 0) {
                continue;
            }
            $this->within(count($records) + count($statement['rows']) + 2, $limit);
            $record = fn (string $date, string $kind, ?string $number, ?string $label, ?string $debit, ?string $credit, string $balance) => [
                'currency' => $statement['currency'],
                'cells' => ['date' => $date, 'supplier' => $statement['supplier']['name'], 'kind' => $kind, 'number' => $number, 'label' => $label,
                    'debit' => $debit, 'credit' => $credit, 'balance' => $balance, 'currency' => $statement['currency']],
            ];
            $records[] = $record($from, 'Solde d’ouverture', null, null, null, null, $statement['opening']);
            foreach ($statement['rows'] as $row) {
                $records[] = $record($row['date'], self::KINDS[$row['kind']], $row['number'], $row['label'], $row['debit'], $row['credit'], $row['balance']);
            }
            $records[] = $record($to, 'Solde de clôture', null, null, null, null, $statement['closing']);
        }

        return new ExportDataset($records, [['Période', $from.' → '.$to]], 'grand-livre-fournisseurs-'.$from.'-'.$to, notes: [
            'Solde positif : dû au fournisseur ; négatif : avance ou avoir à recevoir. Les devises ne sont jamais additionnées.',
        ]);
    }

    /** @param  array<string, mixed>  $input */
    private function currency(array $input): ?string
    {
        $value = $this->text($input, 'currency');
        if ($value !== null && preg_match('/^[A-Za-z]{3}$/', $value) !== 1) {
            $this->invalid('currency', 'Devise inconnue.');
        }

        return $value === null ? null : strtoupper($value);
    }

    /**
     * Every (supplier, currency) that can have a statement. The statement itself applies dates and stores.
     *
     * @return Collection<int, array{supplier_id: int, currency: string}>
     */
    private function pairs(Organization $organization, ?int $supplierId): Collection
    {
        $of = fn (string $table) => DB::table($table)->where('organization_id', $organization->getKey())->whereNotNull('supplier_id')
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->distinct()->select('supplier_id', 'currency_code');

        return collect([
            $of('supplier_invoices')->whereNotNull('approved_at')->get(),
            $of('finance_obligations')->whereNull('supplier_invoice_installment_id')->get(),
            $of('supplier_credit_notes')->whereNotNull('approved_at')->get(),
            $of('finance_outgoing_payments')->whereIn('status', [FinanceOutgoingPaymentStatus::Posted->value, FinanceOutgoingPaymentStatus::Reversed->value])->get(),
        ])->flatten(1)
            ->map(fn (object $row) => ['supplier_id' => (int) $row->supplier_id, 'currency' => strtoupper((string) $row->currency_code)])
            ->unique(fn (array $pair) => $pair['supplier_id'].'|'.$pair['currency'])->values();
    }
}
