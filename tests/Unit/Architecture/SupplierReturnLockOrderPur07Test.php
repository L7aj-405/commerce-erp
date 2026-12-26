<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-07: canonical lock order of supplier returns, credit notes and credit allocations, checked on the source like the
 * PUR-05 guard: purchase order → PO lines → goods-receipt lines → supplier return → return lines → invoicing quantities →
 * balances → cost states → condition rows; credit note: PO lines → return lines → note → supplier → cost states →
 * allocations; allocation: note → obligations → its allocations.
 */
class SupplierReturnLockOrderPur07Test extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Procurement/Returns/'.$file);
    }

    /** @param list<string> $needles in the order their first occurrence must appear */
    private function assertOrdered(string $file, array $needles): void
    {
        $source = $this->source($file);
        $previous = -1;
        foreach ($needles as $needle) {
            $position = strpos($source, $needle, $previous + 1);
            $this->assertNotFalse($position, "{$file}: '{$needle}' not found after the previous lock.");
            $previous = $position;
        }
    }

    public function test_shipping_locks_in_canonical_order(): void
    {
        $this->assertOrdered('ShipSupplierReturnAction.php', [
            '$purchaseOrder = PurchaseOrder::query()', '$orderLines = PurchaseOrderLine::query()', 'GoodsReceiptLine::query()',
            '$return = SupplierReturn::query()', '$lines = SupplierReturnLine::query()', '$this->invoicing->quantities(',
            '$this->balances->lockMany(', '$this->costs->lockStates(', "DB::table('inventory_condition_movements')",
        ]);
    }

    public function test_approving_a_credit_note_locks_references_note_supplier_then_cost_states(): void
    {
        $this->assertOrdered('DecideSupplierCreditNoteAction.php', [
            'public function approve(', '$this->lockReferences(', '$note = SupplierCreditNote::query()', '$supplier = Supplier::query()',
            '$this->costs->lockStates(', '$this->costs->recordCreditNote(',
        ]);
        $this->assertOrdered('DecideSupplierCreditNoteAction.php', [
            'private function lockReferences(', 'PurchaseOrderLine::query()', 'SupplierReturnLine::query()',
        ]);
    }

    public function test_voiding_a_credit_note_locks_references_note_cost_states_then_allocations(): void
    {
        $this->assertOrdered('DecideSupplierCreditNoteAction.php', [
            'public function void(', '$this->lockReferences(', '$note = SupplierCreditNote::query()', '$this->costs->lockStates(',
            "DB::table('supplier_credit_allocations')", '$this->costs->reverseCreditNote(',
        ]);
    }

    public function test_allocating_locks_the_note_then_the_obligations(): void
    {
        $this->assertOrdered('AllocateSupplierCreditAction.php', [
            'public function allocate(', '$note = SupplierCreditNote::query()->where(', '$obligations = FinanceObligation::query()',
            '$this->allocated(', '$this->calculator->values(',
        ]);
    }

    public function test_a_shipped_return_never_edits_or_deletes_a_movement(): void
    {
        $source = $this->source('ShipSupplierReturnAction.php');
        $this->assertStringContainsString('InventoryMovementType::SupplierReturn', $source);
        $this->assertStringNotContainsString('InventoryMovement::query()', $source);
    }
}
