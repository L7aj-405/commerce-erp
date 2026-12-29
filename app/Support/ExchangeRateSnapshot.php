<?php

namespace App\Support;

use App\Models\Organization;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use Illuminate\Validation\ValidationException;

/**
 * PUR-06 (D-C5): the exchange-rate snapshot of a purchase order or supplier invoice (rate to the base currency, date).
 * The rate is kept as a decimal string (19,8) and never goes through float arithmetic.
 */
final class ExchangeRateSnapshot
{
    /**
     * @return array{exchange_rate: ?string, exchange_rate_date: ?string} both null for a base-currency document
     */
    public static function from(Organization $organization, string $currency, mixed $rate, mixed $date): array
    {
        if (strtoupper($currency) === InventoryCostEngine::baseCurrency()) {
            return ['exchange_rate' => null, 'exchange_rate_date' => null];
        }

        $rate = trim((string) ($rate ?? ''));
        if ($rate !== '' && (preg_match('/^\d{1,11}(\.\d{1,8})?$/D', $rate) !== 1 || preg_match('/[1-9]/', $rate) !== 1)) {
            throw ValidationException::withMessages(['exchange_rate' => 'Le taux de change doit être un nombre positif avec au plus 8 décimales.']);
        }

        $date = trim((string) ($date ?? ''));
        if ($date !== '') {
            $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
            if (! $valid || $date > BusinessTime::today($organization)) {
                throw ValidationException::withMessages(['exchange_rate_date' => 'La date du taux doit être une date valide, au plus tard aujourd’hui.']);
            }
        }

        return ['exchange_rate' => $rate === '' ? null : $rate, 'exchange_rate_date' => $date === '' ? null : $date];
    }
}
