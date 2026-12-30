<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChecksStrandedRequirements;
use App\Enums\SupplierProcurementStatus;
use App\Models\AuditLog;
use App\Models\SalesOrderProcurement;
use Illuminate\Console\Command;

/**
 * READ-ONLY (PUR-02 P-03, D-B7): list the procurement requirements stuck in
 * "pending_supplier". Never writes; a repair is decided per id and run with
 * procurement:restore-requirement. Production data only (no Test context here).
 */
class DiagnoseStrandedRequirementsCommand extends Command
{
    use ChecksStrandedRequirements;

    protected $signature = 'procurement:diagnose-stranded-requirements
        {--organization= : Limit to one organization id}';

    protected $description = 'List procurement requirements stranded in pending_supplier (read-only)';

    public function handle(): int
    {
        $organization = $this->option('organization');
        $requirements = SalesOrderProcurement::query()
            ->where('status', SupplierProcurementStatus::PendingSupplier->value)
            // A non-numeric id matches nothing: it never widens to every organization.
            ->when($organization !== null, fn ($query) => $query->where('organization_id', (int) $organization))
            ->orderBy('organization_id')->orderBy('id')->get();

        if ($requirements->isEmpty()) {
            $this->info('No stranded requirement found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($requirements as $requirement) {
            $order = $this->salesOrderOf($requirement);
            $blockers = $this->restoreBlockers($requirement, $order, $this->salesOrderLineOf($requirement));
            $supplierChanged = AuditLog::query()->where('organization_id', $requirement->organization_id)
                ->where('event', 'procurement.supplier_changed')
                ->where('auditable_type', $requirement->getMorphClass())->where('auditable_id', $requirement->getKey())->exists();
            $rows[] = [
                $requirement->getKey(), $requirement->organization_id, $requirement->procurement_number,
                $order?->order_number ?? '-', $order?->status->value ?? '-', $requirement->supplier_id ?? '-',
                (string) $requirement->quantity, $supplierChanged ? 'yes' : 'no',
                $blockers === [] ? 'yes' : 'no: '.implode('; ', $blockers),
            ];
        }
        $this->table(['Id', 'Organization', 'Requirement', 'Sales order', 'Order status', 'Supplier', 'Quantity', 'Supplier changed', 'Restorable'], $rows);
        $this->comment(count($rows).' requirement(s). Nothing was modified.');

        return self::SUCCESS;
    }
}
