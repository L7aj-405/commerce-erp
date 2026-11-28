<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Inventory\Integrity\InventoryIntegrityMonitor;
use Illuminate\Console\Command;
use Throwable;

/** Scheduled, strictly read-only stock diagnostics. It never corrects anything. */
class ScanInventoryIntegrityCommand extends Command
{
    protected $signature = 'inventory:integrity-scan {--organization= : Only this organization, even if not due}';

    protected $description = 'Run the read-only inventory integrity diagnostics and notify authorized members';

    public function handle(InventoryIntegrityMonitor $monitor): int
    {
        $only = $this->option('organization');
        $scanned = $failed = 0;
        Organization::query()->where('status', 'active')
            ->when($only !== null, fn ($query) => $query->whereKey((int) $only))
            ->eachById(function (Organization $organization) use ($monitor, $only, &$scanned, &$failed) {
                if ($only === null && ! $monitor->isDue($organization)) {
                    return;
                }
                try {
                    $summary = $monitor->run($organization, scheduled: true);
                    $scanned++;
                    $this->line("Organization {$organization->getKey()}: {$summary['total']} anomaly(ies), {$summary['repairable']} repairable.");
                } catch (Throwable $exception) {
                    $failed++;
                    report($exception);
                    $this->error("Organization {$organization->getKey()}: scan failed.");
                }
            });
        $this->info("Scanned: {$scanned}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
