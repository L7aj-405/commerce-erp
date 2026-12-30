<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Actions\Inventory\TransferInventoryAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryPeriodClosure;
use App\Models\InventoryPeriodSnapshot;
use App\Models\InventoryValuationEntry;
use App\Models\User;
use App\Services\Inventory\History\InventoryClosedPeriodGuard;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\InventoryHistoryTestCase;

/** INV-02 (R-20, R-21): period closing, snapshots, the closed-period guard and reopening. */
class InventoryPeriodClosureInv02Test extends InventoryHistoryTestCase
{
    public function test_closing_snapshots_equal_the_as_of_recomputation(): void
    {
        $this->at('2026-12-28');
        $this->receive($this->order('10', '20'), '10');
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '4', 'Réassort');
        $this->at('2026-12-29');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '2'); // after the closed day

        $closure = $this->closePeriod('2026-12-28');

        $snapshots = InventoryPeriodSnapshot::query()->withoutGlobalScopes()->where('inventory_period_closure_id', $closure->id)->get();
        $expected = $this->history()->quantitiesAsOf($this->organization->id, '2026-12-28');
        $warehouseRows = $snapshots->whereNotNull('warehouse_id');
        $this->assertCount(count($expected), $warehouseRows);
        foreach ($warehouseRows as $row) {
            $this->assertQuantity($expected[$row->warehouse_id.':'.$row->product_variant_id], $row->quantity);
        }
        $valuation = $this->history()->valuationAsOf($this->organization->id, '2026-12-28');
        $variantRows = $snapshots->whereNull('warehouse_id')->keyBy('product_variant_id');
        $this->assertCount(3, $variantRows);
        foreach ($variantRows as $variantId => $row) {
            $this->assertTrue($row->valuation_available);
            $this->assertQuantity($valuation[$variantId]['valued'], $row->valued_quantity);
            $this->assertQuantity($valuation[$variantId]['unvalued'], $row->unvalued_quantity);
            if ($valuation[$variantId]['value'] === null) {
                $this->assertNull($row->value);
            } else {
                $this->assertQuantity($valuation[$variantId]['value'], $row->value);
            }
            $this->assertQuantity('0', $row->untracked_quantity);
        }
        $this->assertNull($variantRows[$this->stand->id]->value);
        $this->assertNull($variantRows[$this->stand->id]->average_cost);
        $this->assertQuantity('28', $closure->total_quantity); // cable 20, stand 5, plug 3
        $this->assertQuantity('306', $closure->total_value); // 300 + 6
        $this->assertQuantity('5', $closure->unvalued_quantity);
        $this->assertSame($snapshots->count(), $closure->snapshot_rows);
        $this->assertNull($closure->period_start);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'inventory_period.closed')->count());
    }

    public function test_backdated_stock_writes_are_refused_after_closing_and_today_still_works(): void
    {
        $this->at('2026-12-29');
        $po = $this->order('10', '20');
        $this->closePeriod('2026-12-28');
        $movements = DB::table('inventory_movements')->count();
        $entries = DB::table('inventory_valuation_entries')->count();

        foreach ([self::DAY0, '2026-12-28'] as $day) {
            $this->assertRefused(fn () => $this->receive($po, '2', $day), 'occurred_at');
        }
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertSame($entries, DB::table('inventory_valuation_entries')->count());
        $this->assertQuantity('10', $this->onHand($this->cable));

        $this->receive($po, '2', '2026-12-29');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1');
        $this->assertQuantity('11', $this->onHand($this->cable));
    }

    public function test_a_valuation_entry_dated_in_a_closed_period_is_refused(): void
    {
        $this->at('2026-12-29');
        $this->closePeriod('2026-12-28');

        $entry = new InventoryValuationEntry;
        $entry->organization_id = $this->organization->id;
        $entry->effective_date = '2026-12-28';

        $this->assertRefused(fn () => $entry->save(), 'effective_date');
    }

    public function test_only_past_days_after_the_last_closing_can_be_closed(): void
    {
        $this->at('2026-12-30');
        $this->assertRefused(fn () => $this->closePeriod('2026-12-30'), 'period_end');
        $this->assertRefused(fn () => $this->closePeriod('2026-12-31'), 'period_end');
        $this->assertRefused(fn () => $this->closePeriod('pas-une-date'), 'period_end');

        $this->closePeriod('2026-12-28');
        $this->assertRefused(fn () => $this->closePeriod('2026-12-28'), 'period_end');
        $this->assertRefused(fn () => $this->closePeriod(self::DAY0), 'period_end');

        $next = $this->closePeriod('2026-12-29');
        $this->assertSame('2026-12-29', $next->period_start->toDateString());
    }

    public function test_an_open_count_dated_in_the_period_blocks_the_closing(): void
    {
        $this->started([$this->cable]); // counting, dated on day 0
        $this->at('2026-12-29');

        $this->assertRefused(fn () => $this->closePeriod('2026-12-28'), 'period_end');
        $this->assertSame(0, InventoryPeriodClosure::query()->withoutGlobalScopes()->count());

        $this->closePeriod('2026-12-26'); // before the count date
        $this->assertSame(1, InventoryPeriodClosure::query()->withoutGlobalScopes()->count());
    }

    public function test_only_the_last_closing_is_reopened_with_a_reason_and_its_snapshot_is_kept(): void
    {
        $this->at('2026-12-30');
        $first = $this->closePeriod(self::DAY0);
        $last = $this->closePeriod('2026-12-28');
        $rows = InventoryPeriodSnapshot::query()->withoutGlobalScopes()->where('inventory_period_closure_id', $last->id)->count();
        $this->assertGreaterThan(0, $rows);
        $action = app(ManageInventoryPeriodAction::class);

        $this->assertRefused(fn () => $action->reopen($this->owner, $first->fresh(), 'Motif suffisant'), 'closure');
        $this->assertRefused(fn () => $action->reopen($this->owner, $last->fresh(), '  '), 'reason');

        $reopened = $action->reopen($this->owner, $last->fresh(), 'Réception oubliée');

        $this->assertSame('reopened', $reopened->status);
        $this->assertSame('Réception oubliée', $reopened->reopen_reason);
        $this->assertSame($this->owner->id, (int) $reopened->reopened_by_user_id);
        $this->assertSame(self::DAY0, app(InventoryClosedPeriodGuard::class)->closedThrough($this->organization->id));
        $this->assertSame($rows, InventoryPeriodSnapshot::query()->withoutGlobalScopes()->where('inventory_period_closure_id', $last->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'inventory_period.reopened')->count());
        $this->assertRefused(fn () => $action->reopen($this->owner, $reopened->fresh(), 'Deuxième fois'), 'closure');

        $action->reopen($this->owner, $first->fresh(), 'Tout rouvrir');
        $this->assertNull(app(InventoryClosedPeriodGuard::class)->closedThrough($this->organization->id));
        $this->receive($this->order('1', '20'), '1', self::DAY0);
    }

    public function test_closings_and_snapshots_are_immutable(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod('2026-12-28');
        $snapshot = InventoryPeriodSnapshot::query()->withoutGlobalScopes()->firstOrFail();

        foreach ([
            function () use ($closure) {
                $model = $closure->fresh();
                $model->notes = 'retouche';
                $model->save();
            },
            fn () => $closure->fresh()->delete(),
            function () use ($snapshot) {
                $model = $snapshot->fresh();
                $model->quantity = '99';
                $model->save();
            },
            fn () => $snapshot->fresh()->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Closed period records must be immutable.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_closing_and_reopening_need_their_own_permissions(): void
    {
        $viewer = $this->member(['inventory.periods.view']);
        $closer = $this->member(['inventory.periods.view', 'inventory.periods.close']);
        $this->at('2026-12-29');

        $this->assertHttpStatus(403, fn () => $this->closePeriod('2026-12-28', $viewer), 'close');
        $closure = $this->closePeriod('2026-12-28', $closer);
        $this->assertHttpStatus(403, fn () => app(ManageInventoryPeriodAction::class)->reopen($closer, $closure, 'Sans le droit'), 'reopen');
        $this->assertSame('closed', $closure->fresh()->status);
    }

    public function test_periods_do_not_exist_in_test_mode(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);
        $this->mock(SandboxContext::class, fn ($mock) => $mock->shouldReceive('isSandbox')->andReturnTrue());

        $this->assertHttpStatus(404, fn () => $this->closePeriod('2026-12-28'), 'close');
        $this->assertHttpStatus(404, fn () => app(ManageInventoryPeriodAction::class)->reopen($this->owner, $closure, 'Mode test'), 'reopen');
    }

    public function test_another_organisation_is_not_affected_by_a_closing(): void
    {
        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner);
        $warehouse = $this->createWarehouse($other, 'Dépôt tiers');
        $variant = $this->createProduct($other, 'Micro', 'MIC-OTHER')->variants->firstOrFail();
        $this->at('2026-12-29');
        $closure = $this->closePeriod('2026-12-28');

        $this->rawMovement($other, $warehouse, $variant, '2', self::DAY0, $otherOwner);

        $this->assertNull(app(InventoryClosedPeriodGuard::class)->closedThrough($other->id));
        $this->assertRefused(fn () => $this->rawMovement($this->organization, $this->warehouse, $this->cable, '1', self::DAY0), 'occurred_at');
        $this->assertSame(0, InventoryPeriodSnapshot::query()->withoutGlobalScopes()->where('organization_id', $other->id)->count());
        $this->assertArrayNotHasKey($warehouse->id.':'.$variant->id, $this->history()->quantitiesAsOf($this->organization->id, '2026-12-28'));
        // A member of another organisation cannot reopen this closing.
        $this->activate($otherOwner, $other, $this->createStore($other, $otherOwner));
        $this->assertHttpStatus(403, fn () => app(ManageInventoryPeriodAction::class)->reopen($otherOwner, $closure, 'Intrusion'), 'cross tenant');
        $this->assertSame('closed', $closure->fresh()->status);
    }
}
