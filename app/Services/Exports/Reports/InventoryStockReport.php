<?php

namespace App\Services\Exports\Reports;

use App\Enums\WarehouseStatus;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\InventoryStockQuery;
use App\Services\Inventory\QuarantineQuantities;
use App\Services\Procurement\IncomingPurchaseQuantities;
use App\Support\InventoryQuantity;

/**
 * Stock by article and warehouse, with the filters of the stock page. Quantities only (no cost or value), and no total:
 * articles are counted in different units.
 */
class InventoryStockReport extends BaseReport
{
    private const AVAILABILITY = ['in_stock' => 'En stock', 'low_stock' => 'Stock faible', 'out_of_stock' => 'Rupture'];

    public function __construct(
        private readonly InventoryStockQuery $query,
        private readonly IncomingPurchaseQuantities $incoming,
    ) {}

    public function key(): string
    {
        return 'inventory_stock';
    }

    public function label(): string
    {
        return 'État du stock';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'inventory.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('product', 'Produit', ExportColumn::WRAP, 34, simple: true),
            new ExportColumn('variant', 'Variante', ExportColumn::WRAP, 20),
            new ExportColumn('sku', 'SKU', width: 16, simple: true),
            new ExportColumn('reference', 'Référence', width: 16, full: false),
            new ExportColumn('barcode', 'Code-barres', width: 16, full: false),
            new ExportColumn('brand', 'Marque', ExportColumn::WRAP, 16, groupable: true),
            new ExportColumn('category', 'Catégorie', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('warehouse', 'Entrepôt', ExportColumn::WRAP, 18, simple: true, groupable: true),
            // UAT-FIX-01 T29: unit counts (no per-product unit of measure), so totals and per-warehouse / category / brand
            // subtotals are meaningful; without a summable column the "totals" option silently did nothing.
            new ExportColumn('on_hand', 'Physique', ExportColumn::QUANTITY, 11, summable: true),
            new ExportColumn('reserved', 'Réservé', ExportColumn::QUANTITY, 11, summable: true),
            new ExportColumn('available', 'Disponible', ExportColumn::QUANTITY, 11, simple: true, summable: true),
            // PUR-03 T09: per article, all warehouses (purchase-order lines carry no warehouse): on the article's first row
            // only and never summed, so per-warehouse subtotals cannot double-count it.
            new ExportColumn('incoming', 'À recevoir (article)', ExportColumn::QUANTITY, 13, full: true),
            new ExportColumn('quarantine', 'Quarantaine', ExportColumn::QUANTITY, 13, full: true),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->selectFilter('warehouse', 'Entrepôt', $filters['warehouse'], $this->warehouses($organization)),
            $this->selectFilter('brand', 'Marque', $filters['brand'], $organization->brands()->orderBy('name')->pluck('name', 'id')->all()),
            $this->selectFilter('category', 'Catégorie', $filters['category'], $organization->categories()->orderBy('name')->pluck('name', 'id')->all()),
            $this->selectFilter('availability', 'Disponibilité', $filters['availability'], self::AVAILABILITY),
            $this->inputFilter('search', 'Recherche', $filters['search']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $warehouses = $this->warehouses($organization);
        $selected = $filters['warehouse'] === null ? array_keys($warehouses) : [$filters['warehouse']];
        $variants = $this->query->variants($organization, $filters)
            ->with(['product:id,name,brand_id,default_category_id', 'product.brand:id,name', 'product.defaultCategory:id,name']);

        $records = [];
        $variants->orderBy('id')->chunk(500, function ($chunk) use ($organization, $warehouses, $selected, $limit, &$records): void {
            $balances = InventoryBalance::query()
                ->where('organization_id', $organization->getKey())
                ->whereIn('product_variant_id', $chunk->pluck('id'))
                ->whereIn('warehouse_id', $selected)
                ->get(['product_variant_id', 'warehouse_id', 'on_hand', 'reserved'])
                ->groupBy('product_variant_id');
            $incoming = $this->incoming->forVariants((int) $organization->getKey(), $chunk->pluck('id')->map(fn ($id) => (int) $id)->all());
            $quarantine = app(QuarantineQuantities::class)->forVariants((int) $organization->getKey(), $chunk->pluck('id')->map(fn ($id) => (int) $id)->all());
            foreach ($chunk as $variant) {
                $first = true;
                // A warehouse holding only quarantine (no balance row yet) is listed too, at zero sellable stock.
                $rows = collect($balances[$variant->getKey()] ?? [])->values()->all();
                $covered = array_map(fn ($balance) => (int) $balance->warehouse_id, $rows);
                foreach ($quarantine[$variant->getKey()] ?? [] as $warehouseId => $held) {
                    if (! in_array((int) $warehouseId, $covered, true) && isset($warehouses[$warehouseId])) {
                        $rows[] = (object) ['warehouse_id' => (int) $warehouseId, 'on_hand' => '0', 'reserved' => '0'];
                    }
                }
                // An article with no balance anywhere is listed once at zero, as on the page.
                foreach ($rows ?: [null] as $balance) {
                    $this->within(count($records) + 1, $limit);
                    $onHand = InventoryQuantity::normalize((string) ($balance?->on_hand ?? '0'));
                    $reserved = InventoryQuantity::normalize((string) ($balance?->reserved ?? '0'));
                    $records[] = ['currency' => null, 'cells' => [
                        'product' => $variant->product->name,
                        'variant' => $variant->label,
                        'sku' => $variant->sku,
                        'reference' => $variant->reference,
                        'barcode' => $variant->barcode,
                        'brand' => $variant->product->brand?->name,
                        'category' => $variant->product->defaultCategory?->name,
                        'warehouse' => $balance === null ? '—' : $warehouses[$balance->warehouse_id],
                        'on_hand' => $onHand,
                        'reserved' => $reserved,
                        'available' => InventoryQuantity::subtract($onHand, $reserved),
                        'incoming' => $first ? ($incoming[$variant->getKey()] ?? InventoryQuantity::ZERO) : null,
                        'quarantine' => $balance === null ? InventoryQuantity::ZERO : ($quarantine[$variant->getKey()][(int) $balance->warehouse_id] ?? InventoryQuantity::ZERO),
                    ]];
                    $first = false;
                }
            }
        });
        usort($records, fn (array $a, array $b) => [$a['cells']['sku'], $a['cells']['warehouse']] <=> [$b['cells']['sku'], $b['cells']['warehouse']]);

        $facts = [['Entrepôt', $filters['warehouse'] === null ? 'Tous les entrepôts actifs' : $warehouses[$filters['warehouse']]]];
        if ($filters['brand'] !== null) {
            $facts[] = ['Marque', (string) $organization->brands()->whereKey($filters['brand'])->value('name')];
        }
        if ($filters['category'] !== null) {
            $facts[] = ['Catégorie', (string) $organization->categories()->whereKey($filters['category'])->value('name')];
        }
        if ($filters['availability'] !== null) {
            $facts[] = ['Disponibilité', self::AVAILABILITY[$filters['availability']]];
        }
        if ($filters['search'] !== null) {
            $facts[] = ['Recherche', $filters['search']];
        }

        return new ExportDataset($records, $facts, 'etat-stock-'.now()->format('Y-m-d'));
    }

    /** @return array<int, string> active warehouses */
    private function warehouses(Organization $organization): array
    {
        return $organization->warehouses()->where('status', WarehouseStatus::Active->value)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array{warehouse: ?int, brand: ?int, category: ?int, availability: ?string, search: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        $id = function (string $key, array $known) use ($input): ?int {
            $value = $this->text($input, $key);
            if ($value === null) {
                return null;
            }
            if (! ctype_digit($value) || ! array_key_exists((int) $value, $known)) {
                $this->invalid($key, 'Valeur de filtre inconnue.');
            }

            return (int) $value;
        };

        return [
            'warehouse' => $id('warehouse', $this->warehouses($organization)),
            'brand' => $id('brand', $organization->brands()->pluck('name', 'id')->all()),
            'category' => $id('category', $organization->categories()->pluck('name', 'id')->all()),
            'availability' => $this->choice($input, 'availability', array_keys(self::AVAILABILITY)),
            'search' => $this->text($input, 'search', 255),
        ];
    }
}
