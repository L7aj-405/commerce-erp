<?php

namespace App\Services\Exports\Reports;

use App\Enums\SupplierCreditNoteStatus;
use App\Models\Organization;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PUR-07: supplier credit notes (AVF-) with what is allocated and still available - supplier-invoice view permission and
 * explicit store membership (no owner bypass), Production only.
 */
class SupplierCreditNotesReport extends BaseReport
{
    private const STATUS_LABELS = ['draft' => 'Brouillon', 'approved' => 'Approuvé', 'void' => 'Annulé'];

    public function __construct(private readonly SupplierInvoiceStoreAccess $stores) {}

    public function key(): string
    {
        return 'supplier_credit_notes';
    }

    public function label(): string
    {
        return 'Avoirs fournisseurs';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organization, 'supplier_invoices.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('number', 'N° interne', width: 14, simple: true),
            new ExportColumn('supplier_number', 'N° fournisseur', width: 16, simple: true),
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 26, simple: true, groupable: true),
            new ExportColumn('status', 'Statut', width: 12, simple: true, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, groupable: true),
            new ExportColumn('rate', 'Taux de change', width: 14, full: false),
            new ExportColumn('ht', 'HT', ExportColumn::MONEY, 14, summable: true),
            new ExportColumn('tva', 'TVA', ExportColumn::MONEY, 13, summable: true),
            new ExportColumn('ttc', 'TTC', ExportColumn::MONEY, 14, simple: true, summable: true),
            new ExportColumn('allocated', 'Imputé', ExportColumn::MONEY, 14, summable: true),
            new ExportColumn('available', 'Disponible', ExportColumn::MONEY, 14, simple: true, summable: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->selectFilter('status', 'Statut', $filters['status'], self::STATUS_LABELS),
            $this->selectFilter('supplier_id', 'Fournisseur', $filters['supplier_id'],
                Supplier::query()->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all()),
            $this->inputFilter('from', 'Du (AAAA-MM-JJ)', $filters['from']),
            $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $filters['to']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $query = SupplierCreditNote::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())
            ->whereIn('store_id', $this->stores->visibleStoreIds($user, $organization))
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['supplier_id'], fn (Builder $query, int $supplier) => $query->where('supplier_id', $supplier))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->whereDate('credit_note_date', '>=', $from))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->whereDate('credit_note_date', '<=', $to));
        $this->within((clone $query)->count(), $limit);

        $notes = $query->with('supplier:id,name')->orderByDesc('credit_note_date')->orderByDesc('id')->get();
        $allocated = DB::table('supplier_credit_allocations')->where('organization_id', $organization->getKey())
            ->whereIn('supplier_credit_note_id', $notes->modelKeys())->whereNull('reversed_at')
            ->groupBy('supplier_credit_note_id')->selectRaw('supplier_credit_note_id, SUM(amount) as amount')->pluck('amount', 'supplier_credit_note_id');

        $records = $notes->map(function (SupplierCreditNote $note) use ($allocated) {
            $used = Decimal::normalize((string) ($allocated->get($note->getKey()) ?? '0'));
            // Only an approved note is a credit: a draft or a void one has nothing available.
            $approved = $note->status === SupplierCreditNoteStatus::Approved;

            return ['currency' => $note->currency_code, 'cells' => [
                'number' => $note->internal_number,
                'supplier_number' => $note->credit_note_number,
                'date' => $note->credit_note_date->toDateString(),
                'supplier' => $note->supplier?->name,
                'status' => self::STATUS_LABELS[$note->status->value],
                'currency' => $note->currency_code,
                'rate' => $note->exchange_rate === null ? null : (string) $note->exchange_rate,
                'ht' => (string) $note->subtotal_ht,
                'tva' => (string) $note->total_tva,
                'ttc' => (string) $note->total_ttc,
                'allocated' => $used,
                'available' => $approved ? Decimal::subtract((string) $note->total_ttc, $used) : '0.0000',
            ], 'counted' => $approved];
        })->all();

        $facts = [['Statut', $filters['status'] === null ? 'Tous' : self::STATUS_LABELS[$filters['status']]]];
        if ($filters['from'] !== null || $filters['to'] !== null) {
            $facts[] = ['Période', ($filters['from'] ?? '…').' → '.($filters['to'] ?? '…')];
        }

        return new ExportDataset($records, $facts, 'avoirs-fournisseurs-'.now()->format('Y-m-d'),
            notes: ['Seuls les avoirs approuvés sont additionnés.']);
    }

    /** @return array{status: ?string, supplier_id: ?int, from: ?string, to: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        $supplier = $this->text($input, 'supplier_id');
        if ($supplier !== null && (! ctype_digit($supplier) || ! Supplier::query()->where('organization_id', $organization->getKey())->whereKey((int) $supplier)->exists())) {
            $this->invalid('supplier_id', 'Fournisseur inconnu.');
        }
        $from = $this->date($input, 'from');
        $to = $this->date($input, 'to');
        if ($from !== null && $to !== null && $to < $from) {
            $this->invalid('to', 'La date de fin précède la date de début.');
        }

        return ['status' => $this->choice($input, 'status', array_keys(self::STATUS_LABELS)),
            'supplier_id' => $supplier === null ? null : (int) $supplier, 'from' => $from, 'to' => $to];
    }
}
