<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\Counts\CancelInventoryCountAction;
use App\Actions\Inventory\Counts\CloseInventoryCountAction;
use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountEntry;
use App\Models\InventoryCountSession;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventoryCountTestCase;

/** INV-01 D-C7: independent approvals, thresholds, recounts, permissions, isolation and Test Mode. */
class InventoryCountApprovalInv01Test extends InventoryCountTestCase
{
    public function test_a_counter_cannot_approve_their_own_line_even_through_a_voided_entry(): void
    {
        $counterApprover = $this->member(['inventory.counts.count', 'inventory.counts.approve']);
        $session = $this->started([$this->cable]);
        $voided = $this->record($session, $this->cable, '1', $counterApprover);
        app(RecordInventoryCountEntryAction::class)->void($counterApprover, $voided, 'Erreur');
        $this->record($session, $this->cable, '8', $this->counter());
        $session = $this->submit($session);
        $lineId = (int) $this->line($session, $this->cable)->id;

        $result = $this->approve($session, $counterApprover);

        $this->assertSame([], $result['approved']);
        $this->assertSame([$lineId => 'own_count'], $result['refused']);
        $this->assertDatabaseCount('inventory_count_approvals', 0);
        $this->assertRefused(fn () => $this->approve($session, $counterApprover, [$lineId]), 'lines');
        $this->approve($session, $this->approver());
        $this->assertSame(InventoryCountStatus::Approved, $session->fresh()->status);
    }

    public function test_without_thresholds_one_approval_is_enough(): void
    {
        $session = $this->variance('8');

        $this->assertSame(1, $this->line($session, $this->cable)->approvals_required);
        $this->approve($session, $this->approver());

        $this->assertSame(InventoryCountStatus::Approved, $session->fresh()->status);
        $this->assertSame(InventoryCountLineStatus::Approved, $this->line($session, $this->cable)->status);
    }

    public function test_level_two_needs_a_different_approver_than_level_one(): void
    {
        $this->thresholds(quantity: '2');
        $session = $this->variance('8');
        $this->assertSame(2, $this->line($session, $this->cable)->approvals_required, 'Reaching the quantity threshold is enough.');
        $first = $this->approver();

        $this->approve($session, $first);
        $this->assertSame(InventoryCountStatus::Review, $session->fresh()->status);
        $this->assertSame(InventoryCountLineStatus::Counted, $this->line($session, $this->cable)->status);

        $again = $this->approve($session, $first);
        $this->assertSame([(int) $this->line($session, $this->cable)->id => 'already_approved_by_you'], $again['refused']);
        $this->assertDatabaseCount('inventory_count_approvals', 1);

        $this->approve($session, $this->approver());
        $this->assertSame([1, 2], DB::table('inventory_count_approvals')->orderBy('level')->pluck('level')->map(fn ($level) => (int) $level)->all());
        $this->assertSame(InventoryCountStatus::Approved, $session->fresh()->status);
    }

    public function test_below_the_quantity_threshold_one_approval_is_enough(): void
    {
        $this->thresholds(quantity: '3');

        $this->assertSame(1, $this->line($this->variance('8'), $this->cable)->approvals_required);
    }

    public function test_reaching_the_value_threshold_requires_two_approvals(): void
    {
        $this->thresholds(value: '20');

        $this->assertSame(2, $this->line($this->variance('8'), $this->cable)->approvals_required);
    }

    public function test_below_the_value_threshold_one_approval_is_enough(): void
    {
        $this->thresholds(value: '21');

        $this->assertSame(1, $this->line($this->variance('8'), $this->cable)->approvals_required);
    }

    public function test_an_unknown_value_reaches_a_configured_value_threshold(): void
    {
        $this->thresholds(value: '1000000');
        $session = $this->started([$this->stand]);
        $this->record($session, $this->stand, '4');
        $session = $this->submit($session);

        $line = $this->line($session, $this->stand);
        $this->assertNull($line->variance_value);
        $this->assertSame(2, $line->approvals_required);
    }

    public function test_an_unknown_value_needs_one_approval_without_a_value_threshold(): void
    {
        $session = $this->started([$this->stand]);
        $this->record($session, $this->stand, '4');

        $this->assertSame(1, $this->line($this->submit($session), $this->stand)->approvals_required);
    }

    public function test_a_count_without_any_variance_goes_straight_to_approved_and_posts_nothing(): void
    {
        $this->thresholds(quantity: '0', value: '0');
        $session = $this->started();
        $this->record($session, $this->cable, '10');
        $this->record($session, $this->stand, '5');
        $this->record($session, $this->plug, '3');

        $session = $this->submit($session);

        $this->assertSame(InventoryCountStatus::Approved, $session->status);
        $this->assertSame(0, (int) DB::table('inventory_count_lines')->where('inventory_count_session_id', $session->id)->sum('approvals_required'));
        $this->postCount($session);
        $this->assertCount(0, $this->countMovements());
        $this->assertSame(InventoryCountStatus::Posted, $session->fresh()->status);
    }

    public function test_a_recount_starts_a_new_round_and_ignores_previous_approvals(): void
    {
        $this->thresholds(quantity: '2');
        $first = $this->approver();
        $originalCounter = $this->member(['inventory.counts.count', 'inventory.counts.approve']);
        $session = $this->started([$this->cable]);
        $this->record($session, $this->cable, '8', $originalCounter);
        $session = $this->submit($session);
        $this->approve($session, $first);

        $session = $this->recount($session, $this->cable);

        $line = $this->line($session, $this->cable);
        $this->assertSame(InventoryCountStatus::Counting, $session->status);
        $this->assertSame(2, $line->round);
        $this->assertSame(InventoryCountLineStatus::RecountRequested, $line->status);
        $this->assertNull($line->counted_quantity);
        $this->assertNull($line->variance_quantity);
        $this->assertNull($line->variance_value);
        $this->assertRefused(fn () => $this->submit($session), 'lines');

        $this->record($session, $this->cable, '7', $this->counter());
        $session = $this->submit($session);
        $this->assertSame('-3.0000', $this->line($session, $this->cable)->variance_quantity, 'Only the final round counts.');

        $this->approve($session, $first);
        $this->assertSame(InventoryCountStatus::Review, $session->fresh()->status, 'The round 1 approval does not count in round 2.');
        $this->approve($session, $originalCounter); // did not count the final round (D-C7a)
        $this->assertSame(InventoryCountStatus::Approved, $session->fresh()->status);
        $this->assertSame(3, DB::table('inventory_count_approvals')->count(), 'Approvals of earlier rounds are kept.');
    }

    /** Suspected bug: submit treats a line already `approved` (not sent back) as uncounted, so it can never be resubmitted. */
    public function test_resubmitting_after_a_partial_recount_keeps_already_approved_lines_bug_probe(): void
    {
        $session = $this->started([$this->cable, $this->stand]);
        $this->record($session, $this->cable, '8');
        $this->record($session, $this->stand, '4');
        $session = $this->submit($session);
        $approver = $this->approver();
        $this->approve($session, $approver, [(int) $this->line($session, $this->cable)->id]);

        $session = $this->recount($session, $this->stand);
        $this->record($session, $this->stand, '3');

        $session = $this->submit($session);
        $this->assertSame(InventoryCountStatus::Review, $session->status);
        $this->approve($session, $approver);
        $this->assertSame(InventoryCountStatus::Approved, $session->fresh()->status);
    }

    public function test_every_action_needs_its_own_permission(): void
    {
        $session = $this->started([$this->cable]);
        $entry = $this->record($session, $this->cable, '8');
        $line = $this->line($session, $this->cable);
        $records = app(RecordInventoryCountEntryAction::class);
        $review = app(ReviewInventoryCountAction::class);
        $actions = [
            'create' => ['inventory.counts.manage', fn (User $u) => app(SaveInventoryCountDraftAction::class)->execute($u, $this->organization, ['warehouse_id' => $this->warehouse->id])],
            'start' => ['inventory.counts.manage', fn (User $u) => app(StartInventoryCountAction::class)->execute($u, $session->fresh())],
            'submit' => ['inventory.counts.manage', fn (User $u) => app(SubmitInventoryCountAction::class)->execute($u, $session->fresh())],
            'recount' => ['inventory.counts.manage', fn (User $u) => $review->requestRecount($u, $session->fresh(), [$line->id], 'Motif')],
            'cancel' => ['inventory.counts.manage', fn (User $u) => app(CancelInventoryCountAction::class)->execute($u, $session->fresh(), 'Motif')],
            'record' => ['inventory.counts.count', fn (User $u) => $records->record($u, $line->fresh(), '1')],
            'void' => ['inventory.counts.count', fn (User $u) => $records->void($u, InventoryCountEntry::query()->withoutGlobalScopes()->findOrFail($entry->id), 'Motif')],
            'add found variant' => ['inventory.counts.count', fn (User $u) => $records->addFoundVariant($u, $session->fresh(), $this->stand->id)],
            'close' => ['inventory.counts.manage', fn (User $u) => app(CloseInventoryCountAction::class)->execute($u, $session->fresh())],
            'approve' => ['inventory.counts.approve', fn (User $u) => $review->approve($u, $session->fresh())],
            'post' => ['inventory.counts.post', fn (User $u) => app(PostInventoryCountAction::class)->execute($u, $session->fresh())],
        ];
        $sessions = InventoryCountSession::query()->withoutGlobalScopes()->count();

        foreach ($actions as $name => [$permission, $action]) {
            $user = $this->member(array_values(array_diff(self::ALL_COUNT_PERMISSIONS, [$permission])));
            $this->assertHttpStatus(403, fn () => $action($user), $name);
        }

        $this->assertSame($sessions, InventoryCountSession::query()->withoutGlobalScopes()->count());
        $this->assertSame(InventoryCountStatus::Counting, $session->fresh()->status);
        $this->assertDatabaseCount('inventory_count_entries', 1);
        $this->assertDatabaseCount('inventory_count_lines', 1);
    }

    public function test_another_organisation_cannot_act_on_a_session(): void
    {
        $session = $this->started([$this->cable]);
        $line = $this->line($session, $this->cable);
        $foreigner = User::factory()->create();
        $other = $this->createOrganization($foreigner, 'Autre');
        $this->activate($foreigner, $other);

        $this->assertHttpStatus(403, fn () => app(RecordInventoryCountEntryAction::class)->record($foreigner, $line, '1'));
        $this->assertHttpStatus(403, fn () => app(CancelInventoryCountAction::class)->execute($foreigner, $session->fresh(), 'Motif'));
        $this->assertHttpStatus(403, fn () => app(PostInventoryCountAction::class)->execute($foreigner, $session->fresh()));
        $this->assertHttpStatus(404, fn () => app(SaveInventoryCountDraftAction::class)->execute($foreigner, $other, ['title' => 'X'], $session->fresh()));
        $this->assertRefused(fn () => app(SaveInventoryCountDraftAction::class)->execute($foreigner, $other, ['warehouse_id' => $this->warehouse->id]), 'warehouse_id');
        $this->actingAs($foreigner)->get(route('inventory.counts.show', $session->id))->assertNotFound();
        $this->actingAs($foreigner)->post(route('inventory.counts.post', $session->id))->assertNotFound();
        $this->actingAs($foreigner)->post(route('inventory.counts.cancel', $session->id), ['reason' => 'Motif'])->assertNotFound();
        $this->assertDatabaseCount('inventory_count_entries', 0);
    }

    public function test_count_actions_do_not_exist_in_test_mode(): void
    {
        $session = $this->started([$this->cable]);
        $line = $this->line($session, $this->cable);
        $this->actingAs($this->owner);
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $this->get(route('inventory.stock.index'))->assertOk();
        $this->assertTrue(app(SandboxContext::class)->isSandbox(), 'Fixture: the request context is Test Mode.');

        $this->assertHttpStatus(404, fn () => app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organization, ['warehouse_id' => $this->warehouse->id]));
        $this->assertHttpStatus(404, fn () => app(RecordInventoryCountEntryAction::class)->record($this->owner, $line, '1'));
        $this->assertHttpStatus(404, fn () => app(PostInventoryCountAction::class)->execute($this->owner, $session));
        $this->assertHttpStatus(404, fn () => app(CancelInventoryCountAction::class)->execute($this->owner, $session, 'Motif'));
        $this->get(route('inventory.counts.index'))->assertRedirect('/test-mode');
        $this->get(route('inventory.counts.show', $session->id))->assertRedirect('/test-mode');
    }

    private function variance(string $counted): InventoryCountSession
    {
        $session = $this->started([$this->cable]);
        $this->record($session, $this->cable, $counted);

        return $this->submit($session);
    }
}
