<?php

namespace App\Services\Documents;

use App\Enums\InvoiceStatus;
use App\Models\CustomerReturnLine;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * R01 - the ONE definition of how received returns relate to an order's invoice. Each received return line is in exactly
 * one of three states, so its effect is never counted twice:
 *
 *   credited  an issued credit note covers it;
 *   netted    an invoice bills the retained quantity instead (no invoice existed when it was received, or the returned
 *             line is not on the effective invoice): the next invoice excludes it, the effective one already did;
 *   awaiting  its units are billed on the effective issued invoice and no credit note exists yet: financial processing
 *             must issue one (R04).
 *
 * A full invoice therefore states, per order line, quantity and amounts minus the netted returns. Amounts are exact
 * differences of the stored snapshots (the return amounts absorb their rounding residual), never recomputed.
 */
class InvoiceCoverage
{
    public const AMOUNTS = ['subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax'];

    public function effectiveInvoice(SalesOrder $order): ?Invoice
    {
        return Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())
            ->where('scope', Invoice::SCOPE_FULL)->where('status', InvoiceStatus::Issued->value)->latest('version')->with('lines:id,invoice_id,sales_order_line_id,quantity')->first();
    }

    /**
     * Received return lines of the order without an issued credit note.
     *
     * @return Collection<int, CustomerReturnLine>
     */
    private function uncredited(SalesOrder $order, bool $lock): Collection
    {
        return CustomerReturnLine::query()->where('organization_id', $order->organization_id)
            ->whereHas('customerReturn', fn ($query) => $query->where('sales_order_id', $order->getKey())->where('status', 'received'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('credit_note_lines')
                ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_lines.credit_note_id')
                ->whereColumn('credit_note_lines.customer_return_line_id', 'customer_return_lines.id')
                ->where('credit_notes.status', 'issued'))
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
    }

    /**
     * `awaiting`: need a credit note against the effective invoice. `netted`: excluded from the next invoice.
     *
     * @return array{netted: Collection<int, CustomerReturnLine>, awaiting: Collection<int, CustomerReturnLine>}
     */
    public function returns(SalesOrder $order, ?Invoice $effective = null, bool $lock = false): array
    {
        $effective ??= $this->effectiveInvoice($order);
        $billed = $effective ? $effective->lines->pluck('sales_order_line_id')->map(fn ($id) => (int) $id)->all() : [];
        // CP-06: a line attributed to a partial / consolidated invoice line always awaits its credit note on that invoice.
        [$awaiting, $netted] = $this->uncredited($order, $lock)->partition(fn (CustomerReturnLine $line) => $line->invoice_line_id !== null || ($effective !== null
            && (int) $line->netted_invoice_id !== (int) $effective->getKey()
            && in_array((int) $line->sales_order_line_id, $billed, true)));

        return ['netted' => $netted->values(), 'awaiting' => $awaiting->values()];
    }

    /**
     * The lines a full invoice of the order states now: retained quantity and amounts, keyed by order line id. Lines
     * with nothing retained are absent.
     *
     * @param  Collection<int, SalesOrderLine>  $orderLines
     * @param  Collection<int, CustomerReturnLine>  $netted
     * @return array<int, array<string, string>>
     */
    public function retainedLines(Collection $orderLines, Collection $netted): array
    {
        $byLine = $netted->groupBy('sales_order_line_id');
        $retained = [];
        foreach ($orderLines as $source) {
            $returns = $byLine->get($source->getKey()) ?? collect();
            $values = [];
            foreach (['quantity', ...self::AMOUNTS] as $field) {
                $values[$field] = Decimal::subtract($source->{$field}, $returns->reduce(
                    fn (string $sum, CustomerReturnLine $line) => Decimal::add($sum, $line->{$field}), '0.0000'));
            }
            if ($returns->isEmpty() || Decimal::compare($values['quantity'], '0') > 0) {
                $retained[(int) $source->getKey()] = $values;
            }
        }

        return $retained;
    }

    /**
     * Order header totals minus the netted returns.
     *
     * @param  Collection<int, CustomerReturnLine>  $netted
     * @return array<string, string>
     */
    public function retainedTotals(SalesOrder $order, Collection $netted): array
    {
        $totals = [];
        foreach (['subtotal_excl_tax' => 'subtotal_excl_tax', 'discount_total' => 'discount_amount', 'tax_total' => 'tax_amount', 'total_incl_tax' => 'total_incl_tax'] as $header => $field) {
            $totals[$header] = Decimal::subtract($order->{$header}, $netted->reduce(
                fn (string $sum, CustomerReturnLine $line) => Decimal::add($sum, $line->{$field}), '0.0000'));
        }

        return $totals;
    }

    /**
     * The immutable snapshot stored on the invoice; null when nothing is netted.
     *
     * @param  Collection<int, CustomerReturnLine>  $netted
     * @return list<array<string, mixed>>|null
     */
    public function snapshot(Collection $netted): ?array
    {
        if ($netted->isEmpty()) {
            return null;
        }
        $netted->loadMissing('customerReturn.salesOrder:id,order_number');

        // Immutable references: the original order and the received return document each line comes from.
        return $netted->sortBy('id')->map(fn (CustomerReturnLine $line) => [
            'customer_return_line_id' => (int) $line->id, 'sales_order_line_id' => (int) $line->sales_order_line_id,
            'quantity' => $line->quantity, 'total_incl_tax' => $line->total_incl_tax,
            'customer_return_id' => (int) $line->customer_return_id,
            'return_number' => $line->customerReturn?->return_number,
            'received_at' => $line->customerReturn?->received_at?->toIso8601String(),
            'sales_order_number' => $line->customerReturn?->salesOrder?->order_number,
        ])->values()->all();
    }

    /** True when the effective invoice still states exactly what a new full invoice would (nothing new to bill). */
    public function representsCurrentOrder(Invoice $invoice, SalesOrder $order): bool
    {
        $netted = $this->returns($order, $invoice)['netted'];
        $expected = $this->retainedLines($order->lines, $netted);
        $actual = $invoice->lines->pluck('quantity', 'sales_order_line_id');
        // Without any netting the previous rule applies unchanged (same order lines), so a historical correction whose
        // quantities differ from the order is not suddenly reported as outdated.
        $quantitiesMatter = $netted->isNotEmpty() || ! empty($invoice->netted_returns);

        return $actual->count() === count($expected)
            && collect($expected)->every(fn (array $values, int $lineId) => $actual->has($lineId)
                && (! $quantitiesMatter || Decimal::compare($actual[$lineId], $values['quantity']) === 0));
    }
}
