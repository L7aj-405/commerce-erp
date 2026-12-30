<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-05 T09: canonical lock order of goods receipts, checked on the source like the PUR-03/04 guards:
 * sales orders → their lines → requirements → purchase orders → their lines → goods receipt → balances → condition rows →
 * sequence (the receipt is numbered last); reversal and quarantine decisions lock purchase order → line → receipt → its
 * lines → supplier invoice lines → balances → condition rows.
 */
class PurchasingLockOrderPur05Test extends TestCase
{
    /** @param list<string> $needles in the order their first occurrence must appear */
    private function assertOrdered(string $file, array $needles): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/'.$file);
        $previous = -1;
        foreach ($needles as $needle) {
            $position = strpos($source, $needle, $previous + 1);
            $this->assertNotFalse($position, "{$file}: '{$needle}' not found after the previous lock.");
            $previous = $position;
        }
    }

    public function test_posting_locks_sales_parents_then_orders_then_receipt_balances_and_numbers_last(): void
    {
        $this->assertOrdered('Actions/Procurement/Receipts/PostGoodsReceiptAction.php', [
            'SalesOrder::query()', 'SalesOrderLine::query()', '$requirements = SalesOrderProcurement::query()',
            '$orders = PurchaseOrder::query()', 'PurchaseOrderLine::query()', 'PurchaseSubstitution::query()',
            '$receipt->save()', '$this->balances->lockMany(', 'inventory_condition_movements', '$this->numbers->next(',
        ]);
    }

    public function test_reversal_locks_order_lines_receipt_invoices_balances_then_condition_rows(): void
    {
        $this->assertOrdered('Actions/Procurement/Receipts/ReverseGoodsReceiptAction.php', [
            '$purchaseOrder = PurchaseOrder::query()', '$orderLines = PurchaseOrderLine::query()', '$receipt = GoodsReceipt::query()',
            '$lines = GoodsReceiptLine::query()', '$this->invoicing->quantities(', '$this->balances->lockMany(', "DB::table('inventory_condition_movements')",
        ]);
    }

    public function test_a_quarantine_decision_locks_order_line_receipt_then_balance_and_condition_rows(): void
    {
        $this->assertOrdered('Actions/Procurement/Receipts/ResolveSupplierQuarantineAction.php', [
            '$purchaseOrder = PurchaseOrder::query()', '$orderLine = PurchaseOrderLine::query()', '$receipt = GoodsReceipt::query()',
            '$line = GoodsReceiptLine::query()', '$this->invoicing->quantities(', '$this->balances->lock(', "DB::table('inventory_condition_movements')",
        ]);
    }

    public function test_a_substitution_decision_locks_order_then_line_then_substitution(): void
    {
        $this->assertOrdered('Actions/Procurement/Receipts/ManagePurchaseSubstitutionAction.php', [
            'public function decide(', '$purchaseOrder = PurchaseOrder::query()', 'PurchaseOrderLine::query()', '$substitution = PurchaseSubstitution::query()',
        ]);
    }

    public function test_stock_movements_stay_immutable_and_reversal_writes_a_compensating_movement(): void
    {
        $model = (string) file_get_contents(dirname(__DIR__, 3).'/app/Models/InventoryMovement.php');
        $reversal = (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Procurement/Receipts/ReverseGoodsReceiptAction.php');
        $this->assertStringContainsString('InventoryMovementType::SupplierReceiptReversal', $reversal);
        $this->assertStringNotContainsString('InventoryMovement::query()', $reversal, 'A reversal never edits or deletes the original movement.');
        $this->assertMatchesRegularExpression('/updating|deleting|LogicException|cannot be (updated|deleted)/i', $model);
    }
}
