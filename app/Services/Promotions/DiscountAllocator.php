<?php

namespace App\Services\Promotions;

use App\Support\Decimal;

/**
 * Splits one HT discount over cart lines in proportion to what each can still absorb.
 *
 * Exact decimal arithmetic, never a float: the shares always add up to the requested total (or to the
 * combined capacity when the total exceeds it), the last positive line takes the rounding remainder, and no
 * line is ever discounted below zero. Shared by the manual cart discount and basket promotions so both
 * allocate identically.
 */
final class DiscountAllocator
{
    /**
     * @param  list<string>  $capacities  what each line can still absorb (HT, taxable amount), in line order
     * @return list<string> the share of each line, same order
     */
    public static function allocate(array $capacities, string $total): array
    {
        $shares = array_fill(0, count($capacities), '0.0000');
        $positive = [];
        $base = '0.0000';
        foreach ($capacities as $i => $capacity) {
            if (Decimal::compare($capacity, '0.0000') > 0) {
                $positive[] = $i;
                $base = Decimal::add($base, $capacity);
            }
        }
        if ($positive === [] || Decimal::compare($total, '0.0000') <= 0) {
            return $shares;
        }
        if (Decimal::compare($total, $base) > 0) {
            $total = $base;
        }

        $remaining = $total;
        $last = end($positive);
        foreach ($positive as $i) {
            $share = $i === $last
                ? $remaining
                : Decimal::divide(Decimal::multiply($capacities[$i], $total), $base, 4);
            if (Decimal::compare($share, $capacities[$i]) > 0) {
                $share = $capacities[$i];
            }
            if (Decimal::compare($share, $remaining) > 0) {
                $share = $remaining;
            }
            $shares[$i] = $share;
            $remaining = Decimal::subtract($remaining, $share);
        }

        // The last line cannot always absorb the whole remainder (its own ceiling): top up from the back.
        for ($k = count($positive) - 1; $k >= 0 && Decimal::compare($remaining, '0.0000') > 0; $k--) {
            $i = $positive[$k];
            $headroom = Decimal::subtract($capacities[$i], $shares[$i]);
            if (Decimal::compare($headroom, '0.0000') <= 0) {
                continue;
            }
            $topUp = Decimal::compare($headroom, $remaining) <= 0 ? $headroom : $remaining;
            $shares[$i] = Decimal::add($shares[$i], $topUp);
            $remaining = Decimal::subtract($remaining, $topUp);
        }

        return $shares;
    }
}
