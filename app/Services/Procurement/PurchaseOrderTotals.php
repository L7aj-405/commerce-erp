<?php

namespace App\Services\Procurement;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * PUR-03 T02: purchase-order line and header totals, exact decimals at scale 4 (half-up at each line).
 *
 *   gross line     = quantity × unit_price
 *   line_total_ht  = gross − gross × discount_rate / 100
 *   line tax       = line_total_ht × tax_rate / 100        (tax_rate NULL counts as 0)
 *   subtotal_ht    = Σ gross;  discount_total = Σ (gross − line_total_ht);  tax_total = Σ line tax
 *   total_ttc      = Σ line_total_ht + freight_ht + tax_total
 *
 * Freight is a separate, untaxed header amount (a taxed freight is entered as a line). While any line has no price, the
 * header totals stay NULL ("non chiffré"): an approval threshold then always applies (T03). Cancelled-short quantities
 * are still ordered quantities: totals describe the commitment as placed.
 */
class PurchaseOrderTotals
{
    /** @return array{line_total_ht: ?string, tax: ?string, gross: ?string} */
    public function line(PurchaseOrderLine $line): array
    {
        if ($line->unit_price === null) {
            return ['line_total_ht' => null, 'tax' => null, 'gross' => null];
        }
        $gross = Decimal::multiply((string) $line->quantity, (string) $line->unit_price);
        $net = Decimal::subtract($gross, Decimal::percentage($gross, (string) ($line->discount_rate ?? '0')));
        $tax = Decimal::percentage($net, (string) ($line->tax_rate ?? '0'));

        return ['line_total_ht' => $net, 'tax' => $tax, 'gross' => $gross];
    }

    /**
     * Recomputes and stores every line total and the header totals. The caller holds the purchase-order and line locks.
     *
     * @param  Collection<int, PurchaseOrderLine>  $lines
     */
    public function apply(PurchaseOrder $purchaseOrder, Collection $lines): void
    {
        $subtotal = '0.0000';
        $discount = '0.0000';
        $tax = '0.0000';
        $net = '0.0000';
        $priced = true;
        foreach ($lines as $line) {
            $values = $this->line($line);
            $line->line_total_ht = $values['line_total_ht'];
            if ($line->isDirty()) {
                $line->save();
            }
            if ($values['line_total_ht'] === null) {
                $priced = false;

                continue;
            }
            $subtotal = Decimal::add($subtotal, $values['gross']);
            $discount = Decimal::add($discount, Decimal::subtract($values['gross'], $values['line_total_ht']));
            $tax = Decimal::add($tax, $values['tax']);
            $net = Decimal::add($net, $values['line_total_ht']);
        }

        $freight = Decimal::normalize((string) ($purchaseOrder->freight_ht ?? '0'));
        $purchaseOrder->subtotal_ht = $priced ? $subtotal : null;
        $purchaseOrder->discount_total = $priced ? $discount : null;
        $purchaseOrder->tax_total = $priced ? $tax : null;
        $purchaseOrder->total_ttc = $priced ? Decimal::add(Decimal::add($net, $freight), $tax) : null;
        if ($purchaseOrder->isDirty()) {
            $purchaseOrder->save();
        }
    }
}
