<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\ConditionLedgerQuery;
use App\Support\InventoryQuantity;
use Carbon\Carbon;

/** PUR-05 T06 (P-29): export of the condition ledger (quarantine, damaged) with its sources. */
class InventoryConditionLedgerReport extends BaseReport
{
    private const CONDITION_LABELS = ['quarantine' => 'Quarantaine', 'damaged' => 'Endommagé'];

    private const KIND_LABELS = ['received' => 'Entrée', 'released' => 'Remise en stock', 'written_off' => 'Perte', 'returned' => 'Retour fournisseur', 'reversed' => 'Annulation'];

    public function __construct(private readonly ConditionLedgerQuery $ledger) {}

    public function key(): string
    {
        return 'inventory_condition_ledger';
    }

    public function label(): string
    {
        return 'Stock hors vente (quarantaine, endommagé)';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return $user->hasPermission($organization, 'inventory.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('condition', 'État', ExportColumn::WRAP, 14, simple: true, groupable: true),
            new ExportColumn('kind', 'Opération', ExportColumn::WRAP, 16, simple: true, groupable: true),
            new ExportColumn('warehouse', 'Entrepôt', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('product', 'Produit', ExportColumn::WRAP, 32, simple: true, groupable: true),
            new ExportColumn('sku', 'SKU', width: 16),
            new ExportColumn('quantity', 'Quantité', ExportColumn::QUANTITY, 11, simple: true),
            new ExportColumn('source', 'Source', ExportColumn::WRAP, 24),
            new ExportColumn('reason', 'Motif', ExportColumn::WRAP, 26),
            new ExportColumn('user', 'Utilisateur', ExportColumn::WRAP, 18),
        ];
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->selectFilter('warehouse', 'Entrepôt', $filters['warehouse'], $organization->warehouses()->orderBy('name')->pluck('name', 'id')->all()),
            $this->selectFilter('condition', 'État', $filters['condition'], self::CONDITION_LABELS),
            $this->selectFilter('kind', 'Opération', $filters['kind'], self::KIND_LABELS),
            $this->inputFilter('search', 'Recherche', $filters['search']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $query = $this->ledger->rows($organization, $filters);
        $this->within((clone $query)->count(), $limit);

        $records = $query->get()->map(fn ($row) => ['currency' => null, 'cells' => [
            'date' => Carbon::parse($row->created_at)->toDateString(),
            'condition' => self::CONDITION_LABELS[$row->condition] ?? $row->condition,
            'kind' => self::KIND_LABELS[$row->kind] ?? $row->kind,
            'warehouse' => $row->warehouse,
            'product' => trim($row->product.($row->variant ? ' — '.$row->variant : '')),
            'sku' => $row->sku,
            'quantity' => InventoryQuantity::normalize((string) $row->quantity),
            'source' => $row->receipt_number !== null ? 'Réception '.$row->receipt_number : ($row->return_number !== null ? 'Retour '.$row->return_number : null),
            'reason' => $row->reason,
            'user' => $row->user,
        ]])->all();

        return new ExportDataset($records, [['État', $filters['condition'] === null ? 'Tous' : self::CONDITION_LABELS[$filters['condition']]]], 'stock-hors-vente-'.now()->format('Y-m-d'));
    }

    /** @return array{warehouse: ?int, condition: ?string, kind: ?string, search: ?string, from: ?string, to: ?string} */
    private function validated(Organization $organization, array $input): array
    {
        $warehouse = $this->text($input, 'warehouse');
        if ($warehouse !== null && (! ctype_digit($warehouse) || ! $organization->warehouses()->whereKey((int) $warehouse)->exists())) {
            $this->invalid('warehouse', 'Entrepôt inconnu.');
        }
        $condition = $this->text($input, 'condition');
        if ($condition !== null && ! in_array($condition, ConditionLedgerQuery::CONDITIONS, true)) {
            $this->invalid('condition', 'État inconnu.');
        }
        $kind = $this->text($input, 'kind');
        if ($kind !== null && ! in_array($kind, ConditionLedgerQuery::KINDS, true)) {
            $this->invalid('kind', 'Opération inconnue.');
        }

        $dates = [];
        foreach (['from', 'to'] as $key) {
            $dates[$key] = $this->text($input, $key, 10);
            if ($dates[$key] !== null && \DateTimeImmutable::createFromFormat('!Y-m-d', $dates[$key]) === false) {
                $this->invalid($key, 'Date invalide (AAAA-MM-JJ).');
            }
        }

        return ['warehouse' => $warehouse === null ? null : (int) $warehouse, 'condition' => $condition, 'kind' => $kind, 'search' => $this->text($input, 'search', 255)] + $dates;
    }
}
