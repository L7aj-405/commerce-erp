<?php

namespace App\Services\Exports;

use App\Models\Organization;
use App\Models\User;

/**
 * One exportable report: who may export it, which columns and filters it has, and where its data comes from (always an
 * existing authoritative service: a report never recalculates a financial figure its screen does not show).
 */
interface ExportReport
{
    public function key(): string;

    public function label(): string;

    /** Whether this member may export this report. Checked before anything else, on every request. */
    public function allows(User $user, Organization $organization): bool;

    /** @return list<ExportColumn> only the columns this member may see */
    public function columns(User $user, Organization $organization): array;

    /**
     * The filters the report really supports, with the current value of each.
     *
     * @param  array<string, mixed>  $input
     * @return list<array{key: string, label: string, type: string, value: ?string, options?: list<array{value: string, label: string}>}>
     */
    public function filters(User $user, Organization $organization, array $input): array;

    /**
     * Validates the filters strictly (an unusable value is refused, never ignored) and returns at most `$limit` records;
     * a larger selection is refused.
     *
     * @param  array<string, mixed>  $input
     */
    public function dataset(User $user, Organization $organization, array $input, int $limit): ExportDataset;
}
