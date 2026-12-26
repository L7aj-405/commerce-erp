<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * INV-01 §2.3: balances (level 9) → cost states (11) → session (12) → lines, checked on the source like the PUR-08 guard.
 */
class InventoryCountLockOrderInv01Test extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/app/'.$file);
    }

    private function action(string $name): string
    {
        return $this->source("Actions/Inventory/Counts/{$name}.php");
    }

    /** @param list<string> $needles in the order they must appear */
    private function assertOrdered(string $source, array $needles): void
    {
        $previous = -1;
        foreach ($needles as $needle) {
            $position = strpos($source, $needle, $previous + 1);
            $this->assertNotFalse($position, "'{$needle}' not found after the previous step.");
            $previous = $position;
        }
    }

    public function test_posting_locks_balances_then_cost_states_then_the_session_then_the_lines(): void
    {
        $this->assertOrdered($this->action('PostInventoryCountAction'), [
            'public function execute(', 'DB::transaction(', '->balances->lockMany(', '->costs->lockStates(', '->lockSession(',
            '->assertStatus(', '->lockForUpdate()', '->adjust->record(',
        ]);
    }

    public function test_starting_locks_the_balances_before_the_session(): void
    {
        $this->assertOrdered($this->action('StartInventoryCountAction'), [
            'public function execute(', 'DB::transaction(', '->balances->lockMany(', '->lockSession(', 'InventoryCountLine::query()->insert(',
        ]);
    }

    public function test_cancelling_locks_the_balances_before_the_session(): void
    {
        $this->assertOrdered($this->action('CancelInventoryCountAction'), [
            'public function execute(', 'DB::transaction(', '->balances->lockMany(', '->lockSession(', "'count_freeze_session_id' => null",
        ]);
    }

    public function test_recording_an_entry_locks_the_balance_before_the_session_and_the_line(): void
    {
        $source = $this->action('RecordInventoryCountEntryAction');
        $this->assertOrdered($source, ['private function lockLine(', '->balances->lock(', '->lockSession(', 'InventoryCountLine::query()', '->lockForUpdate()']);
        $this->assertOrdered($source, ['public function record(', 'DB::transaction(', '->lockLine(', 'new InventoryCountEntry']);
        $this->assertOrdered($source, ['public function void(', 'DB::transaction(', '->lockLine(', 'new InventoryCountEntry']);
        $this->assertOrdered($source, ['public function addFoundVariant(', 'DB::transaction(', '->balances->lock(', '->lockSession(']);
    }

    public function test_review_and_submit_lock_the_session_before_the_lines(): void
    {
        $this->assertOrdered($this->action('SubmitInventoryCountAction'), ['DB::transaction(', '->lockSession(', '->lockForUpdate()']);
        $this->assertOrdered($this->action('ReviewInventoryCountAction'), ['public function requestRecount(', '->lockSession(', '->lockLines(']);
        $this->assertOrdered($this->action('ReviewInventoryCountAction'), ['public function approve(', '->lockSession(', '->lockLines(', 'new InventoryCountApproval']);
    }

    public function test_closing_locks_only_the_session_before_archiving(): void
    {
        $source = $this->action('CloseInventoryCountAction');
        $this->assertOrdered($source, ['DB::transaction(', '->lockSession(', '->assertStatus(', '->put(', '->save()']);
        $this->assertStringNotContainsString('->balances->', $source);
    }

    public function test_the_balance_locker_checks_the_freeze_marker_on_the_locked_row(): void
    {
        $this->assertOrdered($this->source('Services/InventoryBalanceLocker.php'), ['->lockForUpdate()->firstOrFail()', 'assertWritable($balance)']);
    }

    public function test_posting_writes_stock_only_through_the_guarded_adjustment(): void
    {
        $source = $this->action('PostInventoryCountAction');
        $this->assertStringNotContainsString('new InventoryMovement', $source);
        $this->assertStringNotContainsString('->on_hand =', $source);
        $this->assertStringNotContainsString("DB::table('inventory_movements')", $source);
    }
}
