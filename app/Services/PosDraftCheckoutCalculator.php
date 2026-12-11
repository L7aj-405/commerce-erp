<?php

namespace App\Services;

use App\Enums\SalesOrderDiscountType;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Promotions\DiscountAllocator;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Authoritative POS checkout financials.
 *
 * The draft's persisted line snapshots (HT / discount / tax) are the base. On top
 * of them the POS applies an optional order-level global discount (allocated
 * across taxable lines BEFORE tax) and an optional shipping fee. `breakdown()`
 * simulates exactly what `CreatePosSaleAction` will persist at confirmation, so
 * the preview total and the final charged total always agree.
 */
class PosDraftCheckoutCalculator
{
    public function __construct(private readonly SalesLineCalculator $lineCalculator) {}

    /** @return array<string, mixed> */
    public function summary(SalesOrder $order): array
    {
        $breakdown = $this->breakdown($order);

        return [
            'merchandise_total' => $order->total_incl_tax,
            'subtotal_excl_tax' => $breakdown['gross_excl_tax'],
            'line_discount_total' => $breakdown['item_discount_total'],
            'promotion_discount_total' => $breakdown['promotion_discount_total'],
            'manual_line_discount_total' => Decimal::subtract($breakdown['item_discount_total'], $breakdown['promotion_discount_total']),
            'total_savings' => Decimal::add(Decimal::add($breakdown['item_discount_total'], $breakdown['global_discount_amount']), $breakdown['cart_promotion_amount']),
            'cart_promotion_amount' => $breakdown['cart_promotion_amount'],
            'cart_promotion_name' => $breakdown['cart_promotion_amount'] === '0.0000' ? null : $order->cart_promotion_name,
            'global_discount_type' => (string) ($order->pos_global_discount_type ?? 'none'),
            'global_discount_value' => Decimal::normalize((string) ($order->pos_global_discount_value ?? '0')),
            'global_discount_amount' => $breakdown['global_discount_amount'],
            'net_excl_tax' => $breakdown['net_excl_tax'],
            'tax_total' => $breakdown['tax_total'],
            'shipping_fee' => $breakdown['shipping_fee'],
            'total' => $breakdown['total_incl_tax'],
        ];
    }

    /**
     * The exact financial result the confirmation step will persist.
     *
     * @return array{gross_excl_tax:string, item_discount_total:string, global_discount_amount:string, net_excl_tax:string, tax_total:string, shipping_fee:string, total_incl_tax:string}
     */
    public function breakdown(SalesOrder $order): array
    {
        $order->loadMissing('lines');

        $gross = '0.0000';
        $itemDiscount = '0.0000';
        $promotionDiscount = '0.0000';
        foreach ($order->lines as $line) {
            $gross = Decimal::add($gross, $line->subtotal_excl_tax);
            $itemDiscount = Decimal::add($itemDiscount, $line->discount_amount);
            $promotionDiscount = Decimal::add($promotionDiscount, $this->promotionDiscount($line));
        }
        $cartShares = $this->cartPromotionShares($order, $order->lines->values());
        $cartPromotion = array_reduce($cartShares, fn (string $carry, string $share) => Decimal::add($carry, $share), '0.0000');
        $globalDiscount = $this->globalDiscountAmount($order, $cartPromotion);
        $globalDiscount = $this->globalDiscountAmount($order);

        $net = '0.0000';
        $tax = '0.0000';
        foreach ($this->distributedLineDiscounts($order) as $item) {
            /** @var SalesOrderLine $line */
            $line = $item['line'];
            $calculated = $this->lineCalculator->calculate(
                $line->quantity,
                $line->unit_price_excl_tax,
                $line->tax_rate,
                SalesOrderDiscountType::from($item['discount_type']),
                $item['discount_value'],
                true,
                $item['promotion_discount'],
            );
            $net = Decimal::add($net, $calculated['taxable_amount']);
            $tax = Decimal::add($tax, $calculated['tax_amount']);
        }

        $shipping = Decimal::normalize((string) ($order->pos_shipping_fee ?? '0'));

        return [
            'gross_excl_tax' => $gross,
            'item_discount_total' => $itemDiscount,
            'promotion_discount_total' => $promotionDiscount,
            'cart_promotion_amount' => $cartPromotion,
            'global_discount_amount' => $globalDiscount,
            'net_excl_tax' => $net,
            'tax_total' => $tax,
            'shipping_fee' => $shipping,
            'total_incl_tax' => Decimal::add(Decimal::add($net, $tax), $shipping),
        ];
    }

    /** @return array<int, array{line: SalesOrderLine, discount_type: string, discount_value: string, promotion_discount: string}> */
    public function distributedLineDiscounts(SalesOrder $order): array
    {
        $order->loadMissing('lines');
        $lines = $order->lines->values();
        if ($lines->isEmpty()) {
            return [];
        }

        $cartShares = $this->cartPromotionShares($order, $lines);
        $cartTotal = array_reduce($cartShares, fn (string $carry, string $share) => Decimal::add($carry, $share), '0.0000');
        $manualDiscount = $this->globalDiscountAmount($order, $cartTotal);
        if (Decimal::compare($manualDiscount, '0.0000') === 0 && Decimal::compare($cartTotal, '0.0000') === 0) {
            return $lines->map(fn (SalesOrderLine $line) => [
                'line' => $line,
                'discount_type' => $line->discount_type->value,
                'discount_value' => $line->discount_value,
                'promotion_discount' => $this->promotionDiscount($line),
            ])->all();
        }

        $base = Decimal::subtract($this->netExclTaxBase($order), $cartTotal);
        if (Decimal::compare($manualDiscount, '0.0000') > 0 && Decimal::compare($base, '0.0000') <= 0) {
            throw ValidationException::withMessages([
                'discount' => 'La remise globale nécessite au moins une ligne positive dans le panier.',
            ]);
        }

        // 1) the manual cart discount, on what each line still holds once the basket promotion is taken off
        $remainders = $lines->map(fn (SalesOrderLine $line, int $i) => Decimal::subtract($line->taxable_amount, $cartShares[$i]))->all();
        $manualShares = DiscountAllocator::allocate($remainders, $manualDiscount);

        $result = [];
        foreach ($lines as $i => $line) {
            $newDiscount = Decimal::add(Decimal::add($line->discount_amount, $cartShares[$i]), $manualShares[$i]);
            if (Decimal::compare($newDiscount, $line->subtotal_excl_tax) > 0) {
                $newDiscount = $line->subtotal_excl_tax;
            }
            $promotion = $this->promotionDiscount($line);
            $result[] = [
                'line' => $line,
                'discount_type' => SalesOrderDiscountType::Fixed->value,
                // The allocation works on TOTAL line discounts (promotion included). Callers hand the
                // value to SalesLineCalculator together with the promotion part, so expose the MANUAL
                // value (total minus promotion) and the promotion separately — the line total is unchanged.
                'discount_value' => Decimal::subtract($newDiscount, $promotion),
                'promotion_discount' => $promotion,
            ];
        }

        return $result;
    }

    /**
     * The basket promotion's share of each line (HT), in line order: the stored campaigns (sync-ed by
     * CartPromotionService on every cart change) allocated over the lines each one targets. Zero once the
     * discount has been baked into the lines at checkout, so it can never be taken twice.
     *
     * @param  Collection<int, SalesOrderLine>  $lines
     * @return list<string>
     */
    public function cartPromotionShares(SalesOrder $order, $lines): array
    {
        $shares = array_fill(0, $lines->count(), '0.0000');
        $snapshot = $order->cart_promotion_snapshot;
        if (! is_array($snapshot) || ($snapshot['baked'] ?? false) || Decimal::compare((string) ($order->cart_promotion_amount ?? '0'), '0') <= 0) {
            return $shares;
        }

        $ids = $lines->map(fn (SalesOrderLine $line) => (int) $line->getKey())->all();
        foreach ($snapshot['campaigns'] ?? [] as $campaign) {
            if (isset($campaign['shares']) && is_array($campaign['shares'])) {
                // The exact per-line shares computed when the cart last changed, bounded by what each line still holds.
                foreach ($lines as $i => $line) {
                    $share = Decimal::normalize((string) ($campaign['shares'][(string) $line->getKey()] ?? '0'));
                    $room = Decimal::subtract($line->taxable_amount, $shares[$i]);
                    $shares[$i] = Decimal::add($shares[$i], Decimal::compare($share, $room) > 0 ? $room : $share);
                }

                continue;
            }
            $capacities = [];
            foreach ($lines as $i => $line) {
                $eligible = in_array((int) $line->getKey(), array_map('intval', $campaign['line_ids'] ?? []), true) && ! $line->is_bonus;
                $capacities[$i] = $eligible ? Decimal::subtract($line->taxable_amount, $shares[$i]) : '0.0000';
            }
            foreach (DiscountAllocator::allocate($capacities, Decimal::normalize((string) ($campaign['amount'] ?? '0'))) as $i => $share) {
                $shares[$i] = Decimal::add($shares[$i], $share);
            }
        }
        unset($ids);

        return $shares;
    }

    private function promotionDiscount(SalesOrderLine $line): string
    {
        return Decimal::normalize((string) ($line->promotion_discount_amount ?? '0'));
    }

    /**
     * The order-level global discount, expressed as an absolute HT amount.
     * A percentage is taken off the net HT base (line subtotals minus per-line
     * discounts) so it behaves like the fixed amount and never over-discounts tax.
     */
    private function globalDiscountAmount(SalesOrder $order, string $cartPromotion = '0.0000'): string
    {
        $type = SalesOrderDiscountType::tryFrom((string) ($order->pos_global_discount_type ?? 'none')) ?? SalesOrderDiscountType::None;
        $value = Decimal::normalize((string) ($order->pos_global_discount_value ?? '0'));
        $base = Decimal::subtract($this->netExclTaxBase($order), $cartPromotion);

        return match ($type) {
            SalesOrderDiscountType::None => '0.0000',
            SalesOrderDiscountType::Fixed => $this->bounded($value, $base),
            SalesOrderDiscountType::Percentage => $this->bounded(Decimal::percentage($base, $value), $base),
        };
    }

    private function netExclTaxBase(SalesOrder $order): string
    {
        $order->loadMissing('lines');

        return $order->lines->reduce(
            fn (string $carry, SalesOrderLine $line) => Decimal::add($carry, $line->taxable_amount),
            '0.0000',
        );
    }

    private function bounded(string $value, string $max): string
    {
        if (Decimal::compare($value, '0.0000') < 0) {
            return '0.0000';
        }

        return Decimal::compare($value, $max) > 0 ? $max : $value;
    }
}
