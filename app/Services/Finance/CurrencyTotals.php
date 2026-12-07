<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * UX-R11 — how an aggregate amount is presented when records carry several currencies. Nothing is converted and nothing is
 * added across currencies.
 *
 * A money figure is a decimal STRING only when the platform currency is the sole currency involved (single-MAD
 * organizations keep exactly the values they had). In every other case it is a `{currency: amount}` map, so no caller can
 * print a summed or mislabelled scalar. The frontend formatter (utils/format.ts) accepts both shapes.
 *
 * The authoritative queries stay in their services; this class only lists currencies and arranges their results.
 */
final class CurrencyTotals
{
    /** Tables whose records make up customer-side figures. */
    public const CUSTOMER = ['sales_orders', 'invoices', 'credit_notes', 'payments', 'payment_refunds'];

    /** Tables whose records make up supplier-side and treasury figures. */
    public const SUPPLIER = ['finance_obligations', 'finance_outgoing_payments', 'finance_expected_collections', 'financial_accounts'];

    public static function platformCurrency(): string
    {
        return strtoupper((string) config('platform.currency_code', 'MAD'));
    }

    /**
     * Currencies present in the organization's records (one query). Never empty.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public static function of(Organization $organization, array $tables = self::CUSTOMER): array
    {
        $query = null;
        foreach ($tables as $table) {
            $part = DB::table($table)->where('organization_id', $organization->getKey())->select('currency_code');
            if (in_array($table, ['sales_orders', 'invoices', 'credit_notes'], true)) {
                $part->whereNull($table.'.sandbox_id');
            }
            $query = $query === null ? $part : $query->union($part);
        }
        $found = $query->get()->pluck('currency_code')->filter()->unique()->sort()->values()->all();

        return $found === [] ? [self::platformCurrency()] : $found;
    }

    /**
     * @param  array<string, string>  $byCurrency
     * @return string|array<string, string>
     */
    public static function present(array $byCurrency): string|array
    {
        if ($byCurrency === []) {
            return '0.0000';
        }
        ksort($byCurrency);

        return array_keys($byCurrency) === [self::platformCurrency()] ? (string) reset($byCurrency) : $byCurrency;
    }

    /** One currency's figure out of a presented value; null when the value holds nothing for that currency. */
    public static function amountIn(string|array|null $value, string $currency): ?string
    {
        return is_array($value) ? ($value[$currency] ?? null) : ($currency === self::platformCurrency() ? $value : null);
    }

    /**
     * Currencies named by presented figures (the platform currency when they are all plain strings).
     *
     * @return list<string>
     */
    public static function named(mixed ...$values): array
    {
        $found = [];
        $walk = function (mixed $value) use (&$walk, &$found): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $inner) {
                if (is_string($key) && preg_match('/^[A-Z]{3}$/', $key)) {
                    $found[$key] = true;
                } else {
                    $walk($inner);
                }
            }
        };
        array_map($walk, $values);
        ksort($found);

        return array_keys($found) ?: [self::platformCurrency()];
    }

    /**
     * Turns one record per currency into one record of presented figures. Strings are money (kept per currency), integers are
     * counts (added, they carry no currency), nested arrays are collapsed the same way, null stays null for its currency.
     *
     * @param  array<string, array<string, mixed>>  $records  currency => record, all with the same keys
     * @return array<string, mixed>
     */
    public static function collapse(array $records): array
    {
        $records = self::dropIdle($records);
        $out = [];
        foreach (array_keys(reset($records) ?: []) as $key) {
            $values = array_map(fn (array $record) => $record[$key], $records);
            $sample = reset($values);
            if (is_array($sample)) {
                $out[$key] = self::collapse($values);
            } elseif (is_int($sample)) {
                $out[$key] = array_reduce($values, fn (int $sum, int $count) => $sum + $count, 0);
            } elseif (count(array_filter($values, fn ($v) => $v !== null)) === 0) {
                $out[$key] = null;
            } else {
                $out[$key] = self::present(array_filter($values, fn ($v) => $v !== null));
            }
        }

        return $out;
    }

    /**
     * Removes currencies whose figures are all zero, as long as another currency has something to show.
     *
     * @param  array<string, array<string, mixed>>  $records
     * @return array<string, array<string, mixed>>
     */
    public static function dropIdle(array $records): array
    {
        $busy = array_filter($records, fn (array $record) => self::hasAmount($record));

        return $busy === [] ? $records : $busy;
    }

    private static function hasAmount(array $record): bool
    {
        foreach ($record as $value) {
            if (is_array($value) ? self::hasAmount($value) : (is_int($value) ? $value !== 0 : ($value !== null && Decimal::compare((string) $value, '0') !== 0))) {
                return true;
            }
        }

        return false;
    }
}
