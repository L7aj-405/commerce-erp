<?php

namespace App\Services\Finance;

use App\Models\Store;
use Illuminate\Support\Carbon;

/**
 * The one description of "which invoices is the user looking at" (Finance clients, Factures). The register and its three
 * exports are all built from this object, so they cannot disagree.
 *
 * The month is the invoice ISSUANCE month (invoice_date) and always applies. The optional date range further restricts
 * it, on invoice_date (inside that month only) or on due_date (any dates). Dates are business calendar days compared as
 * Y-m-d, boundaries included, never shifted through a time zone.
 */
final class InvoiceRegisterFilters
{
    public const DATE_TYPES = ['invoice', 'due'];

    public const STATUSES = ['paid', 'partial', 'unpaid', 'settled_by_credit_note', 'settled_mixed'];

    public const SEARCH_MAX_LENGTH = 100;

    public function __construct(
        public readonly FinancePeriod $period,
        public readonly ?Store $store,
        public readonly ?string $search = null,
        public readonly string $dateType = 'invoice',
        public readonly ?string $dateFrom = null,
        public readonly ?string $dateTo = null,
        public readonly ?string $status = null,
    ) {}

    /**
     * Never trusts the query string. An invalid value is dropped from the filters AND reported: the page ignores it (and
     * shows the filters it really applied), an export must refuse the request instead of widening the selection.
     *
     * @param  array<string, mixed>  $input
     * @return array{self, array<string, string>} the filters, and one message per rejected parameter
     */
    public static function fromInput(FinancePeriod $period, ?Store $store, array $input): array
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

        $search = $text('search');
        if ($search !== null && mb_strlen($search) > self::SEARCH_MAX_LENGTH) {
            $errors['search'] = 'La recherche est limitée à '.self::SEARCH_MAX_LENGTH.' caractères.';
            $search = null;
        }

        $dateType = $text('date_type') ?? 'invoice';
        if (! in_array($dateType, self::DATE_TYPES, true)) {
            $errors['date_type'] = 'Type de date inconnu.';
            $dateType = 'invoice';
        }

        $dates = [];
        foreach (['date_from', 'date_to'] as $key) {
            $value = $text($key);
            if ($value !== null && ! self::isDate($value)) {
                $errors[$key] = 'La date doit être au format AAAA-MM-JJ.';
                $value = null;
            }
            // An invoice-date interval can only restrict the selected issuance month.
            if ($value !== null && $dateType === 'invoice' && substr($value, 0, 7) !== $period->month) {
                $errors[$key] = 'La date de facturation doit appartenir au mois sélectionné.';
                $value = null;
            }
            $dates[$key] = $value;
        }
        if (isset($errors['date_type']) || isset($errors['date_from']) || isset($errors['date_to'])) {
            // Half an interval would be a different question from the one asked: drop it whole.
            $dates = ['date_from' => null, 'date_to' => null];
        } elseif ($dates['date_from'] !== null && $dates['date_to'] !== null && $dates['date_from'] > $dates['date_to']) {
            $errors['date_to'] = 'La date de fin précède la date de début.';
            $dates = ['date_from' => null, 'date_to' => null];
        }

        $status = $text('status');
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'Statut de règlement inconnu.';
            $status = null;
        }

        return [new self($period, $store, $search, $dateType, $dates['date_from'], $dates['date_to'], $status), $errors];
    }

    public function hasDateRange(): bool
    {
        return $this->dateFrom !== null || $this->dateTo !== null;
    }

    /** @return array{search: ?string, date_type: string, date_from: ?string, date_to: ?string, status: ?string} what the page echoes back */
    public function toQuery(): array
    {
        return ['search' => $this->search, 'date_type' => $this->dateType, 'date_from' => $this->dateFrom, 'date_to' => $this->dateTo, 'status' => $this->status];
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value;
    }
}
