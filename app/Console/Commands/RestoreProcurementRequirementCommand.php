<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChecksStrandedRequirements;
use App\Enums\SupplierAvailabilityStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restore ONE stranded "pending_supplier" requirement to "À commander"
 * (PUR-02 P-03, D-B7). Preview by default; `--apply --reason=` re-validates
 * under row locks and writes an audit entry. It changes the requirement's state
 * only: no purchase order, stock or financial record. Never run automatically.
 */
class RestoreProcurementRequirementCommand extends Command
{
    use ChecksStrandedRequirements;

    protected $signature = 'procurement:restore-requirement
        {id : Procurement requirement id}
        {--organization= : Id of the organization that owns the requirement (required: no cross-organization lookup)}
        {--reason= : Why it is restored (required with --apply, recorded in the audit log)}
        {--actor= : E-mail of the organization member performing the restore (recorded in the audit log)}
        {--apply : Commit the restore (default: preview only)}';

    protected $description = 'Preview / restore one stranded procurement requirement (explicit, audited)';

    public function handle(AuditLogger $audit): int
    {
        $apply = (bool) $this->option('apply');
        $reason = trim((string) $this->option('reason'));
        if ($apply && $reason === '') {
            $this->error('--reason is required with --apply.');

            return self::INVALID;
        }
        // D-B7: an applied, record-specific remediation is always attributable to a named person.
        if ($apply && $this->option('actor') === null) {
            $this->error('--actor (email of a member with procurement.manage) is required with --apply.');

            return self::INVALID;
        }
        // Explicit organization selection: the requirement is looked up inside that organization only, so an id of
        // another organization is "not found" and nothing outside the named organization can be read or restored.
        $organizationId = (string) $this->option('organization');
        if (! ctype_digit($organizationId)) {
            $this->error('--organization (id of the organization owning the requirement) is required.');

            return self::INVALID;
        }
        $id = (string) $this->argument('id');
        $requirement = ctype_digit($id) ? SalesOrderProcurement::query()->where('organization_id', (int) $organizationId)->whereKey((int) $id)->first() : null;
        if (! $requirement) {
            $this->error('Requirement not found.');

            return self::FAILURE;
        }
        $actor = null;
        if ($this->option('actor') !== null) {
            $actor = User::query()->where('email', (string) $this->option('actor'))->first();
            if (! $actor
                || ! $actor->organizationMemberships()->where('organization_id', $requirement->organization_id)->where('status', 'active')->exists()
                || ! $actor->hasPermission($requirement->organization, 'procurement.manage')) {
                $this->error('--actor must be an active member of the organization with procurement.manage.');

                return self::INVALID;
            }
        }

        $this->table(['Id', 'Organization', 'Requirement', 'Status', 'Supplier', 'Quantity'], [[
            $requirement->getKey(), $requirement->organization_id, $requirement->procurement_number,
            $requirement->status->value, $requirement->supplier_id ?? '-', (string) $requirement->quantity,
        ]]);

        if (! $apply) {
            if ($requirement->status !== SupplierProcurementStatus::PendingSupplier) {
                $this->info('Nothing to restore: the requirement is not pending_supplier.');

                return self::SUCCESS;
            }
            $blockers = $this->restoreBlockers($requirement, $this->salesOrderOf($requirement), $this->salesOrderLineOf($requirement));
            if ($blockers !== []) {
                return $this->refuse($blockers);
            }
            $this->comment('PREVIEW (nothing saved): would become supplier_confirmed. Re-run with --reason="..." --apply.');

            return self::SUCCESS;
        }

        return DB::transaction(function () use ($requirement, $actor, $reason, $audit) {
            // Canonical lock order: sales order → line → requirement → purchase order lines.
            $order = $this->salesOrderOf($requirement, lock: true);
            $line = $this->salesOrderLineOf($requirement, lock: true);
            $locked = SalesOrderProcurement::query()->where('organization_id', $requirement->organization_id)
                ->whereKey($requirement->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== SupplierProcurementStatus::PendingSupplier) {
                $this->info('Nothing to restore: the requirement is not pending_supplier.');

                return self::SUCCESS;
            }
            if ((int) $locked->sales_order_id !== (int) $requirement->sales_order_id
                || (int) $locked->sales_order_line_id !== (int) $requirement->sales_order_line_id) {
                return $this->refuse(['the requirement changed meanwhile, run again']);
            }
            $blockers = $this->restoreBlockers($locked, $order, $line, lock: true);
            if ($blockers !== []) {
                return $this->refuse($blockers);
            }

            $old = ['status' => $locked->status->value, 'supplier_availability_status' => $locked->supplier_availability_status?->value];
            $locked->status = SupplierProcurementStatus::SupplierConfirmed;
            $locked->supplier_availability_status = SupplierAvailabilityStatus::ConfirmedAvailable;
            $locked->confirmed_by_user_id = $actor?->getKey();
            $locked->save();

            $audit->record('procurement.requirement_restored', $actor, $locked->organization, $locked->store, $locked, oldValues: $old, newValues: [
                'procurement_number' => $locked->procurement_number,
                'sales_order_id' => $locked->sales_order_id,
                'supplier_id' => $locked->supplier_id,
                'status' => $locked->status->value,
                'supplier_availability_status' => $locked->supplier_availability_status->value,
                'reason' => $reason,
            ]);
            $this->info("APPLIED: requirement {$locked->procurement_number} restored to supplier_confirmed.");

            return self::SUCCESS;
        });
    }

    /** @param list<string> $blockers */
    private function refuse(array $blockers): int
    {
        $this->error('Refused: '.implode('; ', $blockers).'.');

        return self::FAILURE;
    }
}
