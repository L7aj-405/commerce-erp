<?php

namespace App\Services\Finance\Export;

use App\Models\InventoryPeriodClosure;
use App\Models\Organization;
use App\Models\User;
use App\Services\Exports\ExportConfig;
use App\Services\Exports\ExportReportRegistry;
use App\Services\Exports\ExportStudio;
use App\Services\Finance\FinancePeriod;
use App\Services\Inventory\InventoryHistoryViews;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-02: the inventory closing of the accountant dossier — the frozen state of the latest closing whose end date falls in
 * the dossier month, and the reconciliation of its period (Export Studio reports, Excel). Organisation-wide: no store filter.
 */
class InventoryAccountantParts
{
    public const PARTS = ['inventory_closing'];

    public function __construct(
        private readonly ExportReportRegistry $reports,
        private readonly ExportStudio $studio,
        private readonly InventoryHistoryViews $views,
    ) {}

    public function allowed(User $user, Organization $organization): bool
    {
        return $this->views->canView($user, $organization) && $this->views->canSeeValues($user, $organization);
    }

    /** Refuses (403) a selected part the member may not export, before anything is built. */
    public function authorize(User $user, Organization $organization, array $parts): void
    {
        if (array_intersect(self::PARTS, $parts) !== []) {
            abort_unless($this->allowed($user, $organization), 403);
        }
    }

    /**
     * @param  list<string>  $parts
     * @return array<string, string> file name => bytes
     */
    public function files(User $user, Organization $organization, FinancePeriod $period, array $parts): array
    {
        if (! in_array('inventory_closing', $parts, true)) {
            return [];
        }
        $closure = InventoryPeriodClosure::query()->where('organization_id', $organization->getKey())->where('status', 'closed')
            ->whereDate('period_end', '>=', $period->start->toDateString())->whereDate('period_end', '<=', $period->end->toDateString())
            ->orderByDesc('period_end')->orderByDesc('id')->first();
        if ($closure === null) {
            return ["Cloture_inventaire_{$period->month}_VIDE.txt" => "Aucune clôture d’inventaire en vigueur datée de {$period->month}.\n"];
        }
        $end = $closure->period_end->toDateString();
        $from = $closure->period_start?->toDateString() ?? $this->historyStart((int) $organization->getKey(), $end);
        // A closing longer than the reconciliation limit is reconciled over its last years.
        $earliest = CarbonImmutable::parse($end)->subYears(InventoryHistoryViews::MAX_RANGE_YEARS)->addDay()->toDateString();

        return $this->file($user, $organization, 'inventory_period_snapshot', ['closure' => (string) $closure->getKey()], "Cloture_inventaire_{$end}")
            + $this->file($user, $organization, 'inventory_period_reconciliation', ['from' => max($from, $earliest), 'to' => $end, 'group' => 'variant'], "Rapprochement_stock_{$end}");
    }

    private function historyStart(int $organizationId, string $end): string
    {
        $first = DB::table('inventory_movements')->where('organization_id', $organizationId)->selectRaw('MIN(COALESCE(occurred_at, created_at)) as first_day')->value('first_day');

        return $first === null ? $end : min(substr((string) $first, 0, 10), $end);
    }

    /** @return array<string, string> */
    private function file(User $user, Organization $organization, string $key, array $filters, string $stem): array
    {
        $report = $this->reports->forMember($key, $user, $organization);
        $config = ExportConfig::builtIns($report->columns($user, $organization), 'xlsx')[0]['config'];
        try {
            ['config' => $built, 'document' => $document] = $this->studio->document($user, $organization, $report, $config, $filters);
        } catch (ValidationException) {
            return ["{$stem}_VIDE.txt" => "Aucune ligne exportable.\n"];
        }
        $path = $this->studio->xlsxFile($document, $built);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return ["{$stem}.xlsx" => $bytes];
    }
}
