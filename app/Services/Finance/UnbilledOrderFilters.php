<?php

namespace App\Services\Finance;

use App\Models\Store;
use Illuminate\Support\Carbon;

/**
 * The one description of "which unbilled sales is the user looking at" (Finance clients, Commandes non facturées). The
 * register, its counts, its indicators and its exports are all built from this object.
 *
 * Parameters are prefixed `u_` so they never collide with the invoice register filters that share the page URL; the month
 * and the store are the page's own. `period` null means every period. A sale-date interval inside a monthly scope can only
 * restrict that month; delivery and settlement intervals may fall on any dates and exclude orders lacking that date.
 */
final class UnbilledOrderFilters
{
    public const CATEGORIES = ['finalized', 'to_collect', 'to_finalize', 'all'];

    public const DEFAULT_CATEGORY = 'finalized';

    public const PAYMENT_STATUSES = ['unpaid', 'partial', 'paid', 'fully_returned', 'zero_value'];

    public const DELIVERY_STATUSES = ['not_delivered', 'partial', 'in_transit', 'delivered', 'direct', 'unknown'];

    public const DATE_TYPES = ['sale', 'delivery', 'settlement'];

    /** Days since finalization, boundaries included: operational monitoring intervals, never legal deadlines. */
    public const AGES = ['0_7' => [0, 7], '8_15' => [8, 15], '16_30' => [16, 30], '31_plus' => [31, null]];

    public const SEARCH_MAX_LENGTH = 100;

    public function __construct(
        public readonly ?FinancePeriod $period,
        public readonly ?Store $store,
        public readonly string $category = self::DEFAULT_CATEGORY,
        public readonly ?string $search = null,
        public readonly ?string $payment = null,
        public readonly ?string $delivery = null,
        public readonly string $dateType = 'sale',
        public readonly ?string $dateFrom = null,
        public readonly ?string $dateTo = null,
        public readonly ?string $age = null,
    ) {}

    /**
     * Never trusts the query string. An invalid value is dropped from the filters AND reported: the page ignores it (and
     * shows the filters it really applied), an export must refuse the request instead of widening the selection.
     *
     * @param  array<string, mixed>  $input
     * @return array{self, array<string, string>} the filters, and one message per rejected parameter
     */
    public static function fromInput(FinancePeriod $month, ?Store $store, array $input): array
    {
        $errors = [];
        $text = function (string $key) use ($input, &$errors): ?string {
            $value = $input[$key] ?? null;
            if ($value !== null && ! is_string($value)) {
                $errors[$key] = 'Valeur de filtre invalide.';

                return null;
            }
            $value = trim((string) $value);

            return $value === '' ? null : $value;
        };
        $oneOf = function (string $key, array $allowed, string $message) use ($text, &$errors): ?string {
            $value = $text($key);
            if ($value !== null && ! in_array($value, $allowed, true)) {
                $errors[$key] = $message;

                return null;
            }

            return $value;
        };

        $period = $oneOf('u_period', ['month', 'all'], 'Portée de période inconnue.') === 'all' ? null : $month;
        $category = $oneOf('u_category', self::CATEGORIES, 'Catégorie inconnue.') ?? self::DEFAULT_CATEGORY;

        $search = $text('u_search');
        if ($search !== null && mb_strlen($search) > self::SEARCH_MAX_LENGTH) {
            $errors['u_search'] = 'La recherche est limitée à '.self::SEARCH_MAX_LENGTH.' caractères.';
            $search = null;
        }

        $payment = $oneOf('u_payment', self::PAYMENT_STATUSES, 'Statut de règlement inconnu.');
        $delivery = $oneOf('u_delivery', self::DELIVERY_STATUSES, 'Statut de livraison inconnu.');
        $age = $oneOf('u_age', array_keys(self::AGES), 'Tranche d’ancienneté inconnue.');
        $dateType = $oneOf('u_date_type', self::DATE_TYPES, 'Type de date inconnu.') ?? 'sale';

        $dates = [];
        foreach (['u_date_from', 'u_date_to'] as $key) {
            $value = $text($key);
            if ($value !== null && ! self::isDate($value)) {
                $errors[$key] = 'La date doit être au format AAAA-MM-JJ.';
                $value = null;
            }
            if ($value !== null && $dateType === 'sale' && $period !== null && substr($value, 0, 7) !== $period->month) {
                $errors[$key] = 'La date de vente doit appartenir au mois sélectionné.';
                $value = null;
            }
            $dates[$key] = $value;
        }
        if (isset($errors['u_date_type']) || isset($errors['u_date_from']) || isset($errors['u_date_to'])) {
            // Half an interval would be a different question from the one asked: drop it whole.
            $dates = ['u_date_from' => null, 'u_date_to' => null];
        } elseif ($dates['u_date_from'] !== null && $dates['u_date_to'] !== null && $dates['u_date_from'] > $dates['u_date_to']) {
            $errors['u_date_to'] = 'La date de fin précède la date de début.';
            $dates = ['u_date_from' => null, 'u_date_to' => null];
        }

        return [new self($period, $store, $category, $search, $payment, $delivery, $dateType, $dates['u_date_from'], $dates['u_date_to'], $age), $errors];
    }

    public function hasDateRange(): bool
    {
        return $this->dateFrom !== null || $this->dateTo !== null;
    }

    /** @return array{period: string, category: string, search: ?string, payment: ?string, delivery: ?string, date_type: string, date_from: ?string, date_to: ?string, age: ?string} what the page echoes back */
    public function toQuery(): array
    {
        return [
            'period' => $this->period === null ? 'all' : 'month', 'category' => $this->category, 'search' => $this->search,
            'payment' => $this->payment, 'delivery' => $this->delivery, 'date_type' => $this->dateType,
            'date_from' => $this->dateFrom, 'date_to' => $this->dateTo, 'age' => $this->age,
        ];
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value;
    }
}
