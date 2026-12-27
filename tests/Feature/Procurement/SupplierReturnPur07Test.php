<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\Receipts\ResolveSupplierQuarantineAction;
use App\Actions\Procurement\Receipts\ReverseGoodsReceiptAction;
use App\Actions\Procurement\Returns\CancelSupplierReturnAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Enums\InventoryMovementType;
use App\Models\GoodsReceiptLine;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** PUR-07 T02: supplier returns through the draft, ship and cancel actions (P7-1, P7-2, P7-6, P7-8, D-C3). */
class SupplierReturnPur07Test extends Pur07TestCase
{
    /* ---------------------------------------------------------------- draft validation */

    public function test_a_draft_moves_nothing(): void
    {
        $po = $this->received('10');

        $return = $this->draftReturn($po, [$this->returnLine($po, '3')]);

        $this->assertSame('draft', $return->status->value);
        $this->assertStringStartsWith('RF-', $return->return_number);
        $this->assertDecimal('10.0000', $this->onHand());
        $this->assertSame(1, DB::table('inventory_movements')->count());
        $this->assertCount(1, $this->entries());
    }

    public function test_a_draft_refuses_an_unknown_order_line(): void
    {
        $po = $this->received('10');
        $other = $this->received('5');

        $this->assertRefused(fn () => $this->draftReturn($po, [$this->returnLine($other, '1')]), 'lines.0.purchase_order_line_id');
        $this->assertDatabaseCount('supplier_returns', 0);
    }

    public function test_a_quarantine_line_must_match_warehouse_order_line_and_variant(): void
    {
        $po = $this->order('10', '100');
        $lineId = $this->receiptLineId($this->receipt($po, '0', '2'));
        $other = $this->order('10', '100');
        $otherLineId = $this->receiptLineId($this->receipt($other, '0', '2'));
        $stranger = $this->createProduct($this->organization, 'Autre', 'AUT-1')->variants->firstOrFail();

        $this->assertRefused(fn () => $this->draftReturn($po, [$this->returnLine($po, '1', 'credit', $lineId)], ['warehouse_id' => $this->annex->id]),
            'lines.0.goods_receipt_line_id');
        $this->assertRefused(fn () => $this->draftReturn($po, [$this->returnLine($po, '1', 'credit', $otherLineId)]), 'lines.0.goods_receipt_line_id');
        $this->assertRefused(fn () => $this->draftReturn($po, [['product_variant_id' => $stranger->id] + $this->returnLine($po, '1', 'credit', $lineId)]),
            'lines.0.goods_receipt_line_id');
    }

    public function test_a_stock_line_refuses_an_article_never_received_on_the_order_line(): void
    {
        $po = $this->received('10');
        $stranger = $this->createProduct($this->organization, 'Autre', 'AUT-1')->variants->firstOrFail();

        $this->assertRefused(fn () => $this->draftReturn($po, [['product_variant_id' => $stranger->id] + $this->returnLine($po, '1')]),
            'lines.0.product_variant_id');
    }

    public function test_a_draft_refuses_duplicate_lines_a_future_date_and_an_empty_reason(): void
    {
        $po = $this->received('10');
        $line = $this->returnLine($po, '1');

        $this->assertRefused(fn () => $this->draftReturn($po, [$line, $line]), 'lines.1.purchase_order_line_id');
        $this->assertRefused(fn () => $this->draftReturn($po, [$line], ['return_date' => '2026-12-28']), 'return_date');
        $this->assertRefused(fn () => $this->draftReturn($po, [$line], ['reason' => '']), 'reason');
        $this->assertRefused(fn () => $this->draftReturn($po, [$this->returnLine($po, '0')]), 'lines.0.quantity');
        $this->assertDatabaseCount('supplier_returns', 0);
    }

    /* ---------------------------------------------------------------- shipping from stock */

    public function test_a_stock_return_leaves_at_the_average_and_books_the_variance(): void
    {
        $po = $this->received('10', '100');
        $this->received('10', '120'); // drift: average 110

        $return = $this->shippedReturn($po, '3');

        $this->assertSame('shipped', $return->status->value);
        $this->assertDecimal('17.0000', $this->onHand());
        $movement = DB::table('inventory_movements')->where('movement_type', 'supplier_return')->sole();
        $this->assertSame(SupplierReturn::class, $movement->reference_type);
        $this->assertSame((int) $return->id, (int) $movement->reference_id);
        $this->assertSame($return->return_number, $movement->reference);
        $this->assertDecimal('-3.0000', $movement->quantity);
        $this->assertSame((int) $movement->id, (int) $return->lines()->sole()->inventory_movement_id);

        $entry = $this->entries()->last();
        $this->assertSame((int) $movement->id, (int) $entry->inventory_movement_id);
        $this->assertSame((int) $po->lines->sole()->id, (int) $entry->purchase_order_line_id);
        $this->assertDecimal('-330.0000', $entry->value_delta);
        $this->assertDecimal('100.0000', $entry->received_unit_cost);
        $this->assertDecimal('-30.0000', $entry->expense_amount, 'q x receipt cost - value at average = 300 - 330.');
        $this->assertState('17.0000', '0.0000', '1870.0000');
        $this->assertDecimal('10.0000', $this->receivedQuantity($po), 'A credit return leaves the line received.');
        $this->assertValuationInvariants();
    }

    public function test_a_replacement_reopens_the_order_line_and_status(): void
    {
        $po = $this->received('10');
        $this->assertSame('received', $po->fresh()->status->value);

        $this->shippedReturn($po, '3', 'replacement');

        $this->assertDecimal('7.0000', $this->receivedQuantity($po));
        $this->assertSame('partially_received', $po->fresh()->status->value);
        $this->assertValuationInvariants();

        $this->shippedReturn($po, '7', 'replacement');

        $this->assertDecimal('0.0000', $this->receivedQuantity($po));
        $this->assertSame('ordered', $po->fresh()->status->value);
        $this->assertDecimal('0.0000', $this->onHand());
        $this->assertValuationInvariants();
    }

    /* ---------------------------------------------------------------- shipping from quarantine */

    public function test_a_quarantine_return_writes_a_returned_condition_row_and_no_stock_movement(): void
    {
        $po = $this->order('10', '100');
        $lineId = $this->receiptLineId($this->receipt($po, '5', '2'));
        $movements = DB::table('inventory_movements')->count();
        $entries = $this->entries()->count();

        $return = $this->ship($this->draftReturn($po, [$this->returnLine($po, '2', 'credit', $lineId)]));

        $row = DB::table('inventory_condition_movements')->where('kind', 'returned')->sole();
        $this->assertSame((int) $return->lines()->sole()->id, (int) $row->supplier_return_line_id);
        $this->assertDecimal('-2.0000', $row->quantity);
        $this->assertNull($row->inventory_movement_id);
        $this->assertDecimal('0.0000', $this->sum(DB::table('inventory_condition_movements')->where('goods_receipt_line_id', $lineId)->pluck('quantity')), 'held');
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertCount($entries, $this->entries());
        $this->assertDecimal('5.0000', $this->onHand());
        $this->assertDecimal('7.0000', $this->receivedQuantity($po));
        $this->assertValuationInvariants();
    }

    public function test_a_quarantine_replacement_reopens_the_order_line(): void
    {
        $po = $this->order('10', '100');
        $lineId = $this->receiptLineId($this->receipt($po, '8', '2'));

        $this->ship($this->draftReturn($po, [$this->returnLine($po, '2', 'replacement', $lineId)]));

        $this->assertDecimal('8.0000', $this->receivedQuantity($po));
        $this->assertSame('partially_received', $po->fresh()->status->value);
    }

    public function test_quarantine_already_released_cannot_be_returned(): void
    {
        $po = $this->order('10', '100');
        $lineId = $this->receiptLineId($this->receipt($po, '0', '2'));
        $return = $this->draftReturn($po, [$this->returnLine($po, '2', 'credit', $lineId)]);
        app(ResolveSupplierQuarantineAction::class)->execute($this->owner,
            GoodsReceiptLine::query()->withoutGlobalScopes()->findOrFail($lineId), 'release', '1', null, (string) Str::uuid());

        $this->assertRefused(fn () => $this->ship($return), 'supplier_return');
        $this->assertSame('draft', $return->fresh()->status->value);
    }

    /* ---------------------------------------------------------------- guards */

    public function test_two_returns_cannot_exceed_what_the_order_line_received(): void
    {
        $po = $this->received('10');
        $this->adjust(InventoryMovementType::AdjustmentIn, '10'); // the stock check alone would allow it
        $this->shippedReturn($po, '6');
        $second = $this->draftReturn($po, [$this->returnLine($po, '5')]);

        $this->assertRefused(fn () => $this->ship($second), 'supplier_return');

        $this->assertSame('draft', $second->fresh()->status->value);
        $this->assertDecimal('14.0000', $this->onHand());
        $this->shippedReturn($po, '4');
        $this->assertDecimal('10.0000', $this->onHand());
    }

    public function test_reserved_stock_cannot_be_returned(): void
    {
        $po = $this->received('10');
        $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '8');
        $return = $this->draftReturn($po, [$this->returnLine($po, '3')]);

        $this->assertRefused(fn () => $this->ship($return), 'supplier_return');

        $this->assertDecimal('10.0000', $this->onHand());
        $this->assertSame(0, DB::table('inventory_movements')->where('movement_type', 'supplier_return')->count());
    }

    public function test_a_replacement_may_not_leave_an_invoice_covering_more_than_remains(): void
    {
        $po = $this->received('10');
        $this->approvedInvoice($po, '8');
        $refused = $this->draftReturn($po, [$this->returnLine($po, '3', 'replacement')]);

        $this->assertRefused(fn () => $this->ship($refused), 'supplier_return');
        $this->assertDecimal('10.0000', $this->receivedQuantity($po));

        $this->shippedReturn($po, '2', 'replacement');
        $this->assertDecimal('8.0000', $this->receivedQuantity($po));
    }

    /**
     * R-1 (Σ shipped returns ≤ received, net of GRN reversals). Written from a code reading: ReverseGoodsReceiptAction does
     * not look at shipped supplier returns, so returned goods can be taken out a second time when other stock covers them.
     */
    public function test_a_receipt_cannot_be_reversed_after_part_of_it_was_returned_for_credit(): void
    {
        $po = $this->order('10', '100');
        $receipt = $this->receipt($po, '10');
        $this->adjust(InventoryMovementType::AdjustmentIn, '10');
        $this->shippedReturn($po, '3');

        $this->assertRefused(fn () => app(ReverseGoodsReceiptAction::class)->execute($this->owner, $receipt->fresh(), 'Erreur de saisie'), 'receipt');
        $this->assertDecimal('17.0000', $this->onHand());
    }

    /** Same gap with a replacement: received was already reduced, so the reversal would drive it negative. */
    public function test_a_receipt_cannot_be_reversed_after_part_of_it_was_returned_for_replacement(): void
    {
        $po = $this->order('10', '100');
        $receipt = $this->receipt($po, '10');
        $this->adjust(InventoryMovementType::AdjustmentIn, '10');
        $this->shippedReturn($po, '3', 'replacement');

        $this->assertRefused(fn () => app(ReverseGoodsReceiptAction::class)->execute($this->owner, $receipt->fresh(), 'Erreur de saisie'), 'receipt');
        $this->assertDecimal('7.0000', $this->receivedQuantity($po));
    }

    /* ---------------------------------------------------------------- life cycle */

    public function test_a_return_ships_only_once(): void
    {
        $po = $this->received('10');
        $return = $this->shippedReturn($po, '3');

        $this->assertRefused(fn () => $this->ship($return), 'supplier_return');

        $this->assertDecimal('7.0000', $this->onHand());
        $this->assertSame(1, DB::table('inventory_movements')->where('movement_type', 'supplier_return')->count());
    }

    public function test_only_a_draft_can_be_cancelled(): void
    {
        $po = $this->received('10');
        $draft = $this->draftReturn($po, [$this->returnLine($po, '1')]);
        app(CancelSupplierReturnAction::class)->execute($this->owner, $draft, 'Abandon');

        $this->assertSame('cancelled', $draft->fresh()->status->value);
        $this->assertRefused(fn () => $this->ship($draft), 'supplier_return');
        $this->assertDecimal('10.0000', $this->onHand());

        $shipped = $this->shippedReturn($po, '1');
        $this->assertRefused(fn () => app(CancelSupplierReturnAction::class)->execute($this->owner, $shipped->fresh()), 'supplier_return');
        $this->assertSame('shipped', $shipped->fresh()->status->value);
    }

    /* ---------------------------------------------------------------- isolation */

    public function test_test_mode_refuses_supplier_returns(): void
    {
        $po = $this->received('10');
        $return = $this->draftReturn($po, [$this->returnLine($po, '1')]);
        $this->actingAs($this->owner)->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $this->get('/test-mode')->assertOk();
        $this->assertTrue(app(SandboxContext::class)->isSandbox());

        $this->assertStatus(404, fn () => app(ShipSupplierReturnAction::class)->execute($this->owner, $return));
        $this->assertStatus(404, fn () => app(CancelSupplierReturnAction::class)->execute($this->owner, $return));
        $this->assertStatus(404, fn () => $this->draftReturn($po, [$this->returnLine($po, '1')]));
    }

    public function test_another_organization_cannot_touch_the_return(): void
    {
        $po = $this->received('10');
        $return = $this->draftReturn($po, [$this->returnLine($po, '1')]);
        $intruder = User::factory()->create();
        $otherOrganization = $this->createOrganization($intruder, 'Autre société');
        $this->activate($intruder, $otherOrganization, $this->createStore($otherOrganization, $intruder));

        $this->assertStatus(403, fn () => app(ShipSupplierReturnAction::class)->execute($intruder, $return->fresh()));
        $this->assertStatus(403, fn () => app(CancelSupplierReturnAction::class)->execute($intruder, $return->fresh()));
        $this->assertStatus(404, fn () => app(SaveSupplierReturnDraftAction::class)->execute($intruder, $otherOrganization, [], $return->fresh()));
        $this->assertRefused(fn () => app(SaveSupplierReturnDraftAction::class)->execute($intruder, $otherOrganization, [
            'purchase_order_id' => $po->id,
        ]), 'purchase_order_id');
        $this->assertSame('draft', $return->fresh()->status->value);
    }

    private function assertStatus(int $status, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
