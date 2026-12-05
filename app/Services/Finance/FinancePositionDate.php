<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The operational "as of" date of a Finance clients position page — INDEPENDENT of the reporting month.
 *
 *  - Situation actuelle  : no `as_of` query value → the organization's business TODAY (kind `today`).
 *  - Situation à date    : an explicit `as_of` in the past (kind `historical`) — reconstructed from dated documents only.
 *  - Projection          : an explicit `as_of` in the future (kind `projection`) — "what would be overdue then", never "overdue now".
 *
 * The reporting month (FinancePeriod) answers "what happened during month M"; this answers "where do we stand on day D".
 * Overdue is always evaluated against THIS date, never against the end of a reporting month.
 */
final class FinancePositionDate
{
    public const TODAY = 'today';

    public const HISTORICAL = 'historical';

    public const PROJECTION = 'projection';

    private function __construct(
        public readonly Carbon $date,
        public readonly Carbon $today,
        public readonly string $kind,
        public readonly bool $explicit,
    ) {}

    public static function resolve(Organization $organization, ?string $asOf): self
    {
        $today = Carbon::createFromFormat('!Y-m-d', BusinessTime::today($organization));
        if ($asOf === null || $asOf === '') {
            return new self($today->copy(), $today, self::TODAY, false);
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) ? Carbon::createFromFormat('!Y-m-d', $asOf) : false;
        if ($date === false || $date->format('Y-m-d') !== $asOf || $date->year < 2000 || $date->year > 2100) {
            throw ValidationException::withMessages(['as_of' => 'La date de situation doit être au format AAAA-MM-JJ.']);
        }
        $kind = $date->isSameDay($today) ? self::TODAY : ($date->lt($today) ? self::HISTORICAL : self::PROJECTION);

        return new self($date, $today, $kind, $kind !== self::TODAY);
    }

    public static function fromRequest(Request $request, Organization $organization): self
    {
        $value = $request->query('as_of');

        return self::resolve($organization, is_string($value) ? $value : null);
    }

    /** @return array{date:string, today:string, kind:string, explicit:bool} */
    public function toArray(): array
    {
        return ['date' => $this->date->toDateString(), 'today' => $this->today->toDateString(), 'kind' => $this->kind, 'explicit' => $this->explicit];
    }
}
