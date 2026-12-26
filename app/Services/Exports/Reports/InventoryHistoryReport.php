<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Inventory\InventoryHistoryViews;
use Illuminate\Support\Facades\DB;

/**
 * INV-02: the history exports — same permissions and same figures as the screens (InventoryHistoryViews), live only.
 * A figure that is unknown is left empty (never zero); the valuation column says whether it is untracked or unvalued.
 */
abstract class InventoryHistoryReport extends BaseReport
{
    protected const CLASS_LABELS = ['new' => 'Nouveau', 'exhausted' => 'Épuisé', 'unchanged' => 'Inchangé', 'adjusted' => 'Ajusté', 'active' => 'Actif', 'unvalued' => 'Non valorisé'];

    protected const STATUS_LABELS = ['valued' => 'Valorisé', 'unvalued' => 'Non valorisé (coût inconnu)', 'untracked' => 'Non suivi (sans historique)', 'mixed' => 'Non suivi et non valorisé'];

    protected const CATEGORY_LABELS = [
        'opening' => 'Stock initial saisi', 'receipts' => 'Réceptions', 'receipt_reversals' => 'Annulations de réception', 'sales' => 'Ventes livrées',
        'customer_returns' => 'Retours clients', 'supplier_returns' => 'Retours fournisseurs', 'transfers_in' => 'Transferts entrants',
        'transfers_out' => 'Transferts sortants', 'adjustments' => 'Ajustements', 'count_variances' => 'Écarts d’inventaire', 'other' => 'Autres',
    ];

    protected const UNKNOWN_NOTE = 'Une valeur vide est inconnue (jamais zéro). « Non suivi » : quantité sans historique de valorisation ; « Non valorisé » : coût inconnu.';

    public function __construct(protected readonly InventoryHistoryViews $views) {}

    public function allows(User $user, Organization $organization): bool
    {
        return $this->views->canView($user, $organization);
    }

    /** @return list<ExportColumn> */
    protected function identityColumns(): array
    {
        return [
            new ExportColumn('sku', 'SKU', width: 16, simple: true),
            new ExportColumn('reference', 'Référence', width: 14),
            new ExportColumn('barcode', 'Code-barres', width: 15, full: false),
            new ExportColumn('designation', 'Désignation', ExportColumn::WRAP, 30, simple: true),
            new ExportColumn('brand', 'Marque', width: 14),
            new ExportColumn('warehouse', 'Entrepôt', width: 16, simple: true),
        ];
    }

    /** The row filters shared by the as-of, reconciliation and comparison exports. */
    protected function scope(Organization $organization, array $input): array
    {
        $warehouse = $this->owned($input, 'warehouse', 'warehouses', $organization, 'Entrepôt inconnu.');
        $brand = $this->owned($input, 'brand', 'brands', $organization, 'Marque inconnue.');
        $category = $this->owned($input, 'category', 'categories', $organization, 'Catégorie inconnue.');

        return [
            'group' => $this->views->group($this->choice($input, 'group', ['variant', 'variant_warehouse']), $warehouse),
            'warehouse_id' => $warehouse,
            'brand_ids' => $brand === null ? [] : [$brand],
            'category_ids' => $category === null ? [] : [$category],
            'search' => $this->text($input, 'search', 255),
        ];
    }

    /** @return list<array<string, mixed>> */
    protected function scopeFilters(Organization $organization, array $scope): array
    {
        $names = fn (string $table) => DB::table($table)->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all();

        return [
            $this->selectFilter('group', 'Regroupement', $scope['group'], ['variant' => 'Par article (organisation)', 'variant_warehouse' => 'Par article et entrepôt']),
            $this->selectFilter('warehouse', 'Entrepôt', $scope['warehouse_id'], $names('warehouses')),
            $this->selectFilter('brand', 'Marque', $scope['brand_ids'][0] ?? null, $names('brands')),
            $this->selectFilter('category', 'Catégorie', $scope['category_ids'][0] ?? null, $names('categories')),
            $this->inputFilter('search', 'Recherche', $scope['search']),
        ];
    }

    protected function owned(array $input, string $key, string $table, Organization $organization, string $message): ?int
    {
        $id = $this->text($input, $key);
        if ($id !== null && (! ctype_digit($id) || ! DB::table($table)->where('organization_id', $organization->getKey())->where('id', (int) $id)->exists())) {
            $this->invalid($key, $message);
        }

        return $id === null ? null : (int) $id;
    }

    /**
     * A total of value columns with no known value stays empty instead of reading zero.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  list<string>  $keys
     * @return array<string, array<string, string>>
     */
    protected function unknownTotals(array $records, array $keys): array
    {
        $totals = [];
        foreach ($keys as $key) {
            if (array_filter($records, fn (array $record) => ($record['cells'][$key] ?? null) !== null) === []) {
                $totals[''][$key] = '';
            }
        }

        return $totals;
    }
}
