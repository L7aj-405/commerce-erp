<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\Counts\CancelInventoryCountAction;
use App\Actions\Inventory\Counts\CloseInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountApproval;
use App\Models\InventoryCountEntry;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Support\InventoryCountTestCase;

/** INV-01: create → start → count → submit → approve → post → close, plus cancellation and immutability. */
class InventoryCountLifecycleInv01Test extends InventoryCountTestCase
{
    public function test_starting_snapshots_only_the_balances_in_scope_and_dates_the_count_today(): void
    {
        $unused = $this->createProduct($this->organization, 'Sans stock', 'NO-BAL')->variants->firstOrFail();
        $annexOnly = $this->createProduct($this->organization, 'Annexe', 'ANNEX')->variants->firstOrFail();
        $this->opening($annexOnly, '4', '1', $this->annex);
        $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '2');

        $draft = $this->draft([], ['count_date' => '2026-12-01']);
        $this->assertSame(InventoryCountStatus::Draft, $draft->status);
        $this->assertMatchesRegularExpression('/^INV-2026-\d{4}$/', $draft->session_number);
        $this->assertDatabaseCount('inventory_count_lines', 0);

        $session = app(StartInventoryCountAction::class)->execute($this->owner, $draft->fresh())->fresh();

        $this->assertSame(InventoryCountStatus::Counting, $session->status);
        $this->assertSame('2026-12-27', $session->count_date->toDateString());
        $this->assertSame(3, $session->line_count);
        $ids = InventoryCountLine::query()->withoutGlobalScopes()->where('inventory_count_session_id', $session->id)->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $this->assertEqualsCanonicalizing([$this->cable->id, $this->stand->id, $this->plug->id], $ids);
        $this->assertNotContains($unused->id, $ids);
        $this->assertNotContains($annexOnly->id, $ids);

        $cable = $this->line($session, $this->cable);
        $this->assertSame('10.0000', $cable->snapshot_on_hand);
        $this->assertSame('2.0000', $cable->snapshot_reserved);
        $this->assertSame('0.0000', $cable->snapshot_in_transit);
        $this->assertSame('0.0000', $cable->snapshot_quarantine);
        $this->assertSame('10.0000', $cable->snapshot_average_cost);
        $this->assertNull($this->line($session, $this->stand)->snapshot_average_cost, 'An unknown average is never zero.');
        $this->assertDatabaseMissing('inventory_balances', ['organization_id' => $this->organization->id, 'count_freeze_session_id' => $session->id]);
    }

    public function test_entries_of_several_counters_are_summed_and_voided_entries_are_excluded(): void
    {
        $session = $this->started([$this->cable]);
        $first = $this->counter();
        $second = $this->counter();
        $entryA = $this->record($session, $this->cable, '4', $first);
        $this->record($session, $this->cable, '3', $second);
        $this->assertSame('7.0000', $this->line($session, $this->cable)->counted_quantity);
        $this->assertSame('10.0000', $this->line($session, $this->cable)->expected_quantity);

        $void = app(RecordInventoryCountEntryAction::class)->void($first, $entryA, 'Mauvaise zone');

        $this->assertSame($entryA->id, (int) $void->voids_entry_id);
        $line = $this->line($session, $this->cable);
        $this->assertSame('3.0000', $line->counted_quantity);
        $this->assertSame(InventoryCountLineStatus::Counted, $line->status);
        $this->assertSame(3, InventoryCountEntry::query()->withoutGlobalScopes()->where('inventory_count_line_id', $line->id)->count(), 'Entries are append-only.');
        $this->assertRefused(fn () => app(RecordInventoryCountEntryAction::class)->void($first, $entryA->fresh(), 'Encore'), 'entry');
        $this->assertRefused(fn () => app(RecordInventoryCountEntryAction::class)->void($first, $void->fresh(), 'Annuler l’annulation'), 'entry');
    }

    public function test_voiding_the_only_entry_returns_the_line_to_pending(): void
    {
        $session = $this->started([$this->cable]);
        $entry = $this->record($session, $this->cable, '4');

        app(RecordInventoryCountEntryAction::class)->void($this->owner, $entry, 'Erreur');

        $line = $this->line($session, $this->cable);
        $this->assertSame(InventoryCountLineStatus::Pending, $line->status);
        $this->assertNull($line->counted_quantity);
        $this->assertNull($line->expected_quantity);
    }

    public function test_a_counter_cannot_void_the_entry_of_another_counter(): void
    {
        $session = $this->started([$this->cable]);
        $entry = $this->record($session, $this->cable, '4', $this->counter());

        $this->assertRefused(fn () => app(RecordInventoryCountEntryAction::class)->void($this->counter(), $entry, 'Pas la mienne'), 'entry');

        $this->assertSame('4.0000', $this->line($session, $this->cable)->counted_quantity);
    }

    public function test_a_negative_quantity_is_refused(): void
    {
        $session = $this->started([$this->cable]);

        $this->assertRefused(fn () => $this->record($session, $this->cable, '-1'), 'quantity');

        $this->assertDatabaseCount('inventory_count_entries', 0);
    }

    public function test_submit_is_refused_while_a_line_is_not_counted(): void
    {
        $session = $this->started();
        $this->record($session, $this->cable, '10');

        $this->assertRefused(fn () => $this->submit($session), 'lines');

        $this->assertSame(InventoryCountStatus::Counting, $session->fresh()->status);
    }

    public function test_submit_computes_variance_and_value_and_leaves_an_unknown_value_null(): void
    {
        $session = $this->countedSession();

        $session = $this->submit($session);

        $this->assertSame(InventoryCountStatus::Review, $session->status);
        $cable = $this->line($session, $this->cable);
        $this->assertSame('-2.0000', $cable->variance_quantity);
        $this->assertSame(0, bccomp((string) $cable->variance_value, '-20', 4));
        $this->assertSame('10.0000', $cable->variance_unit_cost);
        $stand = $this->line($session, $this->stand);
        $this->assertSame('1.0000', $stand->variance_quantity);
        $this->assertNull($stand->variance_value, 'Unknown value is null, never 0 (INV-C6).');
        $this->assertNull($stand->variance_unit_cost);
        $plug = $this->line($session, $this->plug);
        $this->assertSame('0.0000', $plug->variance_quantity);
        $this->assertSame(0, bccomp((string) $plug->variance_value, '0', 4));
        $this->assertSame(0, $plug->approvals_required);
    }

    public function test_posting_creates_one_movement_per_non_zero_line_and_values_it(): void
    {
        $session = $this->approvedSession();
        $this->travelTo(now()->addDays(2));

        $session = $this->postCount($session);

        $this->assertSame(InventoryCountStatus::Posted, $session->status);
        $movements = $this->countMovements();
        $this->assertCount(2, $movements, 'INV-C1: one per non-zero line, none for the zero line.');
        $sum = '0';
        foreach ([[$this->cable, '-2.0000', 'adjustment_out'], [$this->stand, '1.0000', 'adjustment_in']] as [$variant, $quantity, $type]) {
            $line = $this->line($session, $variant);
            $movement = $movements->firstWhere('reference_id', $line->id);
            $this->assertNotNull($movement);
            $this->assertSame($type, $movement->movement_type);
            $this->assertSame($quantity, $this->quantity($movement->quantity));
            $this->assertStringStartsWith($session->count_date->toDateString(), (string) $movement->occurred_at);
            $this->assertSame((int) $movement->id, (int) $line->posted_movement_id);
            $this->assertSame(InventoryCountLineStatus::Posted, $line->status);
            $sum = bcadd($sum, (string) $movement->quantity, 4);
        }
        $this->assertSame('-1.0000', $sum);
        $this->assertNull($this->line($session, $this->plug)->posted_movement_id);
        $this->assertSame('8.0000', $this->onHand($this->cable));
        $this->assertSame('6.0000', $this->onHand($this->stand));
        $this->assertSame('3.0000', $this->onHand($this->plug));

        $entries = DB::table('inventory_valuation_entries')->whereIn('inventory_movement_id', $movements->pluck('id'))->get();
        $out = $entries->firstWhere('inventory_movement_id', $movements->firstWhere('movement_type', 'adjustment_out')->id);
        $this->assertSame(0, bccomp((string) $out->value_delta, '-20', 4));
        $this->assertSame(0, bccomp((string) $out->unit_cost, '10', 4));
        $in = $entries->firstWhere('inventory_movement_id', $movements->firstWhere('movement_type', 'adjustment_in')->id);
        $this->assertNull($in->unit_cost);
        $this->assertSame('no_average', $in->unvalued_reason);
    }

    public function test_a_second_posting_is_refused(): void
    {
        $session = $this->postCount($this->approvedSession());

        $this->assertRefused(fn () => $this->postCount($session), 'status');

        $this->assertCount(2, $this->countMovements());
        $this->assertSame('8.0000', $this->onHand($this->cable));
    }

    public function test_only_an_approved_session_can_be_posted(): void
    {
        $session = $this->submit($this->countedSession());

        $this->assertRefused(fn () => $this->postCount($session), 'status');

        $this->assertCount(0, $this->countMovements());
    }

    public function test_closing_archives_the_final_report_and_freezes_the_session(): void
    {
        Storage::fake(CloseInventoryCountAction::disk());
        $session = $this->postCount($this->approvedSession());
        $tampered = $session->fresh();
        $tampered->title = 'Modifié';
        $this->assertLogicException(fn () => $tampered->save());

        $closed = app(CloseInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();

        $this->assertSame(InventoryCountStatus::Closed, $closed->status);
        $this->assertSame($this->owner->id, (int) $closed->closed_by_user_id);
        $this->assertNotNull($closed->closed_at);
        Storage::disk(CloseInventoryCountAction::disk())->assertExists($closed->archive_path);
        $this->assertSame(hash('sha256', Storage::disk(CloseInventoryCountAction::disk())->get($closed->archive_path)), $closed->archive_sha256);
        $this->assertRefused(fn () => app(CloseInventoryCountAction::class)->execute($this->owner, $closed->fresh()), 'status');
        $closed->notes = 'Trop tard';
        $this->assertLogicException(fn () => $closed->save());
        $this->assertLogicException(fn () => $session->fresh()->delete());
    }

    public function test_only_a_posted_session_can_be_closed(): void
    {
        Storage::fake(CloseInventoryCountAction::disk());
        $session = $this->approvedSession();

        $this->assertRefused(fn () => app(CloseInventoryCountAction::class)->execute($this->owner, $session), 'status');

        $this->assertSame([], Storage::disk(CloseInventoryCountAction::disk())->allFiles());
    }

    public function test_a_posted_session_is_immutable_in_models_and_actions(): void
    {
        $session = $this->postCount($this->approvedSession());
        $line = $this->line($session, $this->cable);
        $entry = InventoryCountEntry::query()->withoutGlobalScopes()->where('inventory_count_line_id', $line->id)->firstOrFail();

        $line->counted_quantity = '99';
        $this->assertLogicException(fn () => $line->save());
        $entry->quantity = '99';
        $this->assertLogicException(fn () => $entry->save());
        $this->assertLogicException(fn () => $entry->fresh()->delete());
        $approval = InventoryCountApproval::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertLogicException(fn () => $approval->delete());

        $this->assertRefused(fn () => $this->record($session, $this->cable, '1'), 'status');
        $this->assertRefused(fn () => $this->recount($session, $this->cable), 'status');
        $this->assertRefused(fn () => app(ReviewInventoryCountAction::class)->approve($this->approver(), $session->fresh()), 'status');
        $this->assertRefused(fn () => app(CancelInventoryCountAction::class)->execute($this->owner, $session->fresh(), 'Trop tard'), 'status');
        $this->assertRefused(fn () => app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organization, ['title' => 'X'], $session->fresh()), 'status');
    }

    public function test_cancelling_leaves_stock_unchanged_and_lifts_the_freeze(): void
    {
        $session = $this->started([], ['mode' => InventoryCountMode::Frozen->value]);
        $this->record($session, $this->cable, '1');
        $this->assertSame(3, DB::table('inventory_balances')->where('count_freeze_session_id', $session->id)->count());
        $movements = DB::table('inventory_movements')->count();

        app(CancelInventoryCountAction::class)->execute($this->owner, $session->fresh(), 'Campagne reportée');

        $this->assertSame(InventoryCountStatus::Cancelled, $session->fresh()->status);
        $this->assertSame(0, DB::table('inventory_balances')->whereNotNull('count_freeze_session_id')->count());
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertSame('10.0000', $this->onHand($this->cable));
        $this->assertRefused(fn () => $this->record($session, $this->cable, '1'), 'status');
        $this->assertRefused(fn () => $this->postCount($session), 'status');
        $cancelled = $session->fresh();
        $cancelled->title = 'X';
        $this->assertLogicException(fn () => $cancelled->save());
    }

    public function test_a_variant_found_on_the_shelf_is_added_and_posted(): void
    {
        $found = $this->createProduct($this->organization, 'Trouvé', 'FOUND')->variants->firstOrFail();
        $session = $this->started([$this->cable]);
        $action = app(RecordInventoryCountEntryAction::class);

        $line = $action->addFoundVariant($this->owner, $session->fresh(), $found->id);
        $again = $action->addFoundVariant($this->owner, $session->fresh(), $found->id);

        $this->assertSame($line->id, $again->id);
        $this->assertTrue($line->added_during_count);
        $this->assertSame('0.0000', $line->fresh()->snapshot_on_hand);
        $this->assertSame(2, $session->fresh()->line_count);
        $this->record($session, $this->cable, '10');
        $this->record($session, $found, '4');
        $session = $this->submit($session);
        $this->assertSame('4.0000', $this->line($session, $found)->variance_quantity);
        $this->assertNull($this->line($session, $found)->variance_value);
        $this->approve($session, $this->approver());
        $this->postCount($session);
        $this->assertSame('4.0000', $this->onHand($found));
        $this->assertCount(1, $this->countMovements());
    }

    private function countedSession(): InventoryCountSession
    {
        $session = $this->started();
        $this->record($session, $this->cable, '8');
        $this->record($session, $this->stand, '6');
        $this->record($session, $this->plug, '3');

        return $session;
    }

    private function approvedSession(): InventoryCountSession
    {
        $session = $this->submit($this->countedSession());
        $this->approve($session, $this->approver());

        return $session->fresh();
    }

    private function assertLogicException(callable $attempt): void
    {
        try {
            $attempt();
        } catch (LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected a LogicException.');
    }
}
