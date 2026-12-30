<?php

namespace App\Services\Exports\Reports;

use App\Enums\SupplierReturnStatus;
use App\Models\Organization;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;

/** PUR-07: supplier returns (RF-) - same permission and store scope as the returns screens (explicit membership), Production only. */
class SupplierReturnsReport extends BaseReport
{
    private const STATUS_LABELS = ['draft' => 'Brouillon', 'shipped' => 'Expédié', 'cancelled' => 'Abandonné'];

    public function key(): string
    {
        return 'supplier_returns';
    }

    public function label(): string
    {
        return 'Retours fournisseurs';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organization, 'procurement.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        return [
            new ExportColumn('number', 'N° retour', width: 14, simple: true),
            new ExportColumn('date', 'Date', ExportColumn::DATE, 12, simple: true, groupable: true),
            new ExportColumn('status', 'Statut', width: 12, simple: true, groupable: true),
            new ExportColumn('supplier', 'Fournisseur', ExportColumn::WRAP, 26, simple: true, groupable: true),
            new ExportColumn('order', 'Commande', width: 16, groupable: true),
            new ExportColumn('warehouse', 'Entrepôt', ExportColumn::WRAP, 18, groupable: true),
            new ExportColumn('lines', 'Lignes', ExportColumn::INTEGER, 8, summable: true),
            new ExportColumn('quantity', 'Quantité', ExportColumn::QUANTITY, 11, simple: true, summable: true),
            new ExportColumn('credited', 'Quantité créditée', ExportColumn::QUANTITY, 13, simple: true, summable: true),
            new ExportColumn('shipped_at', 'Expédié le', ExportColumn::DATE, 12),
            new ExportColumn('shipped_by', 'Expédié par', ExportColumn::WRAP, 18),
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
        $stores = app(SupplierInvoiceStoreAccess::class)->visibleStoreIds($user, $organization);
        $query = SupplierReturn::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())
            ->whereIn('store_id', $stores)
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['supplier_id'], fn (Builder $query, int $supplier) => $query->where('supplier_id', $supplier))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->whereDate('return_date', '>=', $from))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->whereDate('return_date', '<=', $to));
        $this->within((clone $query)->count(), $limit);

        $returns = $query->with(['supplier:id,name', 'purchaseOrder:id,purchase_order_number', 'warehouse:id,name', 'shippedBy:id,name'])
            ->orderByDesc('return_date')->orderByDesc('id')->get();
        $lines = SupplierReturnLine::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())
            ->whereIn('supplier_return_id', $returns->modelKeys())->get(['supplier_return_id', 'quantity', 'credited_quantity'])->groupBy('supplier_return_id');
        $sum = fn ($rows, string $column): string => InventoryQuantity::normalize(
            collect($rows)->reduce(fn (string $total, SupplierReturnLine $line) => Decimal::add($total, (string) $line->{$column}), '0'));

        $records = $returns->map(fn (SupplierReturn $return) => ['currency' => null, 'cells' => [
            'number' => $return->return_number,
            'date' => $return->return_date->toDateString(),
            'status' => self::STATUS_LABELS[$return->status->value],
            'supplier' => $return->supplier?->name,
            'order' => $return->purchaseOrder?->purchase_order_number,
            'warehouse' => $return->warehouse?->name,
            'lines' => count($lines->get($return->getKey(), [])),
            'quantity' => $sum($lines->get($return->getKey(), []), 'quantity'),
            'credited' => $sum($lines->get($return->getKey(), []), 'credited_quantity'),
            'shipped_at' => $return->shipped_at?->copy()->timezone($organization->businessTimezone())->toDateString(),
            'shipped_by' => $return->shippedBy?->name,
        ], 'counted' => $return->status !== SupplierReturnStatus::Cancelled])->all();

        $facts = [['Statut', $filters['status'] === null ? 'Tous' : self::STATUS_LABELS[$filters['status']]]];
        if ($filters['from'] !== null || $filters['to'] !== null) {
            $facts[] = ['Période', ($filters['from'] ?? '…').' → '.($filters['to'] ?? '…')];
        }

        return new ExportDataset($records, $facts, 'retours-fournisseurs-'.now()->format('Y-m-d'),
            notes: ['Les retours abandonnés sont listés mais ne sont pas additionnés.']);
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
