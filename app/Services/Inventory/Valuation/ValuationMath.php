<?php

namespace App\Services\Inventory\Valuation;

use App\Support\Decimal;

/**
 * PUR-06: exact valuation arithmetic (P6-6). Intermediate products and quotients are computed with bcmath at scale 12
 * and rounded once, half-up away from zero, to the stored scale 4. Inputs may carry more than 4 decimals (exchange rates
 * have 8), which `Decimal` refuses, hence this helper.
 */
final class ValuationMath
{
    private const WORK_SCALE = 12;

    public const ZERO = '0.0000';

    /** round(a × b, 4) */
    public static function mul(string $a, string $b): string
    {
        return self::round4(bcmul(self::raw($a), self::raw($b), self::WORK_SCALE));
    }

    /** round(a × b / c, 4); c ≠ 0 */
    public static function mulDiv(string $a, string $b, string $c): string
    {
        return self::round4(bcdiv(bcmul(self::raw($a), self::raw($b), self::WORK_SCALE), self::raw($c), self::WORK_SCALE));
    }

    /** round(a / b, 4); b ≠ 0 */
    public static function div(string $a, string $b): string
    {
        return self::round4(bcdiv(self::raw($a), self::raw($b), self::WORK_SCALE));
    }

    /** Net unit price after a percentage discount: round(unit × (100 − rate) / 100, 4). */
    public static function discounted(string $unit, ?string $discountRate): string
    {
        $rate = $discountRate === null || $discountRate === '' ? '0' : $discountRate;

        return self::mulDiv($unit, bcsub('100', self::raw($rate), self::WORK_SCALE), '100');
    }

    public static function add(string $a, string $b): string
    {
        return Decimal::add($a, $b);
    }

    public static function sub(string $a, string $b): string
    {
        return Decimal::subtract($a, $b);
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp(self::raw($a), self::raw($b), self::WORK_SCALE);
    }

    public static function min(string $a, string $b): string
    {
        return self::cmp($a, $b) <= 0 ? Decimal::normalize($a) : Decimal::normalize($b);
    }

    public static function abs(string $a): string
    {
        return Decimal::normalize(ltrim(Decimal::normalize($a), '-'));
    }

    public static function neg(string $a): string
    {
        return Decimal::subtract(self::ZERO, $a);
    }

    public static function isZero(string $a): bool
    {
        return self::cmp($a, '0') === 0;
    }

    public static function isPositive(string $a): bool
    {
        return self::cmp($a, '0') > 0;
    }

    public static function round4(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $rounded = bcadd(ltrim($value, '-'), '0.00005', 4);

        return Decimal::normalize(($negative && bccomp($rounded, '0', 4) !== 0 ? '-' : '').$rounded);
    }

    private static function raw(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '0' : $value;
    }
}
