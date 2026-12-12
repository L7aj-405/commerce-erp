<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\Store;
use App\Services\Exports\ExportReport;
use App\Services\Finance\FinanceAccessGuard;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Strict filter reading shared by the report definitions. */
abstract class BaseReport implements ExportReport
{
    /** @param  array<string, mixed>  $input */
    protected function text(array $input, string $key, int $max = 100): ?string
    {
        $value = $input[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value) && ! is_int($value)) {
            $this->invalid($key, 'Valeur de filtre invalide.');
        }
        $value = trim((string) $value);
        if (mb_strlen($value) > $max) {
            $this->invalid($key, "Filtre limité à {$max} caractères.");
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    protected function choice(array $input, string $key, array $allowed): ?string
    {
        $value = $this->text($input, $key);
        if ($value !== null && ! in_array($value, $allowed, true)) {
            $this->invalid($key, 'Valeur de filtre inconnue.');
        }

        return $value;
    }

    /** @param  array<string, mixed>  $input */
    protected function date(array $input, string $key): ?string
    {
        $value = $this->text($input, $key);
        if ($value !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') !== $value)) {
            $this->invalid($key, 'La date doit être au format AAAA-MM-JJ.');
        }

        return $value;
    }

    /** @param  array<string, mixed>  $input */
    protected function period(Organization $organization, array $input): FinancePeriod
    {
        $month = $this->text($input, 'month');

        return $month === null ? FinancePeriod::current($organization) : FinancePeriod::fromMonth($month);
    }

    /** @param  array<string, mixed>  $input  404 for a store of another organization */
    protected function store(Organization $organization, array $input): ?Store
    {
        $id = $this->text($input, 'store_id');
        if ($id !== null && ! ctype_digit($id)) {
            $this->invalid('store_id', 'Magasin inconnu.');
        }

        return app(FinanceAccessGuard::class)->resolveStore($organization, $id);
    }

    /** @return array<string, mixed> */
    protected function monthFilter(Organization $organization, array $input): array
    {
        return ['key' => 'month', 'label' => 'Mois', 'type' => 'month', 'value' => $this->period($organization, $input)->month];
    }

    /** @return array<string, mixed> */
    protected function storeFilter(Organization $organization, array $input): array
    {
        return $this->selectFilter('store_id', 'Magasin', $this->store($organization, $input)?->getKey(),
            Store::query()->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all());
    }

    /**
     * @param  array<int|string, string>  $options  value => label
     * @return array<string, mixed>
     */
    protected function selectFilter(string $key, string $label, int|string|null $value, array $options): array
    {
        $list = [];
        foreach ($options as $option => $name) {
            $list[] = ['value' => (string) $option, 'label' => (string) $name];
        }

        return ['key' => $key, 'label' => $label, 'type' => 'select', 'value' => $value === null ? null : (string) $value, 'options' => $list];
    }

    /** @return array<string, mixed> */
    protected function inputFilter(string $key, string $label, ?string $value, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'value' => $value];
    }

    protected function within(int $count, int $limit): void
    {
        if ($count > $limit) {
            throw ValidationException::withMessages(['rows' => "La sélection dépasse {$limit} lignes pour ce format. Réduisez la période ou ajoutez un filtre"
                .($limit < 1000 ? ', ou exportez en Excel' : '').'.']);
        }
    }

    protected function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
