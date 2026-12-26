<?php

namespace Tests\Feature\Qualification;

use App\Actions\Procurement\Consultations\AwardSupplierConsultationAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Enums\InventoryCountStatus;
use App\Models\PurchaseOrder;
use App\Services\Inventory\History\InventoryPeriodReconciliation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\PurInvLifecycleTestCase;

/** PUR / INV E-01: consultation to annual reconciliation, asserting R-A..R-E at every step. */
class PurInvLifecycleEndToEndTest extends PurInvLifecycleTestCase
{
    public function test_the_whole_lifecycle_keeps_stock_value_payables_and_history_continuous(): void
    {
        // Day 0: consultation, award, conversion, approval of the order, partial receipt.
        $consultation = $this->awardedConsultation('10', '100');
        $po = $this->orderFromConsultation($consultation);
        $this->assertCount(0, app(AwardSupplierConsultationAction::class)->convert($this->owner, $consultation->refresh()), 'a repeat creates nothing');
        $this->assertSame(1, PurchaseOrder::query()->where('organization_id', $this->organization->id)->count());
        $this->assertDatabaseCount('inventory_movements', 0);

        $this->receipt($po, '6');
        $this->assertSame('partially_received', $po->fresh()->status->value);
        $this->assertStock('6.0000', '0.0000', '6.0000', '0.0000', '600.0000');

        // Day 1: the invoice is dearer than the order; the whole difference is still in stock.
        $this->at('2026-12-28');
        $invoice = $this->approvedInvoice($po, '6', '110');
        $this->assertDecimal('792.0000', $invoice->total_ttc);
        $obligation = $this->obligationOf($invoice);
        $this->assertStock('6.0000', '0.0000', '6.0000', '0.0000', '660.0000');
        $this->assertSupplierBalance('792.0000');

        // Day 2: the rest arrives at the order price; cash payment and an advance partly allocated.
        $this->at('2026-12-29');
        $this->receipt($po, '4');
        $this->assertSame('received', $po->fresh()->status->value);
        $this->assertStock('10.0000', '0.0000', '10.0000', '0.0000', '1060.0000');

        $this->payment('300', [[$obligation, '300']]);
        $advance = $this->advance('500', [[$obligation, '100']]);
        $this->assertSame('400.0000', $this->available($advance));
        $this->assertDecimal('400.0000', $this->values($obligation)['paid']);
        $this->assertDecimal('392.0000', $this->values($obligation)['remaining']);
        $this->assertSupplierBalance('-8.0000');

        // Day 3: sale of 5 (reserve, then deliver), return of 2, credit note approved and allocated.
        $this->at('2026-12-30');
        $sale = $this->confirmedSale('5');
        $this->assertStock('10.0000', '5.0000', '10.0000', '0.0000', '1060.0000');
        $this->deliver($sale);
        $this->assertStock('5.0000', '0.0000', '5.0000', '0.0000', '530.0000');

        $return = $this->returnToSupplier($po, '2');
        $this->assertStock('3.0000', '0.0000', '3.0000', '0.0000', '318.0000');
        $note = $this->approveNote($this->returnCredit($return, '2', '110'));
        $this->assertDecimal('264.0000', $note->total_ttc);
        $this->assertStock('3.0000', '0.0000', '3.0000', '0.0000', '318.0000');
        $this->assertSupplierBalance('-272.0000');
        $this->allocateNote($note, $obligation->id, '264');
        $this->assertDecimal('264.0000', $this->values($obligation)['credited']);
        $this->assertDecimal('128.0000', $this->values($obligation)['remaining']);
        $this->assertSupplierBalance('-272.0000');

        // Day 4: physical count with one unit missing, approved by someone else, posted and closed.
        $this->at('2026-12-31');
        $session = $this->submittedCount('2');
        $line = $this->countLine($session);
        $this->assertDecimal('3.0000', $line->expected_quantity);
        $this->assertDecimal('-1.0000', $line->variance_quantity);
        $this->assertDecimal('-106.0000', $line->variance_value);
        $session = $this->approveCount($session, $this->independentApprover());
        $this->assertSame(InventoryCountStatus::Approved, $session->status);
        $session = $this->postCount($session);
        $movement = DB::table('inventory_movements')->where('organization_id', $this->organization->id)
            ->where('reference_type', 'inventory_count_line')->sole();
        $this->assertSame((int) $line->id, (int) $movement->reference_id);
        $this->assertSame($session->session_number, $movement->reference);
        $this->assertSame((int) $movement->id, (int) $this->countLine($session)->posted_movement_id);
        $this->assertDecimal('-1.0000', $movement->quantity);
        $this->assertStock('2.0000', '0.0000', '2.0000', '0.0000', '212.0000');
        $this->assertSame(InventoryCountStatus::Closed, $this->closeCount($session)->status);

        // Day 5: close the year; snapshot = history as of the closed day.
        $this->at('2027-01-01');
        $closure = $this->closePeriod('2026-12-31');
        $this->assertDecimal('2.0000', $closure->total_quantity);
        $this->assertDecimal('212.0000', $closure->total_value);
        $this->assertDecimal('0.0000', $closure->unvalued_quantity);
        $this->assertDecimal('0.0000', $closure->untracked_quantity);
        $rows = DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->get();
        $this->assertCount(2, $rows);
        $this->assertDecimal($this->quantityAsOf('2026-12-31'), $rows->whereNotNull('warehouse_id')->sole()->quantity);
        $variantRow = $rows->whereNull('warehouse_id')->sole();
        $this->assertDecimal('2.0000', $variantRow->quantity);
        $this->assertDecimal((string) $this->valueAsOf('2026-12-31'), $variantRow->value);

        foreach (['2026-12-27' => '6.0000', '2026-12-29' => '10.0000', '2026-12-30' => '3.0000', '2026-12-31' => '2.0000'] as $day => $quantity) {
            $this->assertSame($quantity, $this->quantityAsOf($day), "history {$day}");
        }
        foreach (['2026-12-28' => '660.0000', '2026-12-29' => '1060.0000', '2026-12-30' => '318.0000', '2026-12-31' => '212.0000'] as $day => $value) {
            $this->assertDecimal($value, $this->valueAsOf($day), "value {$day}");
        }

        // Annual reconciliation: identity, movement categories and value movements.
        $report = app(InventoryPeriodReconciliation::class)->build($this->organization->id, '2026-01-01', '2026-12-31', InventoryPeriodReconciliation::GROUP_VARIANT);
        $this->assertTrue($report['checks']['quantity_identity']);
        $this->assertTrue($report['checks']['transfers_cancel_out']);
        $this->assertCount(1, $report['rows']);
        $row = $report['rows'][0];
        foreach (['opening_quantity' => '0.0000', 'receipts' => '10.0000', 'sales' => '-5.0000', 'supplier_returns' => '-2.0000',
            'count_variances' => '-1.0000', 'adjustments' => '0.0000', 'closing_quantity' => '2.0000', 'theoretical_closing' => '2.0000',
            'identity_gap' => '0.0000', 'counted_quantity' => '2.0000'] as $field => $expected) {
            $this->assertDecimal($expected, $row[$field], $field);
        }
        $this->assertSame([$session->session_number], $row['count_sessions']);
        $this->assertSame('new', $row['class']);
        $this->assertNull($row['opening_value'], 'No valuation history before the year: not zero.');
        $this->assertDecimal('212.0000', $row['closing_value']);
        $movements = $row['value_movements'];
        $this->assertDecimal('1000.0000', $movements['receipts']);
        $this->assertDecimal('60.0000', $movements['entry_price_adjustment']);
        $this->assertDecimal('-530.0000', $movements['sales']);
        $this->assertDecimal('-212.0000', $movements['supplier_returns']);
        $this->assertDecimal('-106.0000', $movements['count_variances']);
        $this->assertDecimal('212.0000', $this->sum($movements));

        // Year N against N-1: the closing of 2026 is the opening of 2027.
        foreach ([2026, 2027] as $year) {
            $comparison = app(InventoryPeriodReconciliation::class)->compareYears($this->organization->id, $year);
            $this->assertTrue($comparison['checks']['continuity'], "continuity {$year}");
        }
        $next = app(InventoryPeriodReconciliation::class)->compareYears($this->organization->id, 2027)['rows'][0];
        $this->assertDecimal('2.0000', $next['previous_closing_quantity']);
        $this->assertDecimal('2.0000', $next['current']['opening_quantity']);
        $this->assertDecimal('0.0000', $next['quantity_change']);
        $this->assertDecimal('212.0000', $next['previous_closing_value']);
        $this->assertDecimal('0.0000', $next['value_change']);
    }

    public function test_a_late_delivery_of_a_closed_day_is_recorded_only_after_reopening_and_enters_the_next_closing(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '6');
        $this->at('2026-12-29');
        $first = $this->closePeriod('2026-12-28');
        $late = fn () => app(PostGoodsReceiptAction::class)->execute($this->owner, $po->fresh(), $this->warehouse, [
            'received_on' => '2026-12-28', 'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '4']],
        ]);

        $this->assertThrows($late, ValidationException::class);
        $this->assertStock('6.0000', '0.0000', '6.0000', '0.0000', '600.0000');

        $this->assertSame('reopened', $this->reopenPeriod($first, 'Bon de livraison retrouvé')->status);
        $late();
        $second = $this->closePeriod('2026-12-28');

        $this->assertStock('10.0000', '0.0000', '10.0000', '0.0000', '1000.0000');
        $this->assertDecimal('10.0000', $second->total_quantity);
        $this->assertDecimal('1000.0000', $second->total_value);
        $this->assertDecimal('6.0000', $first->fresh()->total_quantity, 'The first snapshot is kept unchanged.');
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->organization->id, 'event' => 'inventory_period.reopened']);
    }
}
