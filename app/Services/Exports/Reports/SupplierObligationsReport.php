<?php

namespace App\Services\Exports\Reports;

use App\Enums\FinanceObligationCategory;
use App\Models\Organization;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Finance\FinanceMonthlySituationService;

/** Charges and supplier obligations of the month (FinanceMonthlySituationService::exportRows). */
class SupplierObligationsReport extends MonthEndReport
{
    private const STATUS_LABELS = ['upcoming' => 'À venir', 'partial' => 'Partiellement payée', 'paid' => 'Payée', 'overdue' => 'En retard', 'cancelled' => 'Annulée'];

    public function __construct(private readonly FinanceMonthlySituationService $situation) {}

    public function key(): string
    {
        return 'supplier_obligations';
    }

    public function label(): string
    {
        return 'Dépenses et échéances fournisseurs';
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('due_date', 'Échéance', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('number', 'N°', width: 16),
            new ExportColumn('label', 'Libellé', ExportColumn::WRAP, 28, simple: true),
            new ExportColumn('category', 'Type', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('beneficiary', 'Fournisseur / bénéficiaire', ExportColumn::WRAP, 24, simple: true, groupable: true),
            new ExportColumn('reference', 'Référence', width: 16, full: false),
            new ExportColumn('planned', 'Prévu', ExportColumn::MONEY, 15, summable: true),
            new ExportColumn('paid', 'Payé', ExportColumn::MONEY, 15, summable: true),
            new ExportColumn('credited', 'Avoirs imputés', ExportColumn::MONEY, 15, summable: true),
            new ExportColumn('remaining', 'Reste', ExportColumn::MONEY, 15, simple: true, summable: true),
            new ExportColumn('status', 'Statut', width: 18, simple: true, groupable: true),
            new ExportColumn('store', 'Magasin', ExportColumn::WRAP, 18, full: false, groupable: true),
            new ExportColumn('currency', 'Devise', width: 8, full: false),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($input);

        return [
            $this->monthFilter($organization, $input),
            $this->storeFilter($organization, $input),
            $this->selectFilter('supplier_id', 'Fournisseur', $this->supplier($organization, $input)?->id, $this->suppliers($organization)),
            $this->selectFilter('category', 'Type', $filters['category'], $this->categories()),
            $this->selectFilter('status', 'Statut', $filters['status'], self::STATUS_LABELS),
            $this->inputFilter('search', 'Recherche', $filters['search']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $period = $this->period($organization, $input);
        $store = $this->store($organization, $input);
        $supplier = $this->supplier($organization, $input);
        $filters = [...$this->validated($input), 'supplier_id' => $supplier?->id];

        $records = [];
        foreach ($this->situation->exportRows($organization, $period, $store, $filters) as $row) {
            $this->within(count($records) + 1, $limit);
            $records[] = [
                'currency' => $row['currency_code'],
                'cells' => [...array_intersect_key($row, array_flip(['due_date', 'number', 'label', 'category', 'beneficiary', 'reference', 'planned', 'paid', 'credited', 'remaining', 'status', 'store'])), 'currency' => $row['currency_code']],
                // A cancelled obligation is listed but owes nothing.
                'counted' => $row['status'] !== 'Annulée',
            ];
        }
        usort($records, fn (array $a, array $b) => [$a['cells']['due_date'], $a['cells']['number']] <=> [$b['cells']['due_date'], $b['cells']['number']]);

        $facts = [['Période', $period->label()], ['Magasin', $store?->name ?? 'Tous les magasins']];
        foreach ([
            ['Fournisseur', $supplier?->name],
            ['Type', $filters['category'] === null ? null : $this->categories()[$filters['category']]],
            ['Statut', $filters['status'] === null ? null : self::STATUS_LABELS[$filters['status']]],
            ['Recherche', $filters['search']],
        ] as [$name, $value]) {
            if ($value !== null) {
                $facts[] = [$name, $value];
            }
        }

        return new ExportDataset($records, $facts, 'echeances-fournisseurs-'.$period->month,
            notes: ['Les échéances annulées sont listées mais ne sont pas additionnées.']);
    }

    private function supplier(Organization $organization, array $input): ?Supplier
    {
        $id = $this->text($input, 'supplier_id');

        return $id === null ? null : Supplier::query()->where('organization_id', $organization->getKey())->findOrFail((int) $id);
    }

    /** @return array<int, string> */
    private function suppliers(Organization $organization): array
    {
        return Supplier::query()->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array{category: ?string, status: ?string, search: ?string} */
    private function validated(array $input): array
    {
        return [
            'category' => $this->choice($input, 'category', array_keys($this->categories())),
            'status' => $this->choice($input, 'status', array_keys(self::STATUS_LABELS)),
            'search' => $this->text($input, 'search'),
        ];
    }

    /** @return array<string, string> */
    private function categories(): array
    {
        $categories = [];
        foreach (FinanceObligationCategory::cases() as $category) {
            $categories[$category->value] = $category->label();
        }

        return $categories;
    }
}
