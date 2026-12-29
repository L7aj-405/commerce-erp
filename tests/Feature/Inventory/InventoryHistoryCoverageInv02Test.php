<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ConsumeReservationAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Actions\Inventory\TransferInventoryAction;
use App\Actions\Procurement\Receipts\ResolveSupplierQuarantineAction;
use App\Actions\Procurement\Receipts\ReverseGoodsReceiptAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Enums\InventoryMovementType;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryPeriodClosure;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Services\Inventory\History\InventoryClosedPeriodGuard;
use App\Services\Inventory\History\InventoryPeriodReconciliation;
use App\Services\Inventory\InventoryHistoryViews;
use App\Services\Inventory\Valuation\ValuationMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InventoryHistoryTestCase;

/** INV-02 complementary coverage: as-of history, unknown versus zero, reconciliation chaining, comparison and closings. */
class InventoryHistoryCoverageInv02Test extends InventoryHistoryTestCase
{
    public function test_quantities_as_of_several_days_for_each_warehouse_and_the_organisation(): void
    {
        $this->at('2026-12-28');
        $this->receive($this->order('10', '20'), '10', warehouse: $this->annex);
        $this->at('2026-12-29');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '2');

        $this->assertSame([], $this->history()->quantitiesAsOf($this->organization->id, '2026-12-26'), 'Before the first movement.');
        foreach ([self::DAY0 => ['10', null, '10'], '2026-12-28' => ['10', '10', '20'], '2026-12-29' => ['8', '10', '18']] as $day => [$a, $b, $total]) {
            $perWarehouse = $this->cableRows($day, InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE);
            $this->assertQuantity($a, $perWarehouse[$this->warehouse->id] ?? null, "A on {$day}");
            if ($b === null) {
                $this->assertArrayNotHasKey($this->annex->id, $perWarehouse, "B on {$day}");
            } else {
                $this->assertQuantity($b, $perWarehouse[$this->annex->id] ?? null, "B on {$day}");
            }
            $this->assertQuantity($total, $this->cableRows($day, InventoryPeriodReconciliation::GROUP_VARIANT)[0] ?? null, "Organisation on {$day}");
        }
    }

    public function test_a_movement_counts_on_its_effective_day_not_on_its_creation_day(): void
    {
        $legacy = $this->variant('Ancien ampli', 'OLD-AMP');
        $this->at('2026-12-30');
        $this->rawMovement($this->organization, $this->warehouse, $legacy, '3', '2026-12-28'); // backdated
        $this->rawMovement($this->organization, $this->warehouse, $legacy, '2'); // no occurred_at: creation day

        foreach ([self::DAY0 => '0', '2026-12-28' => '3', '2026-12-29' => '3', '2026-12-30' => '5'] as $day => $quantity) {
            $this->assertQuantity($quantity, $this->quantityAsOf($day, $legacy), $day);
        }
    }

    public function test_the_historical_average_and_value_are_not_changed_by_later_prices(): void
    {
        $this->at('2026-12-28');
        $first = $this->order('10', '20');
        $this->receive($first, '10');
        $this->at('2026-12-29');
        $reservation = $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '4');
        app(ConsumeReservationAction::class)->execute($this->owner, $this->organization, $reservation);
        $this->at('2026-12-30');
        $this->receive($this->order('4', '30'), '4');

        DB::table('product_variants')->where('id', $this->cable->id)->update(['purchase_price' => '999']);
        DB::table('purchase_order_lines')->where('purchase_order_id', $first->id)->update(['unit_price' => '999']);

        $expected = [self::DAY0 => ['10', '100', '10'], '2026-12-28' => ['20', '300', '15'], '2026-12-29' => ['16', '240', '15'], '2026-12-30' => ['20', '360', '18']];
        foreach ($expected as $day => [$quantity, $value, $average]) {
            $row = collect($this->views()->asOf($this->organization->fresh(), $day, InventoryPeriodReconciliation::GROUP_VARIANT, [], true))
                ->firstWhere('product_variant_id', $this->cable->id);
            $this->assertQuantity($quantity, $row['quantity'], "quantity {$day}");
            $this->assertQuantity($value, $row['value'], "value {$day}");
            $this->assertQuantity($average, $row['average'], "average {$day}");
            $this->assertSame('valued', $row['valuation_status'], $day);
        }
    }

    public function test_a_genuine_zero_cost_an_unknown_cost_and_untracked_history_stay_distinct(): void
    {
        [$free, $legacy] = $this->zeroCostAndUntracked();

        $asOf = collect($this->views()->asOf($this->organization->fresh(), self::DAY0, InventoryPeriodReconciliation::GROUP_VARIANT, [], true))->keyBy('product_variant_id');
        $this->assertSame('0.0000', $asOf[$free->id]['value']);
        $this->assertSame('0.0000', $asOf[$free->id]['average']);
        $this->assertSame('valued', $asOf[$free->id]['valuation_status']);
        $this->assertNull($asOf[$this->stand->id]['value']);
        $this->assertNull($asOf[$this->stand->id]['average']);
        $this->assertSame('unvalued', $asOf[$this->stand->id]['valuation_status']);
        $this->assertNull($asOf[$legacy->id]['value']);
        $this->assertNull($asOf[$legacy->id]['average']);
        $this->assertSame('untracked', $asOf[$legacy->id]['valuation_status']);

        $report = $this->views()->reconciliation($this->organization->fresh(), self::DAY0, self::DAY0, InventoryPeriodReconciliation::GROUP_VARIANT, [], true);
        $zero = $this->row($report, $free);
        $this->assertSame('0.0000', $zero['closing_value']);
        $this->assertQuantity('0', $zero['closing_unvalued_quantity']);
        $this->assertQuantity('0', $zero['closing_untracked_quantity']);
        $this->assertNotContains('unvalued', $zero['flags']);
        $unknown = $this->row($report, $this->stand);
        $this->assertNull($unknown['closing_value']);
        $this->assertQuantity('5', $unknown['closing_unvalued_quantity']);
        $this->assertQuantity('0', $unknown['closing_untracked_quantity']);
        $this->assertSame('unvalued', $unknown['valuation_status']);
        $untracked = $this->row($report, $legacy);
        $this->assertNull($untracked['closing_value']);
        $this->assertNull($untracked['closing_unvalued_quantity']);
        $this->assertQuantity('4', $untracked['closing_untracked_quantity']);
        $this->assertSame('untracked', $untracked['valuation_status']);
    }

    public function test_the_closing_snapshot_keeps_zero_unknown_and_untracked_apart(): void
    {
        [$free, $legacy] = $this->zeroCostAndUntracked();
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);

        $rows = $this->views()->snapshotQuery($closure, 'organisation')->get()
            ->map(fn (object $row) => $this->views()->snapshotRow($row, true))->keyBy('product_variant_id');

        $this->assertSame('0.0000', $rows[$free->id]['value']);
        $this->assertSame('0.0000', $rows[$free->id]['average']);
        $this->assertSame('valued', $rows[$free->id]['valuation_status']);
        $this->assertNull($rows[$this->stand->id]['value']);
        $this->assertSame('unvalued', $rows[$this->stand->id]['valuation_status']);
        $this->assertNull($rows[$legacy->id]['value']);
        $this->assertNull($rows[$legacy->id]['average']);
        $this->assertSame('untracked', $rows[$legacy->id]['valuation_status']);
        $summary = $this->views()->closureSummary($closure, true);
        $this->assertSame('106.0000', $summary['total_value']);
        $this->assertSame('5.0000', $summary['unvalued_quantity']);
        $this->assertSame('4.0000', $summary['untracked_quantity']);
    }

    public function test_goods_written_off_from_quarantine_keep_a_row_with_the_loss(): void
    {
        $held = $this->variant('Console', 'CON-01');
        $this->at('2026-12-28');
        $receipt = $this->receive($this->order('3', '50', $held), '0', null, '3');
        $this->at('2026-12-29');
        $line = GoodsReceiptLine::query()->withoutGlobalScopes()->where('goods_receipt_id', $receipt->id)->firstOrFail();
        app(ResolveSupplierQuarantineAction::class)->execute($this->owner, $line, 'write_off', '3', 'Cassé', (string) Str::uuid());

        $first = $this->row($this->reconcile('2026-12-28', '2026-12-28'), $held);
        $this->assertQuantity('3', $first['quarantine_held']);
        $this->assertQuantity('0', $first['written_off']);

        $loss = $this->row($this->reconcile('2026-12-29', '2026-12-29'), $held);
        $this->assertQuantity('0', $loss['quarantine_held']);
        $this->assertQuantity('3', $loss['written_off']);
        $this->assertQuantity('0', $loss['opening_quantity']);
        $this->assertQuantity('0', $loss['closing_quantity']);
        $this->assertQuantity('0', $loss['identity_gap']);

        $this->assertNotContains($held->id, array_column($this->reconcile('2026-12-30', '2026-12-30')['rows'], 'product_variant_id'));
        $annex = $this->reconcile('2026-12-29', '2026-12-29', filters: ['warehouse_id' => $this->annex->id]);
        $this->assertNotContains($held->id, array_column($annex['rows'], 'product_variant_id'));
    }

    public function test_warehouse_rows_carry_quantities_only_and_a_transfer_cancels_out_for_the_organisation(): void
    {
        $this->at('2026-12-28');
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '4', 'Réassort');
        $org = $this->organization->fresh();

        $split = $this->views()->reconciliation($org, '2026-12-28', '2026-12-28', InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE, [], true);
        $a = $this->row($split, $this->cable, $this->warehouse);
        $b = $this->row($split, $this->cable, $this->annex);
        $this->assertQuantity('-4', $a['transfers_out']);
        $this->assertQuantity('0', $a['transfers_in']);
        $this->assertQuantity('4', $b['transfers_in']);
        $this->assertQuantity('0', $b['transfers_out']);
        foreach ([$a, $b] as $row) {
            $this->assertNull($row['opening_value']);
            $this->assertNull($row['closing_value']);
            $this->assertNull($row['opening_unvalued_quantity']);
            $this->assertNull($row['closing_unvalued_quantity']);
            $this->assertNull($row['valuation_status']);
        }
        $this->assertNull($split['totals']['opening_value']);
        $this->assertNull($split['totals']['closing_value']);
        $this->assertTrue($split['checks']['transfers_cancel_out']);

        $whole = $this->views()->reconciliation($org, '2026-12-28', '2026-12-28', InventoryPeriodReconciliation::GROUP_VARIANT, [], true);
        $row = $this->row($whole, $this->cable);
        $this->assertQuantity('0', $row['internal_transfers_net']);
        $this->assertQuantity('10', $row['closing_quantity']);
        $this->assertQuantity('100', $row['closing_value'], 'A transfer does not change the organisation value.');
        $this->assertTrue($whole['checks']['transfers_cancel_out']);

        $filtered = $this->reconcile('2026-12-28', '2026-12-28', InventoryPeriodReconciliation::GROUP_VARIANT, ['warehouse_id' => $this->annex->id]);
        $this->assertSame(InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE, $filtered['group']);
        $this->assertSame([$this->annex->id], array_values(array_unique(array_column($filtered['rows'], 'warehouse_id'))));
        $this->assertSame(InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE,
            $this->views()->group(InventoryPeriodReconciliation::GROUP_VARIANT, $this->annex->id));
        foreach ($this->views()->asOf($org, '2026-12-28', InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE, [], true) as $asOfRow) {
            $this->assertArrayNotHasKey('value', $asOfRow);
            $this->assertArrayNotHasKey('average', $asOfRow);
        }
    }

    public function test_consecutive_periods_chain_quantities_and_values(): void
    {
        $this->at('2026-12-28');
        $this->receive($this->order('10', '20'), '10');
        $this->at('2026-12-29');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '5');
        $this->adjust($this->plug, InventoryMovementType::AdjustmentIn, '2');

        $previous = [];
        foreach ([self::DAY0, '2026-12-28', '2026-12-29'] as $day) {
            $report = $this->reconcile($day, $day);
            $this->assertTrue($report['checks']['quantity_identity'], $day);
            $this->assertSame(0, $report['totals']['identity_gaps'], $day);
            foreach ($report['rows'] as $row) {
                $id = $row['product_variant_id'];
                $this->assertQuantity('0', $row['identity_gap'], "{$day} {$id}");
                if (isset($previous[$id])) {
                    $this->assertSame($previous[$id]['closing_quantity'], $row['opening_quantity'], "{$day} {$id}");
                    $this->assertSame($previous[$id]['closing_value'], $row['opening_value'], "{$day} {$id}");
                }
                if ($row['closing_value'] !== null) {
                    $value = $row['opening_value'] ?? '0.0000';
                    foreach ($row['value_movements'] as $movement) {
                        $value = ValuationMath::add($value, $movement);
                    }
                    $this->assertQuantity($row['closing_value'], $value, "{$day} {$id}: opening value + movements = closing value");
                }
                $previous[$id] = $row;
            }
        }
        $this->assertQuantity('225', $previous[$this->cable->id]['closing_value']);
        $this->assertNull($previous[$this->stand->id]['closing_value']);
        $this->assertQuantity('235', $report['totals']['closing_value']);
    }

    public function test_the_year_comparison_classifies_every_product(): void
    {
        $adjusted = $this->variant('Casque', 'HDP-01');
        $this->opening($adjusted, '6', '5');
        $new = $this->variant('Table de mixage', 'MIX-01');
        $this->at('2027-03-01');
        $this->receive($this->order('5', '20'), '5');
        $this->adjust($this->plug, InventoryMovementType::AdjustmentOut, '3');
        $this->adjust($adjusted, InventoryMovementType::AdjustmentOut, '1');
        $this->opening($new, '2', '7');

        $comparison = app(InventoryPeriodReconciliation::class)->compareYears($this->organization->id, 2027);

        $this->assertTrue($comparison['checks']['continuity']);
        $classes = [[$this->cable, 'active'], [$this->plug, 'exhausted'], [$this->stand, 'unchanged'], [$adjusted, 'adjusted'], [$new, 'new']];
        foreach ($classes as [$variant, $class]) {
            $this->assertSame($class, $this->row($comparison, $variant)['current_class'], $class);
        }
        $added = $this->row($comparison, $new);
        $this->assertNull($added['previous_class']);
        $this->assertQuantity('0', $added['previous_closing_quantity']);
        $this->assertQuantity('2', $added['quantity_change']);
        $this->assertNull($added['previous_closing_value']);
        $this->assertNull($added['value_change']);
        $this->assertQuantity('14', $added['current_closing_value']);
        $gone = $this->row($comparison, $this->plug);
        $this->assertQuantity('0', $gone['current_closing_quantity']);
        $this->assertQuantity('0', $gone['current_closing_value']);
        $this->assertQuantity('-6', $gone['value_change']);
        $this->assertContains('unvalued', $this->row($comparison, $this->stand)['current']['flags']);
        $this->assertNull($this->row($comparison, $this->stand)['value_change']);

        $org = $this->organization->fresh();
        foreach (['unvalued' => $this->stand, 'exhausted' => $this->plug, 'new' => $new] as $class => $variant) {
            $filtered = $this->views()->comparison($org, 2027, InventoryPeriodReconciliation::GROUP_VARIANT, [], true, $class);
            $this->assertSame([$variant->id], array_column($filtered['rows'], 'product_variant_id'), $class);
        }
    }

    public function test_returns_reversals_adjustments_and_a_count_extend_history_without_rewriting_it(): void
    {
        $approver = $this->approver();
        $this->at('2026-12-28');
        $returned = $this->order('10', '10');
        $this->receive($returned, '10');
        $held = $this->order('7', '10');
        $heldReceipt = $this->receive($held, '5', null, '2');
        $mistake = $this->receive($this->order('4', '10'), '4');
        $org = $this->organization->id;
        $quantitiesBefore = $this->history()->quantitiesAsOf($org, '2026-12-28');
        $valuationBefore = $this->valuationAsOf('2026-12-28', $this->cable);

        $this->at('2026-12-29');
        $this->shipReturn($returned, '3');
        $lineId = (int) DB::table('goods_receipt_lines')->where('goods_receipt_id', $heldReceipt->id)->value('id');
        $this->shipReturn($held, '2', $lineId);
        $this->at('2026-12-30');
        $this->reverseReceipt($mistake);
        $this->adjust($this->cable, InventoryMovementType::AdjustmentIn, '2');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1');
        $this->at('2026-12-31');
        $session = $this->started([$this->cable]);
        $this->record($session, $this->cable, '20');
        $this->submit($session);
        $this->approve($session, $approver);
        $this->postCount($session);

        foreach (['2026-12-28' => ['29', '2'], '2026-12-29' => ['26', '0'], '2026-12-30' => ['23', '0'], '2026-12-31' => ['20', '0']] as $day => [$stock, $quarantine]) {
            $this->assertQuantity($stock, $this->quantityAsOf($day, $this->cable), "stock {$day}");
            $this->assertQuantity($quarantine, $this->history()->quarantineAsOf($org, $day)[$this->warehouse->id.':'.$this->cable->id] ?? '0', "quarantine {$day}");
            $this->assertQuantity(bcmul($stock, '10', 4), $this->valuationAsOf($day, $this->cable)['value'], "value {$day}");
        }
        $this->assertEquals($quantitiesBefore, $this->history()->quantitiesAsOf($org, '2026-12-28'));
        $this->assertSame($valuationBefore, $this->valuationAsOf('2026-12-28', $this->cable));
        $this->assertQuantity('20', $this->onHand($this->cable));

        $report = $this->reconcile('2026-12-29', '2026-12-31');
        $row = $this->row($report, $this->cable);
        $expected = ['opening_quantity' => '29', 'supplier_returns' => '-3', 'receipt_reversals' => '-4', 'adjustments' => '1',
            'count_variances' => '-3', 'closing_quantity' => '20', 'identity_gap' => '0'];
        foreach ($expected as $field => $quantity) {
            $this->assertQuantity($quantity, $row[$field], $field);
        }
        $this->assertQuantity('-30', $row['value_movements']['supplier_returns']);
        $this->assertQuantity('-40', $row['value_movements']['receipt_reversals']);
        $this->assertQuantity('10', $row['value_movements']['adjustments']);
        $this->assertQuantity('-30', $row['value_movements']['count_variances']);
        $this->assertQuantity('290', $row['opening_value']);
        $this->assertQuantity('200', $row['closing_value']);
    }

    public function test_a_refused_backdated_receipt_writes_nothing_and_operations_of_today_stay_possible(): void
    {
        $this->at('2026-12-28');
        $delivered = $this->order('5', '10');
        $receipt = $this->receive($delivered, '5');
        $returned = $this->order('2', '10');
        $this->receive($returned, '2');
        $this->at('2026-12-29');
        $pending = $this->order('5', '10');
        $closure = $this->closePeriod('2026-12-28');
        $closed = $this->history()->quantitiesAsOf($this->organization->id, '2026-12-28');
        $before = $this->ledgerCounts();

        $this->assertRefused(fn () => $this->receive($pending, '5', self::DAY0, warehouse: $this->annex), 'occurred_at');
        $this->assertRefused(fn () => $this->rawMovement($this->organization, $this->annex, $this->cable, '1', '2026-12-28'), 'occurred_at');
        $this->assertSame($before, $this->ledgerCounts());
        $this->assertQuantity('0', DB::table('purchase_order_lines')->where('purchase_order_id', $pending->id)->value('received_quantity'));

        $this->reverseReceipt($receipt);
        $this->shipReturn($returned, '1');
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '2', 'Réassort');
        $this->receive($pending, '5', warehouse: $this->annex);

        $this->assertEquals($closed, $this->history()->quantitiesAsOf($this->organization->id, '2026-12-28'), 'The closed day is unchanged.');
        foreach (DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->whereNotNull('warehouse_id')->get() as $snapshot) {
            $this->assertQuantity($closed[$snapshot->warehouse_id.':'.$snapshot->product_variant_id], $snapshot->quantity);
        }
    }

    public function test_reopening_needs_five_characters_is_audited_and_restores_the_previous_closing(): void
    {
        $this->at('2026-12-30');
        $first = $this->closePeriod(self::DAY0);
        $second = $this->closePeriod('2026-12-28');
        $third = $this->closePeriod('2026-12-29');
        $action = app(ManageInventoryPeriodAction::class);
        $guard = app(InventoryClosedPeriodGuard::class);

        foreach (['', 'abcd', '   abc   '] as $reason) {
            $this->assertRefused(fn () => $action->reopen($this->owner, $third->fresh(), $reason), 'reason');
        }
        $this->assertRefused(fn () => $action->reopen($this->owner, $second->fresh(), 'Pas la dernière'), 'closure');
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'inventory_period.reopened')->count());

        $action->reopen($this->owner, $third->fresh(), 'abcde');
        $this->assertSame('2026-12-28', $guard->closedThrough($this->organization->id));
        $audit = json_decode((string) DB::table('audit_logs')->where('event', 'inventory_period.reopened')->value('new_values'), true);
        $this->assertSame('abcde', $audit['reason']);
        $this->assertSame('2026-12-29', $audit['period_end']);
        $this->assertSame('2026-12-28', $audit['closed_through']);

        $action->reopen($this->owner, $second->fresh(), 'Correction de stock');
        $this->assertSame(self::DAY0, $guard->closedThrough($this->organization->id));
        $action->reopen($this->owner, $first->fresh(), 'Correction de stock');
        $this->assertNull($guard->closedThrough($this->organization->id));
    }

    public function test_closing_again_after_a_reopening_takes_a_new_snapshot_and_keeps_the_old_one(): void
    {
        $this->at('2026-12-29');
        $po = $this->order('2', '10');
        $this->closePeriod(self::DAY0);
        $reopened = $this->closePeriod('2026-12-28');
        app(ManageInventoryPeriodAction::class)->reopen($this->owner, $reopened->fresh(), 'Réception oubliée');
        $this->receive($po, '2', '2026-12-28');

        $again = $this->closePeriod('2026-12-28');

        $this->assertNotSame($reopened->id, $again->id);
        $this->assertSame('2026-12-28', $again->period_start->toDateString());
        $this->assertSame('reopened', $reopened->fresh()->status);
        $this->assertSame('closed', $again->status);
        $this->assertQuantity('10', $this->snapshotQuantity($reopened, $this->cable));
        $this->assertQuantity('12', $this->snapshotQuantity($again, $this->cable));
        $this->assertQuantity('18', $reopened->fresh()->total_quantity);
        $this->assertQuantity('20', $again->total_quantity);
    }

    /* ---------------------------------------------------------------- helpers */

    private function views(): InventoryHistoryViews
    {
        return app(InventoryHistoryViews::class);
    }

    private function variant(string $name, string $sku): ProductVariant
    {
        return $this->createProduct($this->organization, $name, $sku)->variants->firstOrFail();
    }

    /** @return array<int, string> cable quantity per warehouse id (0 = organisation row) */
    private function cableRows(string $day, string $group): array
    {
        $rows = [];
        foreach ($this->views()->asOf($this->organization->fresh(), $day, $group, [], false) as $row) {
            if ($row['product_variant_id'] === $this->cable->id) {
                $rows[(int) $row['warehouse_id']] = $row['quantity'];
            }
        }

        return $rows;
    }

    /** @return array{0: ProductVariant, 1: ProductVariant} a declared zero cost article and an article without valuation history */
    private function zeroCostAndUntracked(): array
    {
        $free = $this->variant('Échantillon offert', 'FREE-01');
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->warehouse, $free, '4', 'Ouverture', null, '0', true);
        $legacy = $this->variant('Ancien ampli', 'OLD-AMP');
        $this->rawMovement($this->organization, $this->warehouse, $legacy, '4');

        return [$free, $legacy];
    }

    private function shipReturn(PurchaseOrder $po, string $quantity, ?int $receiptLineId = null): void
    {
        $draft = app(SaveSupplierReturnDraftAction::class)->execute($this->owner, $this->organization, [
            'purchase_order_id' => $po->id, 'warehouse_id' => $this->warehouse->id, 'return_date' => now()->toDateString(), 'reason' => 'Article défectueux',
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'quantity' => $quantity, 'resolution' => 'credit',
                'source' => $receiptLineId === null ? 'stock' : 'quarantine', 'goods_receipt_line_id' => $receiptLineId]],
        ]);
        app(ShipSupplierReturnAction::class)->execute($this->owner, $draft->fresh());
    }

    private function reverseReceipt(GoodsReceipt $receipt): void
    {
        app(ReverseGoodsReceiptAction::class)->execute($this->owner, $receipt->fresh(), 'Erreur de saisie');
    }

    /** @return array<string, int> */
    private function ledgerCounts(): array
    {
        return [
            'movements' => DB::table('inventory_movements')->count(),
            'entries' => DB::table('inventory_valuation_entries')->count(),
            'receipts' => DB::table('goods_receipts')->count(),
            'receipt_lines' => DB::table('goods_receipt_lines')->count(),
            'conditions' => DB::table('inventory_condition_movements')->count(),
        ];
    }

    private function snapshotQuantity(InventoryPeriodClosure $closure, ProductVariant $variant): string
    {
        return (string) DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $variant->id)->value('quantity');
    }
}
