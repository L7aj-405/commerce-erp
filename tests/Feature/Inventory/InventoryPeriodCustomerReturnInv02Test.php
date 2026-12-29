<?php

namespace Tests\Feature\Inventory;

use App\Services\Inventory\History\InventoryPeriodReconciliation;
use Illuminate\Support\Carbon;
use Tests\Support\ReturnFlowTestCase;

/** INV-02: a delivered sale and its customer return land in their own reconciliation categories. */
class InventoryPeriodCustomerReturnInv02Test extends ReturnFlowTestCase
{
    public function test_a_sale_and_its_customer_return_are_reconciled(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');
        $order = $this->deliveredOrder();
        Carbon::setTestNow('2026-12-02 12:00:00');
        $this->received($order, '2');

        $report = app(InventoryPeriodReconciliation::class)->build($this->org->id, '2026-12-01', '2026-12-02', InventoryPeriodReconciliation::GROUP_VARIANT);

        $row = collect($report['rows'])->firstWhere('product_variant_id', $this->variant->id);
        $this->assertSame(
            ['15.0000', '-10.0000', '2.0000', '0.0000', '7.0000', '7.0000', '0.0000'],
            array_map(fn (string $field) => bcadd((string) $row[$field], '0', 4),
                ['opening_quantity', 'sales', 'customer_returns', 'other', 'theoretical_closing', 'closing_quantity', 'identity_gap']),
        );
        $this->assertSame('active', $row['class']);
    }
}
