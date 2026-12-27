<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\Counts\CancelInventoryCountAction;
use App\Actions\Inventory\Counts\CloseInventoryCountAction;
use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Enums\InventoryMovementType;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventoryCountTestCase;

/**
 * ARCH-FIX-01: tenant isolation of the physical counts and period closings. Organisation A is the base fixture;
 * organisation B has its own warehouse, article and count sessions, which A's members must never read or change.
 */
class InventoryCountTenantIsolationArchFix01Test extends InventoryCountTestCase
{
    private const B_TABLES = [
        'inventory_count_sessions', 'inventory_count_lines', 'inventory_count_entries', 'inventory_count_approvals',
        'inventory_movements', 'inventory_balances', 'audit_logs',
    ];

    private User $ownerB;

    private Organization $organizationB;

    private Store $storeB;

    private Warehouse $warehouseB;

    private ProductVariant $cableB;

    private ProductVariant $standB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->ownerB = User::factory()->create();
        $this->organizationB = $this->createOrganization($this->ownerB, 'Organisation B');
        $this->storeB = $this->createStore($this->organizationB, $this->ownerB);
        $this->warehouseB = $this->createWarehouse($this->organizationB, 'Dépôt étranger');
        $this->cableB = $this->createProduct($this->organizationB, 'Câble B', 'CAB-B')->variants->firstOrFail();
        $this->standB = $this->createProduct($this->organizationB, 'Pied B', 'STD-B')->variants->firstOrFail();
        $this->activate($this->ownerB, $this->organizationB, $this->storeB);
        foreach ([[$this->cableB, '40'], [$this->standB, '30']] as [$variant, $quantity]) {
            app(OpeningStockAction::class)->execute($this->ownerB, $this->organizationB, $this->warehouseB, $variant, $quantity, 'Ouverture', null, '10');
        }
    }

    public function test_every_count_action_of_a_member_of_another_organisation_is_refused_and_changes_nothing(): void
    {
        $draft = $this->draftB($this->standB);
        $counting = $this->startedB($this->cableB, InventoryCountMode::Frozen);
        $entry = app(RecordInventoryCountEntryAction::class)->record($this->ownerB, $this->line($counting, $this->cableB), '39');
        $line = $this->line($counting, $this->cableB);
        $before = $this->rowsOfB();
        $record = app(RecordInventoryCountEntryAction::class);
        $review = app(ReviewInventoryCountAction::class);

        $attempts = [
            'save draft with B' => fn () => app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organizationB->fresh(), ['warehouse_id' => $this->warehouseB->id], $draft->fresh()),
            'create in B' => fn () => app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organizationB->fresh(), ['warehouse_id' => $this->warehouseB->id]),
            'start' => fn () => app(StartInventoryCountAction::class)->execute($this->owner, $draft->fresh()),
            'record entry' => fn () => $record->record($this->owner, $line->fresh(), '1'),
            'void entry' => fn () => $record->void($this->owner, $entry->fresh(), 'Tentative étrangère'),
            'add found variant' => fn () => $record->addFoundVariant($this->owner, $counting->fresh(), (int) $this->standB->id),
            'submit' => fn () => app(SubmitInventoryCountAction::class)->execute($this->owner, $counting->fresh()),
            'request recount' => fn () => $review->requestRecount($this->owner, $counting->fresh(), [(int) $line->id], 'Tentative étrangère'),
            'approve' => fn () => $review->approve($this->owner, $counting->fresh(), [(int) $line->id]),
            'post' => fn () => app(PostInventoryCountAction::class)->execute($this->owner, $counting->fresh()),
            'cancel' => fn () => app(CancelInventoryCountAction::class)->execute($this->owner, $counting->fresh(), 'Tentative étrangère'),
            'close' => fn () => app(CloseInventoryCountAction::class)->execute($this->owner, $counting->fresh()),
        ];
        foreach ($attempts as $label => $attempt) {
            $this->assertHttpStatus(403, $attempt, $label);
            $this->assertSame($before, $this->rowsOfB(), $label);
        }
        // A draft of another organisation passed along with one's own organisation is not found.
        $this->assertHttpStatus(404, fn () => app(SaveInventoryCountDraftAction::class)->execute(
            $this->owner, $this->organization->fresh(), ['warehouse_id' => $this->warehouse->id], $draft->fresh()), 'foreign draft in own organisation');
        $this->assertSame($before, $this->rowsOfB());
    }

    public function test_every_count_route_answers_not_found_for_a_session_of_another_organisation(): void
    {
        $session = $this->startedB($this->cableB, InventoryCountMode::Frozen);
        $entry = app(RecordInventoryCountEntryAction::class)->record($this->ownerB, $this->line($session, $this->cableB), '39');
        $line = $this->line($session, $this->cableB);
        $before = $this->rowsOfB();
        $this->actingAs($this->owner);
        $id = $session->id;

        foreach (['show', 'edit', 'archive'] as $name) {
            $this->get(route("inventory.counts.{$name}", $id))->assertNotFound();
        }
        foreach (['sheet', 'variance'] as $name) {
            foreach (['pdf', 'xlsx'] as $format) {
                $this->get(route("inventory.counts.{$name}", [$id, $format]))->assertNotFound();
            }
        }
        $this->put(route('inventory.counts.update', $id), ['warehouse_id' => $this->warehouse->id])->assertNotFound();
        $posts = [
            'start' => [], 'entries.store' => ['line_id' => $line->id, 'quantity' => '1'],
            'found.store' => ['product_variant_id' => $this->standB->id], 'submit' => [],
            'recount' => ['line_ids' => [$line->id], 'reason' => 'Tentative'], 'approve' => ['line_ids' => [$line->id]],
            'post' => [], 'cancel' => ['reason' => 'Tentative'], 'close' => [],
        ];
        foreach ($posts as $name => $payload) {
            $this->post(route("inventory.counts.{$name}", $id), $payload)->assertNotFound();
        }
        $this->post(route('inventory.counts.entries.void', [$id, $entry->id]), ['reason' => 'Tentative'])->assertNotFound();

        $this->assertSame($before, $this->rowsOfB());
    }

    public function test_line_and_entry_ids_of_another_organisation_are_never_approved_recounted_or_written(): void
    {
        $sessionB = $this->startedB($this->cableB, InventoryCountMode::CutOff);
        $entryB = app(RecordInventoryCountEntryAction::class)->record($this->ownerB, $this->line($sessionB, $this->cableB), '39');
        app(SubmitInventoryCountAction::class)->execute($this->ownerB, $sessionB->fresh());
        $lineB = $this->line($sessionB, $this->cableB);

        $session = $this->started([$this->cable]);
        $this->record($session, $this->cable, '9');
        $session = $this->submit($session);
        $approver = $this->approver();
        $before = $this->rowsOfB();

        $result = $this->approve($session, $approver, [(int) $lineB->id]);
        $this->assertSame([], $result['approved']);
        $this->assertRefused(fn () => app(ReviewInventoryCountAction::class)->requestRecount($this->owner, $session->fresh(), [(int) $lineB->id], 'Recompter'), 'lines');

        $this->actingAs($approver)->post(route('inventory.counts.approve', $session->id), ['line_ids' => [$lineB->id]])->assertSessionHasErrors('lines');
        $this->actingAs($this->owner)->post(route('inventory.counts.recount', $session->id), ['line_ids' => [$lineB->id], 'reason' => 'Recompter'])
            ->assertSessionHasErrors('lines');

        $this->assertSame(InventoryCountStatus::Review, $session->fresh()->status);
        $this->assertNotSame('approved', $this->line($session, $this->cable)->status->value);
        $this->assertSame(0, DB::table('inventory_count_approvals')->count());
        $this->assertSame($before, $this->rowsOfB());

        // Same ids through a session of one's own that is open for counting.
        $open = $this->started([$this->stand]);
        $this->actingAs($this->owner)->post(route('inventory.counts.entries.store', $open->id), ['line_id' => $lineB->id, 'quantity' => '1'])->assertNotFound();
        $this->actingAs($this->owner)->post(route('inventory.counts.entries.void', [$open->id, $entryB->id]), ['reason' => 'Tentative'])->assertNotFound();
        $this->actingAs($this->owner)->post(route('inventory.counts.found.store', $open->id), ['product_variant_id' => $this->standB->id])
            ->assertSessionHasErrors('product_variant_id');

        $this->assertSame($before, $this->rowsOfB());
    }

    public function test_a_frozen_count_of_another_organisation_never_blocks_and_the_refusal_names_only_the_own_session(): void
    {
        // Two earlier drafts in B so that B's frozen session number cannot equal A's first number.
        $this->draftB($this->standB);
        $this->draftB($this->standB);
        $sessionB = $this->startedB($this->cableB, InventoryCountMode::Frozen);

        $this->adjustA($this->cable, InventoryMovementType::AdjustmentOut, '1');
        $this->assertSame('9.0000', $this->onHand($this->cable));

        $session = $this->started([$this->cable], ['mode' => InventoryCountMode::Frozen->value]);
        $this->assertNotSame($sessionB->session_number, $session->session_number);
        $messages = collect($this->assertRefused(fn () => $this->adjustA($this->cable, InventoryMovementType::AdjustmentIn, '1'))->errors())->flatten()->implode(' ');
        $this->assertStringContainsString($session->session_number, $messages);
        $this->assertStringNotContainsString($sessionB->session_number, $messages);
    }

    public function test_a_foreign_freeze_marker_never_discloses_the_other_organisations_session_number(): void
    {
        $this->draftB($this->standB);
        $sessionB = $this->startedB($this->cableB, InventoryCountMode::Frozen);
        // Corrupt data: A's balance points at B's session. It stays refused, without naming B's session.
        DB::table('inventory_balances')->where('organization_id', $this->organization->id)->where('product_variant_id', $this->cable->id)
            ->update(['count_freeze_session_id' => $sessionB->id]);

        $messages = collect($this->assertRefused(fn () => $this->adjustA($this->cable, InventoryMovementType::AdjustmentIn, '1'))->errors())->flatten()->implode(' ');

        $this->assertStringContainsString('#'.$sessionB->id, $messages);
        $this->assertStringNotContainsString($sessionB->session_number, $messages);
    }

    public function test_starting_and_posting_a_frozen_count_touches_only_the_own_organisation(): void
    {
        $sessionB = $this->startedB($this->cableB, InventoryCountMode::Frozen);
        $before = $this->rowsOfB();

        $session = $this->started([$this->cable], ['mode' => InventoryCountMode::Frozen->value]);

        $marked = DB::table('inventory_balances')->where('count_freeze_session_id', $session->id)->get();
        $this->assertNotEmpty($marked);
        $this->assertSame([(int) $this->organization->id], $marked->pluck('organization_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame($before, $this->rowsOfB());

        $this->record($session, $this->cable, '9');
        $session = $this->submit($session);
        $this->approve($session, $this->approver());
        $movements = (int) DB::table('inventory_movements')->max('id');
        $this->postCount($session);

        $written = DB::table('inventory_movements')->where('id', '>', $movements)->get();
        $this->assertCount(1, $written);
        $this->assertSame((int) $this->organization->id, (int) $written->first()->organization_id);
        $this->assertSame(0, DB::table('inventory_balances')->where('count_freeze_session_id', $session->id)->count());
        $this->assertSame((int) $sessionB->id, (int) DB::table('inventory_balances')->where('organization_id', $this->organizationB->id)
            ->where('product_variant_id', $this->cableB->id)->value('count_freeze_session_id'));
        // Balances, movements and count rows of B are identical (audit rows of B too: nothing was recorded for it).
        $this->assertSame($before, $this->rowsOfB());
    }

    public function test_closing_a_period_writes_only_the_own_organisation(): void
    {
        $closureB = app(ManageInventoryPeriodAction::class)->close($this->ownerB, $this->organizationB->fresh(), $this->travelPastTheOpenings());
        // An open count of B dated inside A's period must not block A.
        app(StartInventoryCountAction::class)->execute($this->ownerB, $this->draftB($this->standB, InventoryCountMode::CutOff, '2026-12-28'));
        $lockB = (array) DB::table('inventory_period_locks')->where('organization_id', $this->organizationB->id)->first();
        $rowB = (array) DB::table('inventory_period_closures')->where('id', $closureB->id)->first();
        $snapshotsB = DB::table('inventory_period_snapshots')->where('organization_id', $this->organizationB->id)->count();

        $closure = app(ManageInventoryPeriodAction::class)->close($this->owner, $this->organization->fresh(), '2026-12-28');

        $snapshots = DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->get();
        $this->assertNotEmpty($snapshots);
        $this->assertSame([(int) $this->organization->id], $snapshots->pluck('organization_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertEmpty(array_intersect($snapshots->pluck('product_variant_id')->all(), [$this->cableB->id, $this->standB->id]));
        $this->assertSame('18.0000', $this->quantity($closure->total_quantity));
        $this->assertSame($lockB, (array) DB::table('inventory_period_locks')->where('organization_id', $this->organizationB->id)->first());
        $this->assertSame($rowB, (array) DB::table('inventory_period_closures')->where('id', $closureB->id)->first());
        $this->assertSame($snapshotsB, DB::table('inventory_period_snapshots')->where('organization_id', $this->organizationB->id)->count());
        $this->assertStringStartsWith('2026-12-28', (string) DB::table('inventory_period_locks')->where('organization_id', $this->organization->id)->value('closed_through'));
    }

    public function test_a_closing_of_another_organisation_can_neither_be_shown_nor_reopened(): void
    {
        $closureB = app(ManageInventoryPeriodAction::class)->close($this->ownerB, $this->organizationB->fresh(), $this->travelPastTheOpenings());
        $rowB = (array) DB::table('inventory_period_closures')->where('id', $closureB->id)->first();
        $lockB = (array) DB::table('inventory_period_locks')->where('organization_id', $this->organizationB->id)->first();

        $this->actingAs($this->owner)->get(route('inventory.history.closures.show', $closureB->id))->assertNotFound();
        $this->actingAs($this->owner)->post(route('inventory.history.closures.reopen', $closureB->id), ['reason' => 'Tentative étrangère'])->assertNotFound();
        $this->assertHttpStatus(403, fn () => app(ManageInventoryPeriodAction::class)->reopen($this->owner, $closureB->fresh(), 'Tentative étrangère'));
        $this->assertHttpStatus(403, fn () => app(ManageInventoryPeriodAction::class)->close($this->owner, $this->organizationB->fresh(), '2026-12-28'));

        $this->assertSame($rowB, (array) DB::table('inventory_period_closures')->where('id', $closureB->id)->first());
        $this->assertSame($lockB, (array) DB::table('inventory_period_locks')->where('organization_id', $this->organizationB->id)->first());
    }

    /** Travel two days past the openings so that both of those days can be closed; returns the opening day. */
    private function travelPastTheOpenings(): string
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00'));

        return '2026-12-27';
    }

    private function draftB(ProductVariant $variant, InventoryCountMode $mode = InventoryCountMode::CutOff, ?string $countDate = null): InventoryCountSession
    {
        return app(SaveInventoryCountDraftAction::class)->execute($this->ownerB, $this->organizationB->fresh(), [
            'warehouse_id' => $this->warehouseB->id, 'mode' => $mode->value, 'scope' => ['product_ids' => [$variant->product_id]],
        ] + ($countDate === null ? [] : ['count_date' => $countDate]))->fresh();
    }

    private function startedB(ProductVariant $variant, InventoryCountMode $mode): InventoryCountSession
    {
        return app(StartInventoryCountAction::class)->execute($this->ownerB, $this->draftB($variant, $mode))->fresh();
    }

    private function adjustA(ProductVariant $variant, InventoryMovementType $type, string $quantity): void
    {
        app(AdjustInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $variant, $type, $quantity, 'Ajustement de test');
    }

    /** @return array<string, list<array<string, mixed>>> every row of organisation B that a count may touch */
    private function rowsOfB(): array
    {
        $rows = [];
        foreach (self::B_TABLES as $table) {
            $rows[$table] = DB::table($table)->where('organization_id', $this->organizationB->id)->orderBy('id')->get()
                ->map(fn (object $row) => (array) $row)->all();
        }

        return $rows;
    }
}
