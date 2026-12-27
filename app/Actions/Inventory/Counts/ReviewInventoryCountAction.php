<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountApproval;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountApprovalPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-01 step 7: review discrepancies — send lines back for a recount (C1-7) or approve them (D-C7). Lock order: session
 * (12) → lines → approvals. Approvals are immutable rows per (line, round, level).
 */
class ReviewInventoryCountAction
{
    use ManagesInventoryCount;

    public function __construct(private readonly InventoryCountApprovalPolicy $policy, private readonly AuditLogger $audit) {}

    /** @param list<int> $lineIds */
    public function requestRecount(User $actor, InventoryCountSession $session, array $lineIds, string $reason): InventoryCountSession
    {
        $session->loadMissing('organization');
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.manage');
        $reason = mb_substr(trim($reason), 0, 500);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif du recomptage.']);
        }
        $lineIds = array_values(array_unique(array_filter(array_map('intval', $lineIds))));
        if ($lineIds === []) {
            throw ValidationException::withMessages(['lines' => 'Sélectionnez au moins une ligne à recompter.']);
        }

        return DB::transaction(function () use ($actor, $organization, $session, $lineIds, $reason) {
            $session = $this->lockSession($organization, (int) $session->getKey());
            $this->assertStatus($session, [InventoryCountStatus::Review, InventoryCountStatus::Approved], 'Un recomptage se demande pendant la revue des écarts.');
            $lines = $this->lockLines($session, $lineIds);
            if ($lines->count() !== count($lineIds)) {
                throw ValidationException::withMessages(['lines' => 'Certaines lignes n’appartiennent pas à cet inventaire.']);
            }
            foreach ($lines as $line) {
                $line->round = (int) $line->round + 1;
                $line->status = InventoryCountLineStatus::RecountRequested;
                $line->counted_quantity = null;
                $line->expected_quantity = null;
                $line->variance_quantity = null;
                $line->variance_unit_cost = null;
                $line->variance_value = null;
                $line->approvals_required = 0;
                $line->row_version = (int) $line->row_version + 1;
                $line->save();
            }
            $session->status = InventoryCountStatus::Counting;
            $session->approved_at = null;
            $session->row_version = (int) $session->row_version + 1;
            $session->save();
            $this->audit->record('inventory_count.recount_requested', $actor, $organization, auditable: $session, newValues: ['line_ids' => $lineIds, 'reason' => $reason]);

            return $session;
        });
    }

    /**
     * Give the next approval level of each listed line (null = every line awaiting approval) that the actor may approve.
     *
     * @param  list<int>|null  $lineIds
     * @return array{session: InventoryCountSession, approved: list<int>, refused: array<int, string>}
     */
    public function approve(User $actor, InventoryCountSession $session, ?array $lineIds = null, ?string $note = null, ?int $rowVersion = null): array
    {
        $session->loadMissing('organization');
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.approve');
        $note = mb_substr(trim((string) $note), 0, 500) ?: null;

        return DB::transaction(function () use ($actor, $organization, $session, $lineIds, $note, $rowVersion) {
            $session = $this->lockSession($organization, (int) $session->getKey());
            $this->assertStatus($session, [InventoryCountStatus::Review], 'Cet inventaire n’est pas en revue des écarts.');
            $this->assertVersion($session, $rowVersion);
            $lines = $this->lockLines($session, $lineIds)->filter(fn (InventoryCountLine $line) => $line->approvals_required > 0 && $line->status === InventoryCountLineStatus::Counted);
            $approvals = InventoryCountApproval::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereIn('inventory_count_line_id', $lines->modelKeys())->orderBy('level')->get()->groupBy('inventory_count_line_id');
            $approved = [];
            $refused = [];
            foreach ($lines as $line) {
                $approvers = ($approvals[$line->getKey()] ?? collect())->where('round', $line->round)->pluck('approved_by_user_id')->map(fn ($id) => (int) $id)->all();
                $refusal = $this->policy->refusal($line, (int) $actor->getKey(), $approvers);
                if ($refusal !== null) {
                    $refused[(int) $line->getKey()] = $refusal;

                    continue;
                }
                $approval = new InventoryCountApproval;
                $approval->organization_id = $organization->getKey();
                $approval->inventory_count_line_id = $line->getKey();
                $approval->round = $line->round;
                $approval->level = count($approvers) + 1;
                $approval->approved_by_user_id = $actor->getKey();
                $approval->note = $note;
                $approval->save();
                if ($approval->level >= (int) $line->approvals_required) {
                    $line->status = InventoryCountLineStatus::Approved;
                }
                $line->row_version = (int) $line->row_version + 1;
                $line->save();
                $approved[] = (int) $line->getKey();
                $this->audit->record('inventory_count.line_approved', $actor, $organization, auditable: $session, newValues: [
                    'line_id' => $line->getKey(), 'level' => $approval->level, 'required' => $line->approvals_required,
                    'variance_quantity' => $line->variance_quantity, 'variance_value' => $line->variance_value,
                ]);
            }
            if ($lineIds !== null && $approved === [] && $refused !== []) {
                throw ValidationException::withMessages(['lines' => 'Vous ne pouvez approuver aucune de ces lignes (vous les avez comptées, déjà approuvées, ou elles n’ont pas d’écart).']);
            }
            $pending = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('inventory_count_session_id', $session->getKey())
                ->where('approvals_required', '>', 0)->where('status', '!=', InventoryCountLineStatus::Approved->value)->exists();
            if (! $pending) {
                $session->status = InventoryCountStatus::Approved;
                $session->approved_at = now();
                $this->audit->record('inventory_count.approved', $actor, $organization, auditable: $session, newValues: ['session_number' => $session->session_number]);
            }
            $session->row_version = (int) $session->row_version + 1;
            $session->save();

            return ['session' => $session, 'approved' => $approved, 'refused' => $refused];
        });
    }

    /**
     * @param  list<int>|null  $lineIds
     * @return Collection<int, InventoryCountLine>
     */
    private function lockLines(InventoryCountSession $session, ?array $lineIds): Collection
    {
        return InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $session->organization_id)
            ->where('inventory_count_session_id', $session->getKey())
            ->when($lineIds !== null, fn ($query) => $query->whereIn('id', $lineIds))
            ->orderBy('id')->lockForUpdate()->get();
    }
}
