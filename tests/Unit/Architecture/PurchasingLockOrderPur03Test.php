<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-03 T10: canonical lock order of the new purchasing paths (sales orders → requirements / purchase requests →
 * purchase orders → their lines → supplier → balances → sequences), checked on the source like the PUR-02 guards.
 */
class PurchasingLockOrderPur03Test extends TestCase
{
    /** @param list<string> $needles in the order their first occurrence must appear */
    private function assertOrdered(string $file, array $needles): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/'.$file);
        $previous = -1;
        foreach ($needles as $needle) {
            $position = strpos($source, $needle);
            $this->assertNotFalse($position, "{$file}: '{$needle}' not found.");
            $this->assertGreaterThan($previous, $position, "{$file}: '{$needle}' must come after the previous lock.");
            $previous = $position;
        }
    }

    public function test_submit_approve_and_reject_lock_sales_orders_then_requirements_then_the_order_then_its_lines(): void
    {
        $this->assertOrdered('Actions/Procurement/Concerns/TransitionsPurchaseOrders.php', [
            'SalesOrder::query()', 'SalesOrderProcurement::query()', '$purchaseOrder = PurchaseOrder::query()', '$lines = PurchaseOrderLine::query()',
        ]);
    }

    public function test_a_draft_edit_locks_purchase_requests_before_the_order_its_lines_and_the_supplier(): void
    {
        $this->assertOrdered('Actions/Procurement/UpdatePurchaseOrderDraftAction.php', [
            'PurchaseRequest::query()', '$purchaseOrder = PurchaseOrder::query()', '$existing = PurchaseOrderLine::query()', '$supplier = Supplier::query()',
        ]);
    }

    public function test_a_stock_receipt_locks_the_order_then_the_line_then_the_balance(): void
    {
        $this->assertOrdered('Actions/Procurement/ReceivePurchaseOrderStockLineAction.php', [
            '$purchaseOrder = PurchaseOrder::query()', '$line = PurchaseOrderLine::query()', '$this->balances->lock(',
        ]);
    }

    public function test_a_request_conversion_locks_the_request_and_its_lines_before_creating_orders(): void
    {
        $this->assertOrdered('Actions/Procurement/ConvertPurchaseRequestAction.php', [
            'PurchaseRequest::query()', 'PurchaseRequestLine::query()', '$this->createPurchaseOrder->execute(',
        ]);
    }

    public function test_a_purchase_request_locks_its_rules_before_its_number_sequence(): void
    {
        $this->assertOrdered('Actions/Procurement/CreatePurchaseRequestAction.php', [
            'InventoryReplenishmentRule::query()', '$this->numbers->next(',
        ]);
    }

    public function test_an_independent_purchase_order_locks_its_supplier_before_its_number_sequence(): void
    {
        $this->assertOrdered('Actions/Procurement/CreatePurchaseOrderAction.php', [
            'Supplier::query()', '$this->numbers->next(',
        ]);
    }
}
