<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-02 P-04 (T14): a transfer receipt locks all its source and destination balances in one canonical lockMany call
 * before the holds, the transit release and the ledger transfer touch any of them; a stock transfer locks its balances
 * before its number sequence (canonical order: balances before sequences).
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

    public function test_a_stock_transfer_locks_its_balances_before_its_number_sequence(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Inventory/CreateStockTransferAction.php');

        $lockMany = strpos($source, '$this->balances->lockMany(');
        $sequence = strpos($source, '$this->numbers->next(');
        $this->assertNotFalse($lockMany, 'CreateStockTransferAction must pre-lock its balances with lockMany.');
        $this->assertNotFalse($sequence);
        $this->assertLessThan($sequence, $lockMany, 'Balances (level 9) must be locked before the transfer number sequence (level 14).');
    }
}
