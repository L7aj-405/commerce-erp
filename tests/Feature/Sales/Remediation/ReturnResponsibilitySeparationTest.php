<?php

namespace Tests\Feature\Sales\Remediation;

use App\Models\CreditNote;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\FinanceReconciliationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ReturnFlowTestCase;

/** FC-03.3-R2 / R04: physical reception, financial processing and refund are separate authorities. */
class ReturnResponsibilitySeparationTest extends ReturnFlowTestCase
{
    private User $warehouseUser;

    private User $financeUser;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->warehouseUser = $this->member(['sales_returns.view', 'sales_returns.receive']);
        $this->financeUser = $this->member(['sales_returns.view', 'credit_notes.view', 'credit_notes.issue']);
        $this->cashier = $this->member(['sales_returns.view', 'payments.view', 'payments.refund']);
        $this->activate($this->owner, $this->org, $this->store);
    }

    private function invoiced(string $paid = '12000.0000'): SalesOrder
    {
        $order = $this->deliveredOrder($paid);
        $this->issue($this->draft($order));

        return $order->fresh();
    }

    private function returnMovements(): int
    {
        return InventoryMovement::query()->where('movement_type', 'customer_return')->count();
    }

    /** @return list<string> receivable, refund owed, pending credit */
    private function figures(SalesOrder $order): array
    {
        $position = app(CustomerFinancialPositionService::class)
            ->forCustomers($this->org->fresh(), [$order->customer_id], $this->owner)[$order->customer_id];

        return [$position['receivable'], $position['refund_obligation'], $position['pending_credit']];
    }

    public function test_warehouse_receives_finance_credits_and_the_cashier_refunds(): void
    {
        $order = $this->invoiced();
        $return = $this->openReturn($order, '4');
        $this->assertSame('draft', CreditNote::query()->sole()->status, 'provisional until finance issues it');

        $this->receiveAs($return, $this->warehouseUser)->assertSessionHasNoErrors();
        $this->receiveAs($return, $this->warehouseUser);

        $this->assertSame(['received', 'pending'], [$return->fresh()->status, $return->fresh()->financial_status]);
        $this->assertSame([1, 'draft'], [$this->returnMovements(), CreditNote::query()->sole()->status]);
        $this->assertSame(['0.0000', '4800.0000', '4800.0000'], $this->figures($order), 'owed back from reception, without a credit note');
        $this->assertSame(0, DB::table('payment_refunds')->count(), 'nothing is refunded automatically');
        $this->refundAs($return, '4800', $this->cashier)->assertSessionHasErrors(['amount' => __('returns.refund_awaits_credit')]);

        $this->processAs($return, $this->financeUser)->assertSessionHasNoErrors();
        $this->processAs($return, $this->financeUser)->assertSessionHasNoErrors();

        $this->assertSame([1, 'issued'], [CreditNote::query()->count(), CreditNote::query()->sole()->status]);
        $this->assertSame(['processed', $this->financeUser->id], [$return->fresh()->financial_status, (int) $return->fresh()->financial_processed_by_user_id]);
        $this->assertSame(['0.0000', '4800.0000', '0.0000'], $this->figures($order), 'counted once');
        $operation = (string) Str::uuid();
        $this->refundAs($return, '4800', $this->cashier, $operation)->assertSessionHasNoErrors();
        $this->refundAs($return, '4800', $this->cashier, $operation)->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('payment_refunds')->count());
        $this->assertSame(['0.0000', '0.0000', '0.0000'], $this->figures($order));
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'sales_return.financials_processed')->count());
    }

    public function test_a_pending_credit_reduces_an_unpaid_receivable_and_reconciles(): void
    {
        $order = $this->invoiced();
        $this->web()->actingAs($this->owner)->post(route('payments.reverse', Payment::query()->sole()), ['reason' => 'QA'])->assertSessionHasNoErrors();
        $this->receiveAs($this->openReturn($order, '4'), $this->warehouseUser)->assertSessionHasNoErrors();

        $this->assertSame(['7200.0000', '0.0000', '4800.0000'], $this->figures($order));
        $this->assertSame('pass', app(FinanceReconciliationService::class)->r1ReceivablesEqualExposure($this->org->fresh())['status']);
    }

    public function test_warehouse_staff_cannot_touch_money_or_read_amounts(): void
    {
        $order = $this->invoiced();
        $return = $this->openReturn($order, '4');

        $this->web()->actingAs($this->warehouseUser)->get(route('sales.returns.show', $return))->assertOk()->assertInertia(fn ($page) => $page
            ->where('refundSummary', null)->where('creditSummary', null)->where('payments', [])
            ->missing('customerReturn.total_incl_tax')->missing('customerReturn.lines.0.total_incl_tax')->missing('customerReturn.lines.0.unit_price_incl_tax')
            ->missing('customerReturn.sales_order.total_incl_tax')->where('customerReturn.credit_notes', [])->has('customerReturn.lines.0.quantity')
            ->where('can.receive', true)->where('can.refund', false)->where('can.processFinancials', false));
        $this->web()->actingAs($this->warehouseUser)->get(route('sales.returns.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->missing('returns.data.0.total_incl_tax')->where('pendingFinancials', null));
        $this->web()->actingAs($this->warehouseUser)->get(route('sales.orders.show', $order))->assertForbidden();

        $this->receiveAs($return, $this->warehouseUser)->assertSessionHasNoErrors();
        $writes = $this->writeFootprint();
        $this->processAs($return, $this->warehouseUser)->assertForbidden();
        $this->refundAs($return, '1', $this->warehouseUser)->assertForbidden();
        $this->assertSame($writes, $this->writeFootprint());
    }

    public function test_finance_cannot_receive_stock_and_a_user_without_refund_permission_cannot_refund(): void
    {
        $order = $this->invoiced();
        $return = $this->openReturn($order, '4');
        $writes = $this->writeFootprint();

        $this->receiveAs($return, $this->financeUser)->assertForbidden();
        $this->receiveAs($return, $this->cashier)->assertForbidden();
        $this->processAs($return, $this->financeUser)->assertForbidden();
        $this->assertSame($writes, $this->writeFootprint());

        $this->receiveAs($return, $this->warehouseUser);
        $this->processAs($return, $this->cashier)->assertForbidden();
        $this->processAs($return, $this->financeUser)->assertSessionHasNoErrors();
        $this->refundAs($return, '4800', $this->financeUser)->assertForbidden();
    }

    public function test_one_fully_authorized_user_completes_everything_in_one_reception(): void
    {
        $order = $this->invoiced();
        $return = $this->openReturn($order, '4');

        $this->receiveAs($return)->assertSessionHasNoErrors();

        $this->assertSame(['processed', 'issued'], [$return->fresh()->financial_status, CreditNote::query()->sole()->status]);
        $this->refundAs($return, '4800')->assertSessionHasNoErrors();
        $this->web()->actingAs($this->owner)->get(route('sales.returns.show', $return))->assertInertia(fn ($page) => $page->where('stage', 'refunded'));
    }

    public function test_an_uninvoiced_return_needs_no_financial_processing(): void
    {
        $order = $this->deliveredOrder('12000.0000');
        $return = $this->openReturn($order, '4');
        $this->receiveAs($return, $this->warehouseUser)->assertSessionHasNoErrors();

        $this->assertSame('not_required', $return->fresh()->financial_status);
        $this->refundAs($return, '4800', $this->cashier)->assertSessionHasNoErrors();
    }

    public function test_financial_processing_is_isolated_by_organization_and_store(): void
    {
        $order = $this->invoiced();
        $return = $this->openReturn($order, '4');
        $this->receiveAs($return, $this->warehouseUser);
        $elsewhere = $this->member(['sales_returns.view', 'credit_notes.issue', 'sales_returns.receive'], $this->secondStore);
        $stranger = User::factory()->create();
        $other = $this->createOrganization($stranger, 'Autre organisation');
        $this->activate($stranger, $other, $this->createStore($other, $stranger, 'Autre'));
        $writes = $this->writeFootprint();

        foreach ([$elsewhere, $stranger] as $user) {
            $this->assertContains($this->processAs($return, $user)->status(), [403, 404]);
        }
        $this->assertSame($writes, $this->writeFootprint());
    }
}
