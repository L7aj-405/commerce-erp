<?php

namespace Tests\Feature\Uat;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\CustomerReturn;
use App\Models\SalesOrder;
use Illuminate\Support\Str;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-01 T22: a return only owes money back for what was paid above the order's value after returns. The rest of the
 * returned value reduces the debt; the return page must never present it as "to refund".
 */
class UatReturnRefundInformationTest extends CommercialFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
    }

    private function receivedReturn(SalesOrder $order, string $quantity): CustomerReturn
    {
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
            'sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity, 'disposition' => 'resalable',
        ]], 'Ne convient pas', 'restock', (string) Str::uuid());

        return app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return)->fresh();
    }

    private function same(string $expected): \Closure
    {
        return fn ($value) => bccomp((string) $value, $expected, 4) === 0;
    }

    public function test_partially_paid_order_return_reduces_the_debt_and_owes_no_refund(): void
    {
        $order = $this->order('10'); // 10 000 MAD
        $this->ship($order, '10');
        $this->receipt('3000', [[$order, '3000']]);
        $return = $this->receivedReturn($order, '2'); // 2 000 MAD

        $this->actingAs($this->owner)->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('refundSummary.remaining', $this->same('0'))
            ->where('refundSummary.eligible', $this->same('0'))
            ->where('refundSummary.debt_reduction', $this->same('2000'))
            ->where('refundSummary.order_outstanding', $this->same('5000'))
            ->where('can.refund', fn ($allowed) => is_bool($allowed))
            ->where('stage', fn ($stage) => $stage !== 'refund_pending'));
    }

    public function test_overpaid_order_return_still_shows_the_real_refund_obligation(): void
    {
        $order = $this->order('10');
        $this->ship($order, '10');
        $this->receipt('10000', [[$order, '10000']]);
        $return = $this->receivedReturn($order, '2');

        $this->actingAs($this->owner)->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('refundSummary.remaining', $this->same('2000'))
            ->where('refundSummary.eligible', $this->same('2000'))
            ->where('refundSummary.debt_reduction', $this->same('0'))
            ->where('refundSummary.order_outstanding', $this->same('0'))
            ->where('stage', 'refund_pending'));
    }

    public function test_split_case_refunds_only_the_paid_excess(): void
    {
        // 10 000 order, 9 000 paid, 2 000 returned: the order is now worth 8 000, so 1 000 is owed back and 1 000 reduced the debt.
        $order = $this->order('10');
        $this->ship($order, '10');
        $this->receipt('9000', [[$order, '9000']]);
        $return = $this->receivedReturn($order, '2');

        $this->actingAs($this->owner)->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('refundSummary.remaining', $this->same('1000'))
            ->where('refundSummary.debt_reduction', $this->same('1000'))
            ->where('refundSummary.order_outstanding', $this->same('0')));
    }
}
