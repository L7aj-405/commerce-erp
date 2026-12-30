<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ConsumeReservationAction;
use App\Actions\Inventory\TransferInventoryAction;
use App\Actions\Procurement\Receipts\ResolveSupplierQuarantineAction;
use App\Actions\Procurement\Receipts\ReverseGoodsReceiptAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Enums\InventoryMovementType;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryCountSession;
use App\Services\Inventory\History\InventoryPeriodReconciliation;
use App\Services\Inventory\Valuation\ValuationMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InventoryHistoryTestCase;

/** INV-02 (I-8, D-C8): opening-to-closing reconciliation, classification, year comparison and filters. */
class InventoryPeriodReconciliationInv02Test extends InventoryHistoryTestCase
{
    public function test_movements_are_mapped_to_their_categories_and_the_identity_holds(): void
    {
        $count = $this->busyPeriod();

        $report = $this->reconcile('2026-12-28', '2026-12-31', InventoryPeriodReconciliation::GROUP_VARIANT_WAREHOUSE);

        $a = $this->row($report, $this->cable, $this->warehouse);
        $expected = ['opening_quantity' => '10', 'opening' => '0', 'receipts' => '12', 'receipt_reversals' => '-2', 'supplier_returns' => '-1', 'sales' => '-4',
            'customer_returns' => '0', 'transfers_in' => '0', 'transfers_out' => '-3', 'adjustments' => '1', 'count_variances' => '-2', 'other' => '0',
            'theoretical_closing' => '11', 'closing_quantity' => '11', 'identity_gap' => '0', 'counted_quantity' => '11', 'inventory_variance' => '-2'];
        foreach ($expected as $field => $quantity) {
            $this->assertQuantity($quantity, $a[$field], "A {$field}");
        }
        $this->assertSame(8, $a['movement_count']);
        $this->assertSame([$count->session_number], $a['count_sessions']);
        $this->assertContains('counted', $a['flags']);
        $this->assertSame('adjusted', $a['class']);

        $b = $this->row($report, $this->cable, $this->annex);
        $this->assertQuantity('0', $b['opening_quantity']);
        $this->assertQuantity('3', $b['transfers_in']);
        $this->assertQuantity('3', $b['closing_quantity']);
        $this->assertQuantity('0', $b['identity_gap']);
        $this->assertNull($b['counted_quantity']);
        foreach ([$a, $b] as $row) {
            $this->assertNull($row['opening_value'], 'No value is allocated to a warehouse.');
            $this->assertNull($row['closing_value']);
        }
        $this->assertTrue($report['checks']['quantity_identity']);
        $this->assertTrue($report['checks']['transfers_cancel_out']);
    }

    public function test_grouping_by_variant_cancels_transfers_and_reconciles_the_value(): void
    {
        $this->busyPeriod();

        $report = $this->reconcile('2026-12-28', '2026-12-31');

        $row = $this->row($report, $this->cable);
        $this->assertNull($row['warehouse_id']);
        $this->assertQuantity('3', $row['transfers_in']);
        $this->assertQuantity('-3', $row['transfers_out']);
        $this->assertQuantity('0', $row['internal_transfers_net']);
        $this->assertQuantity('10', $row['opening_quantity']);
        $this->assertQuantity('14', $row['closing_quantity']);
        $this->assertQuantity('0', $row['identity_gap']);
        $this->assertQuantity('100', $row['opening_value']);
        $state = DB::table('inventory_cost_states')->where('organization_id', $this->organization->id)->where('product_variant_id', $this->cable->id)->first();
        $this->assertQuantity(ValuationMath::round4((string) $state->total_value), $row['closing_value']);
        $value = $row['opening_value'];
        foreach ($row['value_movements'] as $movement) {
            $value = ValuationMath::add($value, $movement);
        }
        $this->assertQuantity($row['closing_value'], $value, 'Opening value + value movements = closing value.');
        $this->assertArrayHasKey('count_variances', $row['value_movements']);
        $this->assertQuantity('0', ValuationMath::add($report['totals']['transfers_in'], $report['totals']['transfers_out']));
        $this->assertTrue($report['checks']['transfers_cancel_out']);
    }

    public function test_products_are_classified_in_precedence_order_and_flagged_unvalued(): void
    {
        $adjusted = $this->createProduct($this->organization, 'Casque', 'HDP-01')->variants->firstOrFail();
        $this->opening($adjusted, '6', '5');
        $new = $this->createProduct($this->organization, 'Table de mixage', 'MIX-01')->variants->firstOrFail();

        $this->at('2026-12-28');
        $this->receive($this->order('5', '20'), '5');
        $this->adjust($this->stand, InventoryMovementType::AdjustmentOut, '5');
        $this->adjust($adjusted, InventoryMovementType::AdjustmentOut, '1');
        $this->adjust($new, InventoryMovementType::AdjustmentIn, '2');

        $report = $this->reconcile('2026-12-28', '2026-12-28');

        $this->assertSame('active', $this->row($report, $this->cable)['class']);
        $this->assertSame('exhausted', $this->row($report, $this->stand)['class'], 'Exhausted wins over adjusted.');
        $this->assertSame('unchanged', $this->row($report, $this->plug)['class']);
        $this->assertSame('adjusted', $this->row($report, $adjusted)['class']);
        $this->assertSame('new', $this->row($report, $new)['class'], 'New wins over adjusted.');
        $this->assertContains('unvalued', $this->row($report, $new)['flags']);
        foreach ([$this->cable, $this->stand, $this->plug] as $variant) {
            $this->assertNotContains('unvalued', $this->row($report, $variant)['flags']);
        }
        $this->assertSame(1, $report['totals']['by_class']['new']);
        $this->assertSame(1, $report['totals']['unvalued_rows']);
        $this->assertSame(0, $report['totals']['identity_gaps']);
    }

    public function test_quarantine_write_off_is_reported_outside_on_hand(): void
    {
        $this->at('2026-12-28');
        $receipt = $this->receive($this->order('5', '20'), '3', null, '2');
        $line = GoodsReceiptLine::query()->withoutGlobalScopes()->where('goods_receipt_id', $receipt->id)->firstOrFail();
        app(ResolveSupplierQuarantineAction::class)->execute($this->owner, $line, 'write_off', '1', 'Cassé', (string) Str::uuid());

        $row = $this->row($this->reconcile('2026-12-28', '2026-12-28'), $this->cable);

        $this->assertQuantity('1', $row['quarantine_held']);
        $this->assertQuantity('1', $row['written_off']);
        $this->assertQuantity('13', $row['closing_quantity']);
        $this->assertQuantity('0', $row['identity_gap']);
    }

    public function test_the_year_comparison_is_continuous(): void
    {
        $this->at('2027-03-01');
        $this->receive($this->order('5', '20'), '5');
        $this->adjust($this->plug, InventoryMovementType::AdjustmentOut, '1');

        $comparison = app(InventoryPeriodReconciliation::class)->compareYears($this->organization->id, 2027);

        $this->assertTrue($comparison['checks']['continuity']);
        $this->assertSame(0, $comparison['checks']['continuity_breaks']);
        foreach ([[$this->cable, '10', '15', '5', 'active'], [$this->plug, '3', '2', '-1', 'adjusted'], [$this->stand, '5', '5', '0', 'unchanged']] as [$variant, $previous, $current, $change, $class]) {
            $row = $this->row($comparison, $variant);
            $this->assertTrue($row['continuity']);
            $this->assertQuantity($previous, $row['previous_closing_quantity']);
            $this->assertQuantity($previous, $row['current']['opening_quantity'], 'Closing(N-1) = Opening(N)');
            $this->assertQuantity($current, $row['current_closing_quantity']);
            $this->assertQuantity($change, $row['quantity_change']);
            $this->assertSame('new', $row['previous_class']);
            $this->assertSame($class, $row['current_class']);
        }
        $cable = $this->row($comparison, $this->cable);
        $this->assertQuantity('100', $cable['previous_closing_value']);
        $this->assertQuantity('100', $cable['value_change']);
    }

    public function test_filters_by_brand_and_search(): void
    {
        $brandId = DB::table('brands')->insertGetId(['organization_id' => $this->organization->id, 'name' => 'Sonorex', 'slug' => 'sonorex',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->where('id', $this->cable->product_id)->update(['brand_id' => $brandId]);

        $byBrand = $this->reconcile(self::DAY0, self::DAY0, filters: ['brand_ids' => [$brandId]]);
        $this->assertSame([$this->cable->id], array_column($byBrand['rows'], 'product_variant_id'));
        $this->assertSame('Sonorex', $byBrand['rows'][0]['brand']);

        $bySearch = $this->reconcile(self::DAY0, self::DAY0, filters: ['search' => 'STD-MIC']);
        $this->assertSame([$this->stand->id], array_column($bySearch['rows'], 'product_variant_id'));

        $this->assertSame([], $this->reconcile(self::DAY0, self::DAY0, filters: ['search' => 'introuvable'])['rows']);
    }

    /**
     * Cable, 28-30/12: receipts 10 and 2, reversal of the 2, supplier return 1, sale 4 (consumed reservation), transfer 3
     * to B, adjustment +1, posted count of A (13 expected, 11 counted).
     */
    private function busyPeriod(): InventoryCountSession
    {
        $approver = $this->approver();
        $this->at('2026-12-28');
        $first = $this->order('10', '20');
        $this->receive($first, '10');
        $second = $this->receive($this->order('2', '20'), '2');
        app(ReverseGoodsReceiptAction::class)->execute($this->owner, $second, 'Erreur de saisie');
        $draft = app(SaveSupplierReturnDraftAction::class)->execute($this->owner, $this->organization, [
            'purchase_order_id' => $first->id, 'warehouse_id' => $this->warehouse->id, 'return_date' => '2026-12-28', 'reason' => 'Article défectueux',
            'lines' => [['purchase_order_line_id' => $first->lines->sole()->id, 'quantity' => '1', 'resolution' => 'credit', 'source' => 'stock']],
        ]);
        app(ShipSupplierReturnAction::class)->execute($this->owner, $draft->fresh());

        $this->at('2026-12-29');
        $reservation = $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '4');
        app(ConsumeReservationAction::class)->execute($this->owner, $this->organization, $reservation);
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '3', 'Réassort');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentIn, '1');

        $this->at('2026-12-30');
        $session = $this->started([$this->cable]);
        $this->record($session, $this->cable, '11');
        $this->submit($session);
        $this->approve($session, $approver);

        return $this->postCount($session);
    }
}
