<?php

namespace App\Services\Exports\Reports;

use App\Enums\InventoryMovementType;
use App\Models\InventoryMovement;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\InventoryMovementQuery;
use App\Services\Inventory\MovementSourceResolver;
use App\Support\BusinessTime;

/** Stock movements, newest first, with the filters of the movements page. */
class InventoryMovementsReport extends BaseReport
{
    private const TYPE_LABELS = [
        'opening' => 'Stock initial', 'adjustment_in' => 'Ajustement (entrée)', 'adjustment_out' => 'Ajustement (sortie)',
        'transfer_in' => 'Transfert reçu', 'transfer_out' => 'Transfert expédié', 'reservation_consumed' => 'Sortie sur vente',
        'customer_return' => 'Retour client', 'supplier_receipt' => 'Réception fournisseur',
        'supplier_receipt_reversal' => 'Annulation de réception fournisseur',
        'supplier_return' => 'Retour fournisseur',
    ];

    public function __construct(private readonly InventoryMovementQuery $query, private readonly MovementSourceResolver $sources) {}

    public function key(): string
    {
        return 'inventory_movements';
    }

    public function label(): string
    {
        return 'Mouvements de stock';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'inventory.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('type', 'Type', ExportColumn::WRAP, 20, simple: true, groupable: true),
            new ExportColumn('warehouse', 'Entrepôt', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('product', 'Produit', ExportColumn::WRAP, 32, simple: true, groupable: true),
            new ExportColumn('variant', 'Variante', ExportColumn::WRAP, 18, full: false),
            new ExportColumn('sku', 'SKU', width: 16),
            new ExportColumn('quantity', 'Quantité', ExportColumn::QUANTITY, 11, simple: true),
            new ExportColumn('before', 'Avant', ExportColumn::QUANTITY, 11),
            new ExportColumn('after', 'Après', ExportColumn::QUANTITY, 11),
            new ExportColumn('reason', 'Motif', ExportColumn::WRAP, 26),
            new ExportColumn('source', 'Source', ExportColumn::WRAP, 24),
            new ExportColumn('user', 'Utilisateur', ExportColumn::WRAP, 18),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->selectFilter('warehouse', 'Entrepôt', $filters['warehouse'], $organization->warehouses()->orderBy('name')->pluck('name', 'id')->all()),
            $this->inputFilter('search', 'Recherche', $filters['search']),
            $this->selectFilter('type', 'Type', $filters['type'], self::TYPE_LABELS),
            $this->inputFilter('from', 'Du (AAAA-MM-JJ)', $filters['from']),
            $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $filters['to']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $query = $this->query->movements($organization, $filters);
        $this->within((clone $query)->count(), $limit);

        $records = $query->with(['warehouse:id,name', 'productVariant:id,product_id,label,sku', 'productVariant.product:id,name', 'performedBy:id,name'])
            ->latest('created_at')->latest('id')->get()
            ->map(fn (InventoryMovement $movement) => ['currency' => null, 'cells' => [
                'date' => $movement->occurred_at?->toDateString() ?? $movement->created_at->copy()->setTimezone(BusinessTime::now($organization)->getTimezone())->toDateString(),
                // Every type has a label; an unknown one is shown as stored (RT-05-06).
                'type' => self::TYPE_LABELS[$type = $movement->movement_type instanceof InventoryMovementType ? $movement->movement_type->value : (string) $movement->movement_type] ?? $type,
                'warehouse' => $movement->warehouse?->name,
                'product' => $movement->productVariant?->product?->name,
                'variant' => $movement->productVariant?->label,
                'sku' => $movement->productVariant?->sku,
                'quantity' => (string) $movement->quantity,
                'before' => $movement->quantity_before === null ? null : (string) $movement->quantity_before,
                'after' => $movement->quantity_after === null ? null : (string) $movement->quantity_after,
                'reason' => $movement->reason,
                'source' => trim(($source = $this->sources->resolve($movement))['label'].' '.($source['number'] ?? '')),
                'user' => $movement->performedBy?->name,
            ]])->all();

        $facts = [['Entrepôt', $filters['warehouse'] === null ? 'Tous les entrepôts' : (string) $organization->warehouses()->whereKey($filters['warehouse'])->value('name')]];
        if ($filters['search'] !== null) {
            $facts[] = ['Recherche', $filters['search']];
        }
        if ($filters['type'] !== null) {
            $facts[] = ['Type', self::TYPE_LABELS[$filters['type']] ?? $filters['type']];
        }
        if ($filters['from'] !== null || $filters['to'] !== null) {
            $facts[] = ['Période', ($filters['from'] ?? '…').' → '.($filters['to'] ?? '…')];
        }

        return new ExportDataset($records, $facts, 'mouvements-stock-'.now()->format('Y-m-d'));
    }

    /** @return array{warehouse: ?int, search: ?string, type: ?string, product: ?int, from: ?string, to: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        $warehouse = $this->text($input, 'warehouse');
        if ($warehouse !== null && (! ctype_digit($warehouse) || ! $organization->warehouses()->whereKey((int) $warehouse)->exists())) {
            $this->invalid('warehouse', 'Entrepôt inconnu.');
        }

        $type = $this->text($input, 'type');
        if ($type !== null && InventoryMovementType::tryFrom($type) === null) {
            $this->invalid('type', 'Type inconnu.');
        }
        $dates = [];
        foreach (['from', 'to'] as $key) {
            $dates[$key] = $this->text($input, $key, 10);
            if ($dates[$key] !== null && \DateTimeImmutable::createFromFormat('!Y-m-d', $dates[$key]) === false) {
                $this->invalid($key, 'Date invalide (AAAA-MM-JJ).');
            }
        }

        $product = $this->text($input, 'product');
        if ($product !== null && (! ctype_digit($product) || ! Product::query()->where('organization_id', $organization->getKey())->whereKey((int) $product)->exists())) {
            $this->invalid('product', 'Produit inconnu.');
        }

        return ['warehouse' => $warehouse === null ? null : (int) $warehouse, 'search' => $this->text($input, 'search', 255), 'type' => $type,
            'product' => $product === null ? null : (int) $product] + $dates;
    }
}
