<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-02 P-04 (T14): a transfer receipt locks all its source and destination balances in one canonical lockMany call
 * before the holds, the transit release and the ledger transfer touch any of them.
 */
class TransferReceiptLockOrderTest extends TestCase
{
    public function test_the_receipt_locks_every_balance_before_its_first_stock_step(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Inventory/ReceiveTransferRequestAction.php');

        $lockMany = strpos($source, '$this->balances->lockMany(');
        $this->assertNotFalse($lockMany, 'ReceiveTransferRequestAction must pre-lock its balances with lockMany.');
        foreach (['$this->earmarks->plan(', '$this->transit->release(', '$this->stockTransfers->execute('] as $step) {
            $position = strpos($source, $step);
            $this->assertNotFalse($position, "Step {$step} not found.");
            $this->assertLessThan($position, $lockMany, "Balances must be locked before {$step}.");
        }
    }
}
