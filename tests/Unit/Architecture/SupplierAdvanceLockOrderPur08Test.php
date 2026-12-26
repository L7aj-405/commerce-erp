<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-08: supplier advance allocation follows the house lock order of ReverseFinanceOutgoingPaymentAction
 * (obligations ascending, then the payment), checked on the source like the PUR-07 guard.
 */
class SupplierAdvanceLockOrderPur08Test extends TestCase
{
    private function source(string $file = 'Suppliers/ManageSupplierAdvanceAction.php'): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Finance/'.$file);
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

    public function test_allocating_locks_obligations_then_the_payment_then_checks_the_period(): void
    {
        $this->assertOrdered($this->source(), [
            'public function allocate(', 'ksort($rows)', '$obligations = FinanceObligation::query()', "->orderBy('id')->lockForUpdate()",
            '$this->lockedAdvance(', "'effective_date'", '$this->periods->assertOpen(', 'SupplierAdvanceBalance::available(',
            '$this->calculator->values(', '$row->save()',
        ]);
    }

    public function test_deallocating_locks_the_obligation_the_payment_then_the_allocation(): void
    {
        $this->assertOrdered($this->source(), [
            'public function deallocate(', 'DB::transaction(', 'FinanceObligation::query()', '->lockForUpdate()', '$this->lockedAdvance(',
            '$allocation = FinanceOutgoingPaymentAllocation::query()', '->lockForUpdate()', '$this->periods->assertOpen(', '$allocation->delete()',
        ]);
    }

    public function test_the_advance_payment_is_locked_for_update(): void
    {
        $this->assertOrdered($this->source(), ['private function lockedAdvance(', 'FinanceOutgoingPayment::query()', '->lockForUpdate()']);
    }

    public function test_the_reversal_uses_the_same_order(): void
    {
        $this->assertOrdered($this->source('ReverseFinanceOutgoingPaymentAction.php'), [
            'FinanceObligation::query()', "->orderBy('id')->lockForUpdate()", '$payment = FinanceOutgoingPayment::query()', '->lockForUpdate()',
        ]);
    }

    public function test_the_payment_is_never_modified(): void
    {
        $source = $this->source();
        $this->assertStringNotContainsString('->update(', $source);
        $this->assertStringNotContainsString('$payment->amount =', $source);
        $this->assertStringNotContainsString('$payment->save(', $source);
        $this->assertStringNotContainsString("DB::table('finance_outgoing_payments')", $source);
    }
}
