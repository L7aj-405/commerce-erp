<?php

namespace App\Services\Inventory\Counts;

use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * INV-01: read model of the counting sheet and of the variance / final reports, shared by the PDF and XLSX outputs. A
 * variance value is null when the cost is unknown (never zero). Callers decide blindness and cost visibility.
 */
class InventoryCountReport
{
    /**
     * Sheet rows. The blind version carries no quantity at all.
     *
     * @return list<array<string, ?string>>
     */
    public function sheet(InventoryCountSession $session, bool $blind): array
    {
        return $this->lines($session)->map(function (InventoryCountLine $line) use ($blind) {
            $row = $this->article($line);
            if (! $blind) {
                $row['theoretical'] = InventoryQuantity::subtract($line->snapshot_on_hand, $line->snapshot_in_transit);
                $row['quarantine'] = InventoryQuantity::normalize($line->snapshot_quarantine);
            }

            return $row;
        })->all();
    }

    /**
     * Variance rows (every line with a computed variance, or only the non-zero ones) and the session totals.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, counters: list<string>}
     */
    public function variance(InventoryCountSession $session, bool $costs, bool $onlyVariance = false): array
    {
        $lines = $this->lines($session);
        $counters = $this->counters($session);
        $approvers = $this->approvers($session);
        $rows = [];
        $all = [];
        $net = $plus = $minus = InventoryQuantity::ZERO;
        $value = ValuationMath::ZERO;
        $unknown = $withVariance = 0;
        foreach ($lines as $line) {
            $names = $counters[$line->getKey()] ?? [];
            $all = [...$all, ...$names];
            $variance = $line->variance_quantity;
            if ($variance === null) {
                continue;
            }
            $zero = InventoryQuantity::compare($variance, InventoryQuantity::ZERO) === 0;
            if (! $zero) {
                $withVariance++;
                $net = InventoryQuantity::add($net, $variance);
                if (str_starts_with((string) $variance, '-')) {
                    $minus = InventoryQuantity::add($minus, $variance);
                } else {
                    $plus = InventoryQuantity::add($plus, $variance);
                }
                if ($line->variance_value === null) {
                    $unknown++;
                } else {
                    $value = ValuationMath::add($value, (string) $line->variance_value);
                }
            } elseif ($onlyVariance) {
                continue;
            }
            $row = $this->article($line) + [
                'expected' => (string) $line->expected_quantity,
                'counted' => (string) $line->counted_quantity,
                'variance' => (string) $variance,
                'quarantine' => InventoryQuantity::normalize($line->snapshot_quarantine),
                'status' => $line->status->value,
                'approvals_required' => (int) $line->approvals_required,
                'counters' => implode(', ', $names),
                'approvers' => implode(', ', $approvers[$line->getKey()] ?? []),
                'movement_id' => $line->posted_movement_id === null ? null : (string) $line->posted_movement_id,
            ];
            if ($costs) {
                $row['unit_cost'] = $line->variance_unit_cost === null ? null : (string) $line->variance_unit_cost;
                $row['value'] = $line->variance_value === null ? null : (string) $line->variance_value;
            }
            $rows[] = $row;
        }
        $totals = [
            'lines' => $lines->count(),
            'variance_lines' => $withVariance,
            'net_quantity' => $net,
            'positive_quantity' => $plus,
            'negative_quantity' => $minus,
        ];
        if ($costs) {
            $totals['known_value'] = $value;
            $totals['unknown_value_lines'] = $unknown;
        }

        return ['rows' => $rows, 'totals' => $totals, 'counters' => array_values(array_unique($all))];
    }

    private function lines(InventoryCountSession $session): \Illuminate\Database\Eloquent\Collection
    {
        return InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $session->organization_id)
            ->where('inventory_count_session_id', $session->getKey())
            ->with(['productVariant' => fn ($query) => $query->withoutGlobalScopes(), 'productVariant.product' => fn ($query) => $query->withoutGlobalScopes()])
            ->orderBy('id')->get()
            ->sortBy(fn (InventoryCountLine $line) => mb_strtolower(($line->productVariant?->product?->name ?? '').'|'.($line->productVariant?->label ?? '')))
            ->values();
    }

    /** @return array<string, ?string> */
    private function article(InventoryCountLine $line): array
    {
        $variant = $line->productVariant;

        return [
            'sku' => $variant?->sku,
            'reference' => $variant?->reference,
            'barcode' => $variant?->barcode,
            'product' => $variant?->product?->name,
            'variant' => $variant?->label,
        ];
    }

    /** @return array<int, list<string>> line id => names of the counters of its current round */
    private function counters(InventoryCountSession $session): array
    {
        return $this->names(DB::table('inventory_count_entries as x')
            ->join('inventory_count_lines as l', fn ($join) => $join->on('l.id', '=', 'x.inventory_count_line_id')->on('l.round', '=', 'x.round'))
            ->join('users as u', 'u.id', '=', 'x.counted_by_user_id')
            ->where('l.inventory_count_session_id', $session->getKey())->where('x.organization_id', $session->organization_id)
            ->whereNull('x.voids_entry_id')->orderBy('x.id')->get(['l.id as line_id', 'u.name']));
    }

    /** @return array<int, list<string>> line id => approvers of its current round, in level order */
    private function approvers(InventoryCountSession $session): array
    {
        return $this->names(DB::table('inventory_count_approvals as a')
            ->join('inventory_count_lines as l', fn ($join) => $join->on('l.id', '=', 'a.inventory_count_line_id')->on('l.round', '=', 'a.round'))
            ->join('users as u', 'u.id', '=', 'a.approved_by_user_id')
            ->where('l.inventory_count_session_id', $session->getKey())->where('a.organization_id', $session->organization_id)
            ->orderBy('a.level')->get(['l.id as line_id', 'u.name']));
    }

    /** @return array<int, list<string>> */
    private function names(Collection $rows): array
    {
        return $rows->groupBy('line_id')->map(fn ($group) => $group->pluck('name')->unique()->values()->all())->all();
    }
}
