<?php

namespace App\Services\OrganizationDataReset;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OrganizationDataResetExecutor
{
    public function __construct(
        private readonly OrganizationDataResetPlanner $planner,
        private readonly OrganizationDataResetBundleRegistry $bundles,
        private readonly OrganizationDataResetDependencyGraph $graph,
        private readonly OrganizationDataResetOperationQuery $queries,
        private readonly OrganizationDataResetSequenceGuard $sequenceGuard,
        private readonly OrganizationDataResetOwnerGuard $ownerGuard,
        private readonly OrganizationDataResetPostconditionValidator $postconditions,
        private readonly OrganizationDataResetFileCleanup $fileCleanup,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(
        Organization $organization,
        User $actor,
        OrganizationDataResetPlan $approvedPlan,
    ): OrganizationDataResetResult {
        if ((int) $organization->getKey() !== $approvedPlan->organizationId) {
            throw new OrganizationDataResetException('The reset plan belongs to another organization.');
        }
        if ((int) $organization->owner_id !== (int) $actor->getKey()
            && ! $actor->hasPermission($organization, 'system.data_reset')) {
            throw new OrganizationDataResetException('The actor is not authorized to execute an organization data reset.');
        }
        if (! $approvedPlan->isExecutable()) {
            throw new OrganizationDataResetBlockedException($approvedPlan->blockers);
        }

        $scope = OrganizationDataResetScope::from($approvedPlan->requestedScope);

        return self::diagnosed($organization, $scope->value, fn () => DB::transaction(function () use ($organization, $actor, $approvedPlan, $scope): OrganizationDataResetResult {
            $lockedOrganization = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $currentPlan = $this->planner->plan($lockedOrganization, $scope);
            if ($currentPlan->fingerprint !== $approvedPlan->fingerprint) {
                throw new OrganizationDataResetStalePlanException;
            }
            $alreadyCompleted = AuditLog::query()
                ->where('organization_id', $lockedOrganization->getKey())
                ->where('event', 'organization.data_reset.completed')
                ->get(['new_values'])
                ->contains(fn (AuditLog $log) => hash_equals(
                    (string) ($log->new_values['plan_fingerprint'] ?? ''),
                    $approvedPlan->fingerprint,
                ));
            if ($alreadyCompleted) {
                throw new OrganizationDataResetAlreadyExecutedException;
            }
            if (! $currentPlan->isExecutable()) {
                throw new OrganizationDataResetBlockedException($currentPlan->blockers);
            }

            $operations = $this->graph->order($this->bundles->operationsFor($scope));
            $numberingBefore = $this->sequenceGuard->snapshot($lockedOrganization);
            $ownerBefore = $this->ownerGuard->snapshot($lockedOrganization);
            $preservedBefore = $this->postconditions->preservedCounts($lockedOrganization);
            $affected = [];
            $files = in_array('procurement_attachments', array_column($operations, 'table'), true)
                ? $this->fileCleanup->procurementAttachmentFiles((int) $lockedOrganization->getKey())
                : [];

            foreach ($operations as $operation) {
                $affected[$operation->key] = $this->queries->execute($lockedOrganization, $operation);
                if ($affected[$operation->key] !== ($approvedPlan->counts[$operation->key] ?? null)) {
                    throw new OrganizationDataResetException("Affected count drifted while executing [{$operation->key}].");
                }
            }

            $this->postconditions->validate($lockedOrganization, $operations, $preservedBefore);
            $this->sequenceGuard->assertUnchanged($lockedOrganization, $numberingBefore);
            $this->ownerGuard->assertUnchanged($lockedOrganization, $ownerBefore);

            $audit = $this->audit->record(
                'organization.data_reset.completed',
                $actor,
                $lockedOrganization,
                auditable: $lockedOrganization,
                newValues: [
                    'scope' => $scope->value,
                    'plan_fingerprint' => $approvedPlan->fingerprint,
                    'affected' => $affected,
                ],
            );

            // Binaries go only once the rows' deletion is committed.
            $this->fileCleanup->afterCommit($files);

            return new OrganizationDataResetResult(
                (int) $lockedOrganization->getKey(),
                $scope->value,
                $affected,
                (int) $audit->getKey(),
            );
        }));
    }

    /**
     * Runs a reset; any failure rolls the transaction back (DB::transaction)
     * and is reported. Expected outcomes (stale, blocked, already executed,
     * invariant refusals) keep their own exception; anything else — e.g. a
     * database constraint — becomes a FailedException carrying a reference
     * logged with the real cause.
     *
     * @template T
     *
     * @param  callable(): T  $run
     * @return T
     */
    public static function diagnosed(Organization $organization, string $scope, callable $run): mixed
    {
        try {
            return $run();
        } catch (OrganizationDataResetException $exception) {
            if ($exception::class === OrganizationDataResetException::class) {
                $reference = self::reference();
                Log::warning('organization.data_reset.refused', ['reference' => $reference, 'organization_id' => $organization->getKey(), 'scope' => $scope, 'reason' => $exception->getMessage()]);
                throw new OrganizationDataResetFailedException($reference, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            $reference = self::reference();
            Log::error('organization.data_reset.failed', ['reference' => $reference, 'organization_id' => $organization->getKey(), 'scope' => $scope, 'exception' => $exception::class, 'reason' => $exception->getMessage()]);
            throw new OrganizationDataResetFailedException($reference, $exception);
        }
    }

    private static function reference(): string
    {
        return 'RST-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
    }
}
