<?php

namespace App\Services\Inventory\Valuation;

use App\Enums\InventoryValuationEntryType;
use App\Enums\SupplierInvoiceCostNature;
use App\Enums\SupplierInvoiceStatus;
use App\Models\Organization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PUR-06 T07: read side of the valuation (screens and Export Studio share these queries: export = screen).
 *
 * - rows(): one row per variant — valued / unvalued quantity, value, average — either the current state or, with
 *   `as_of`, the sum of the entries effective on or before that date. Unvalued quantities are never valued at zero: they
 *   are excluded from the value totals and counted apart.
 * - unvalued(): the "Stock non valorisé" worklist.
 * - entries(): the ledger (cost history of a variant, valuation journal).
 * - exclusions(): D-C6 — freight and expense lines of approved supplier invoices, listed and never valued.
 */
class InventoryValuationQuery
{
    /** @param array{search?: ?string, warehouse?: ?int, as_of?: ?string, only_unvalued?: bool} $filters */
    public function rows(Organization $organization, array $filters = []): Builder
    {
        $orgId = (int) $organization->getKey();
        $asOf = $filters['as_of'] ?? null;
        $source = $asOf === null
            ? DB::table('inventory_cost_states')->where('organization_id', $orgId)
                ->select(['product_variant_id', 'valued_quantity', 'unvalued_quantity', 'total_value'])
            : DB::table('inventory_valuation_entries')->where('organization_id', $orgId)->where('affects_state', true)
                ->whereDate('effective_date', '<=', $asOf)->groupBy('product_variant_id')
                ->selectRaw('product_variant_id, SUM(valued_quantity_delta) as valued_quantity, SUM(unvalued_quantity_delta) as unvalued_quantity, SUM(value_delta) as total_value');

        return DB::query()->fromSub($source, 's')
            ->join('product_variants as v', fn ($join) => $join->on('v.id', '=', 's.product_variant_id')->where('v.organization_id', $orgId))
            ->join('products as p', fn ($join) => $join->on('p.id', '=', 'v.product_id')->on('p.organization_id', '=', 'v.organization_id'))
            ->when($filters['warehouse'] ?? null, fn ($query, int $warehouse) => $query
                ->join('inventory_balances as b', fn ($join) => $join->on('b.product_variant_id', '=', 's.product_variant_id')
                    ->where('b.organization_id', $orgId)->where('b.warehouse_id', $warehouse))
                ->addSelect('b.on_hand as warehouse_on_hand'))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('v.sku', 'like', "%{$search}%")->orWhere('p.name', 'like', "%{$search}%")))
            ->when($filters['only_unvalued'] ?? false, fn ($query) => $query->where('s.unvalued_quantity', '>', 0))
            ->where(fn ($query) => $query->where('s.valued_quantity', '!=', 0)->orWhere('s.unvalued_quantity', '!=', 0)->orWhere('s.total_value', '!=', 0))
            ->orderBy('p.name')->orderBy('v.sku')
            ->addSelect(['s.product_variant_id', 's.valued_quantity', 's.unvalued_quantity', 's.total_value',
                'v.sku', 'v.label as variant', 'p.id as product_id', 'p.name as product']);
    }

    /**
     * Totals of rows() (same filters): value of valued stock only, unvalued quantity and the number of articles concerned.
     *
     * @return array{value: string, valued_quantity: string, unvalued_quantity: string, unvalued_articles: int, articles: int}
     */
    public function totals(Organization $organization, array $filters = []): array
    {
        $totals = ['value' => ValuationMath::ZERO, 'valued_quantity' => ValuationMath::ZERO, 'unvalued_quantity' => ValuationMath::ZERO, 'unvalued_articles' => 0, 'articles' => 0];
        $this->rows($organization, $filters)->orderBy('s.product_variant_id')->chunk(500, function ($rows) use (&$totals) {
            foreach ($rows as $row) {
                $unvalued = ValuationMath::round4((string) $row->unvalued_quantity);
                $totals['value'] = ValuationMath::add($totals['value'], ValuationMath::round4((string) $row->total_value));
                $totals['valued_quantity'] = ValuationMath::add($totals['valued_quantity'], ValuationMath::round4((string) $row->valued_quantity));
                $totals['unvalued_quantity'] = ValuationMath::add($totals['unvalued_quantity'], $unvalued);
                $totals['unvalued_articles'] += ValuationMath::isPositive($unvalued) ? 1 : 0;
                $totals['articles']++;
            }
        });

        return $totals;
    }

    /** Variants holding unvalued stock, with the reason of the latest unvalued inbound entry and the last entry date. */
    public function unvalued(Organization $organization, array $filters = []): Builder
    {
        $orgId = (int) $organization->getKey();
        $lastReason = DB::table('inventory_valuation_entries as e')->select('e.unvalued_reason')
            ->whereColumn('e.product_variant_id', 's.product_variant_id')->where('e.organization_id', $orgId)
            ->where('e.unvalued_quantity_delta', '>', 0)->orderByDesc('e.id')->limit(1);
        $lastDate = DB::table('inventory_valuation_entries as e')->selectRaw('MAX(e.effective_date)')
            ->whereColumn('e.product_variant_id', 's.product_variant_id')->where('e.organization_id', $orgId);

        return $this->rows($organization, ['search' => $filters['search'] ?? null, 'only_unvalued' => true])
            ->selectSub($lastReason, 'unvalued_reason')->selectSub($lastDate, 'last_entry_date');
    }

    /** @param array{product?: ?int, variant?: ?int, from?: ?string, to?: ?string, entry_type?: ?string} $filters */
    public function entries(Organization $organization, array $filters = []): Builder
    {
        $orgId = (int) $organization->getKey();

        return DB::table('inventory_valuation_entries as e')
            ->join('product_variants as v', fn ($join) => $join->on('v.id', '=', 'e.product_variant_id')->on('v.organization_id', '=', 'e.organization_id'))
            ->join('products as p', fn ($join) => $join->on('p.id', '=', 'v.product_id')->on('p.organization_id', '=', 'v.organization_id'))
            ->leftJoin('warehouses as w', fn ($join) => $join->on('w.id', '=', 'e.warehouse_id')->on('w.organization_id', '=', 'e.organization_id'))
            ->leftJoin('inventory_movements as m', fn ($join) => $join->on('m.id', '=', 'e.inventory_movement_id')->on('m.organization_id', '=', 'e.organization_id'))
            ->leftJoin('purchase_order_lines as pol', fn ($join) => $join->on('pol.id', '=', 'e.purchase_order_line_id')->on('pol.organization_id', '=', 'e.organization_id'))
            ->leftJoin('purchase_orders as po', fn ($join) => $join->on('po.id', '=', 'pol.purchase_order_id')->on('po.organization_id', '=', 'pol.organization_id'))
            ->leftJoin('supplier_invoice_lines as sil', fn ($join) => $join->on('sil.id', '=', 'e.supplier_invoice_line_id')->on('sil.organization_id', '=', 'e.organization_id'))
            ->leftJoin('supplier_invoices as si', fn ($join) => $join->on('si.id', '=', 'sil.supplier_invoice_id')->on('si.organization_id', '=', 'sil.organization_id'))
            ->leftJoin('inventory_opening_valuation_lines as ovl', fn ($join) => $join->on('ovl.id', '=', 'e.inventory_opening_valuation_line_id')->on('ovl.organization_id', '=', 'e.organization_id'))
            ->leftJoin('inventory_opening_valuations as ov', fn ($join) => $join->on('ov.id', '=', 'ovl.inventory_opening_valuation_id')->on('ov.organization_id', '=', 'ovl.organization_id'))
            ->leftJoin('users as u', 'u.id', '=', 'e.created_by_user_id')
            ->where('e.organization_id', $orgId)
            ->when($filters['product'] ?? null, fn ($query, int $product) => $query->where('v.product_id', $product))
            ->when($filters['variant'] ?? null, fn ($query, int $variant) => $query->where('e.product_variant_id', $variant))
            ->when($filters['entry_type'] ?? null, fn ($query, string $type) => $query->where('e.entry_type', $type))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->whereDate('e.effective_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->whereDate('e.effective_date', '<=', $to))
            ->orderByDesc('e.id')
            ->select(['e.id', 'e.entry_type', 'e.effective_date', 'e.cost_source', 'e.affects_state', 'e.quantity', 'e.valued_quantity_delta',
                'e.unvalued_quantity_delta', 'e.unit_cost', 'e.value_delta', 'e.expense_amount', 'e.currency_code', 'e.original_unit_cost',
                'e.exchange_rate', 'e.unvalued_reason', 'e.matched_quantity', 'e.received_unit_cost', 'e.valued_quantity_after',
                'e.unvalued_quantity_after', 'e.value_after', 'e.average_after', 'e.inventory_movement_id', 'e.reverses_entry_id',
                'm.movement_type', 'm.reference as movement_reference', 'v.id as variant_id', 'v.sku', 'v.label as variant', 'p.id as product_id',
                'p.name as product', 'w.name as warehouse', 'po.id as purchase_order_id', 'po.purchase_order_number',
                'si.id as supplier_invoice_id', 'si.internal_number as supplier_invoice_internal_number', 'si.invoice_number as supplier_invoice_number',
                'ov.id as opening_valuation_id', 'ov.valuation_number', 'u.name as user']);
    }

    /** Σ price differences charged to expense (consumed portion, reversal variances) per period — the "écarts" figure. */
    public function expenseTotal(Organization $organization, ?string $from, ?string $to): string
    {
        $rows = DB::table('inventory_valuation_entries')->where('organization_id', $organization->getKey())->where('expense_amount', '!=', 0)
            ->when($from, fn ($query, string $date) => $query->whereDate('effective_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->whereDate('effective_date', '<=', $date))
            ->pluck('expense_amount');

        return $rows->reduce(fn (string $carry, $amount) => ValuationMath::add($carry, ValuationMath::round4((string) $amount)), ValuationMath::ZERO);
    }

    /**
     * D-C6 exclusions: amounts of approved supplier invoices that are never valued in stock (expense lines), plus the
     * freight of purchase orders ordered in the period.
     */
    public function exclusions(Organization $organization, ?string $from, ?string $to): array
    {
        $orgId = (int) $organization->getKey();
        $expenseLines = DB::table('supplier_invoice_lines as l')
            ->join('supplier_invoices as i', fn ($join) => $join->on('i.id', '=', 'l.supplier_invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $orgId)->where('i.status', SupplierInvoiceStatus::Approved->value)
            ->where('l.cost_nature', SupplierInvoiceCostNature::Expense->value)
            ->when($from, fn ($query, string $date) => $query->whereDate('i.invoice_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->whereDate('i.invoice_date', '<=', $date))
            ->orderBy('i.invoice_date')->orderBy('l.id')
            ->get(['i.id as supplier_invoice_id', 'i.internal_number', 'i.invoice_number', 'i.invoice_date', 'i.currency_code', 'l.description', 'l.line_ht']);
        $freight = DB::table('purchase_orders')->where('organization_id', $orgId)->where('freight_ht', '>', 0)->whereNotNull('ordered_at')
            ->when($from, fn ($query, string $date) => $query->whereDate('order_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->whereDate('order_date', '<=', $date))
            ->orderBy('order_date')->orderBy('id')
            ->get(['id', 'purchase_order_number', 'order_date', 'currency_code', 'freight_ht']);

        return ['expense_lines' => $expenseLines->all(), 'freight' => $freight->all()];
    }

    /** @return list<string> */
    public static function entryTypes(): array
    {
        return array_map(fn (InventoryValuationEntryType $type) => $type->value, InventoryValuationEntryType::cases());
    }
}
