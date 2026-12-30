<?php

namespace App\Services\Exports\Reports;

use App\Enums\InventoryCountStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportColumn;
use App\Services\Exports\ExportDataset;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * INV-02: lines of posted and closed count sessions of a date range. Same visibility as the count screens: blind sessions
 * only for members who manage or approve counts; values only with product_cost.view; an unknown value stays empty.
 */
class InventoryCountVariancesReport extends BaseReport
{
    public function key(): string
    {
        return 'inventory_count_variances';
    }

    public function label(): string
    {
        return 'Écarts d’inventaires physiques';
    }

    public function allows(User $user, Organization $organization): bool
    {
        return ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organization, 'inventory.counts.view');
    }

    public function columns(User $user, Organization $organization): array
    {
        $columns = [
            new ExportColumn('session', 'Inventaire', width: 16, simple: true),
            new ExportColumn('count_date', 'Date de comptage', ExportColumn::DATE, 12, simple: true),
            new ExportColumn('warehouse', 'Entrepôt', width: 16, simple: true),
            new ExportColumn('sku', 'SKU', width: 16, simple: true),
            new ExportColumn('reference', 'Référence', width: 14),
            new ExportColumn('designation', 'Désignation', ExportColumn::WRAP, 30, simple: true),
            new ExportColumn('brand', 'Marque', width: 14, full: false),
            new ExportColumn('expected', 'Attendu', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('counted', 'Compté', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('variance', 'Écart', ExportColumn::QUANTITY, 12, simple: true, summable: true),
            new ExportColumn('approvers', 'Approbateurs', ExportColumn::WRAP, 22),
            new ExportColumn('movement', 'Mouvement comptabilisé', width: 14),
        ];
        if ($user->hasPermission($organization, 'product_cost.view')) {
            $columns[] = new ExportColumn('variance_value', 'Valeur de l’écart', ExportColumn::MONEY, 14, simple: true);
        }

        return $columns;
    }

    public function filters(User $user, Organization $organization, array $input): array
    {
        $filters = $this->validated($organization, $input);

        return [
            $this->inputFilter('from', 'Du (AAAA-MM-JJ)', $filters['from']),
            $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $filters['to']),
            $this->selectFilter('warehouse', 'Entrepôt', $filters['warehouse'], $organization->warehouses()->orderBy('name')->pluck('name', 'id')->all()),
            $this->selectFilter('lines', 'Lignes', $filters['lines'], ['variances' => 'Écarts uniquement', 'all' => 'Toutes les lignes']),
        ];
    }

    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset
    {
        $filters = $this->validated($organization, $input);
        $seesBlind = $user->hasPermission($organization, 'inventory.counts.manage') || $user->hasPermission($organization, 'inventory.counts.approve');
        $query = DB::table('inventory_count_lines as l')
            ->join('inventory_count_sessions as s', fn ($join) => $join->on('s.id', '=', 'l.inventory_count_session_id')->on('s.organization_id', '=', 'l.organization_id'))
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->join('product_variants as v', 'v.id', '=', 'l.product_variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->where('s.organization_id', $organization->getKey())
            ->whereIn('s.status', [InventoryCountStatus::Posted->value, InventoryCountStatus::Closed->value])
            ->whereDate('s.count_date', '>=', $filters['from'])->whereDate('s.count_date', '<=', $filters['to'])
            ->when(! $seesBlind, fn (Builder $q) => $q->where('s.blind', false))
            ->when($filters['warehouse'] !== null, fn (Builder $q) => $q->where('s.warehouse_id', $filters['warehouse']))
            ->when($filters['lines'] === 'variances', fn (Builder $q) => $q->where('l.variance_quantity', '!=', 0));
        $this->within((clone $query)->count(), $limit);
        $rows = $query->orderBy('s.count_date')->orderBy('s.id')->orderBy('v.sku')->orderBy('l.id')
            ->get(['l.id', 'l.round', 'l.expected_quantity', 'l.counted_quantity', 'l.variance_quantity', 'l.variance_value', 'l.posted_movement_id',
                's.session_number', 's.count_date', 'w.name as warehouse', 'v.sku', 'v.reference', 'v.label', 'p.name', 'b.name as brand']);

        $approvers = [];
        foreach ($rows->pluck('id')->chunk(500) as $ids) {
            DB::table('inventory_count_approvals as a')->join('users as u', 'u.id', '=', 'a.approved_by_user_id')
                ->where('a.organization_id', $organization->getKey())->whereIn('a.inventory_count_line_id', $ids->all())->orderBy('a.level')
                ->get(['a.inventory_count_line_id', 'a.round', 'u.name'])
                ->each(function (object $approval) use (&$approvers) {
                    $approvers[$approval->inventory_count_line_id.':'.$approval->round][] = $approval->name;
                });
        }

        $quantity = fn ($value) => $value === null ? null : InventoryQuantity::normalize((string) $value);
        $records = $rows->map(fn (object $row) => ['currency' => null, 'cells' => [
            'session' => $row->session_number,
            'count_date' => substr((string) $row->count_date, 0, 10),
            'warehouse' => $row->warehouse,
            'sku' => $row->sku,
            'reference' => $row->reference,
            'designation' => trim($row->name.($row->label ? ' — '.$row->label : '')),
            'brand' => $row->brand,
            'expected' => $quantity($row->expected_quantity),
            'counted' => $quantity($row->counted_quantity),
            'variance' => $quantity($row->variance_quantity),
            'approvers' => implode(', ', $approvers[$row->id.':'.$row->round] ?? []),
            'movement' => $row->posted_movement_id === null ? null : '#'.$row->posted_movement_id,
            'variance_value' => $row->variance_value === null ? null : ValuationMath::round4((string) $row->variance_value),
        ]])->all();

        return new ExportDataset($records, [['Devise', InventoryCostEngine::baseCurrency()], ['Période', "{$filters['from']} — {$filters['to']}"]],
            "ecarts-inventaires-{$filters['from']}-{$filters['to']}", notes: ['Une valeur d’écart vide est inconnue (jamais zéro).']);
    }

    /** @return array{from: string, to: string, warehouse: ?int, lines: string} */
    private function validated(Organization $organization, array $input): array
    {
        $from = $this->date($input, 'from') ?? now()->startOfYear()->toDateString();
        $to = $this->date($input, 'to') ?? now()->toDateString();
        if ($to < $from) {
            $this->invalid('to', 'La date de fin précède la date de début.');
        }
        $warehouse = $this->text($input, 'warehouse');
        if ($warehouse !== null && (! ctype_digit($warehouse) || ! $organization->warehouses()->whereKey((int) $warehouse)->exists())) {
            $this->invalid('warehouse', 'Entrepôt inconnu.');
        }

        return ['from' => $from, 'to' => $to, 'warehouse' => $warehouse === null ? null : (int) $warehouse,
            'lines' => $this->choice($input, 'lines', ['variances', 'all']) ?? 'variances'];
    }
}
