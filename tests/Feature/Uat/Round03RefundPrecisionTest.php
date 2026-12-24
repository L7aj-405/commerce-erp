<?php

namespace Tests\Feature\Uat;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Returns\RefundCustomerReturnAction;
use App\Models\CustomerReturn;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\ReturnRefundBoundary;
use App\Services\SalesOrderPaymentCalculator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PosTestCase;

/**
 * UAT-FIX-03 FIX-02 (staging Round 03, RET-00021 / PAY-000043): refunds are executed in the currency's minor units against
 * currency-precision caps (ReturnRefundBoundary). Comparing a 2-decimal refund with a raw 4-decimal balance refused the
 * amount the page displayed; a naive "round up" would over-refund or reopen the order. Fixture: a unit price of 456.7850
 * MAD, so returning 1 of 2 units gives a return of exactly 456.7850 (a half-centime boundary).
 */
class Round03RefundPrecisionTest extends PosTestCase
{
    public function test_boundary_helpers_follow_the_currency_minor_units(): void
    {
        $this->assertSame('456.7900', ReturnRefundBoundary::money('456.7850', 'MAD'));
        $this->assertSame('456.7800', ReturnRefundBoundary::money('456.7849', 'MAD'));
        $this->assertSame('456.7850', ReturnRefundBoundary::money('456.7850', 'TND'));
        $this->assertSame('457.0000', ReturnRefundBoundary::money('456.7850', 'JPY'));
        $this->assertSame('0.0100', ReturnRefundBoundary::minorUnit('MAD'));
        $this->assertSame('0.0010', ReturnRefundBoundary::minorUnit('TND'));
        $this->assertSame('1.0000', ReturnRefundBoundary::minorUnit('JPY'));
        $this->assertTrue(ReturnRefundBoundary::isExecutable('456.7900', 'MAD'));
        $this->assertFalse(ReturnRefundBoundary::isExecutable('456.7850', 'MAD'));
        $this->assertTrue(ReturnRefundBoundary::isExecutable('456.7850', 'TND'));
        $this->assertFalse(ReturnRefundBoundary::isExecutable('456.5000', 'JPY'));
        $this->assertSame('456.7900', ReturnRefundBoundary::returnCap('456.7850', '0.0000', 'MAD'));
        $this->assertSame('0.0000', ReturnRefundBoundary::returnCap('456.7850', '456.7900', 'MAD'), 'settled return: never negative');
        $this->assertSame('100.0000', ReturnRefundBoundary::paymentCap('150.0000', '50.0000', 'MAD'));
    }

    public function test_half_centime_partial_return_refunds_the_executable_amount_without_reopening_the_order(): void
    {
        [$owner, $order, $payment] = $this->invoicedOrder();
        $return = $this->receivedReturn($owner, $order, '1.0000');
        $this->assertSame('456.7850', (string) $return->total_incl_tax, 'fixture: half-centime return');

        // Paying 456.79 would leave the order 0.005 short (a payable debt): the owed cap is 456.78.
        $this->assertSame('456.7800', app(ReturnRefundBoundary::class)->owedCap($order->fresh()));
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '456.7900'), 'amount');
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '456.7850'), 'amount', 'not executable in MAD');

        $this->refund($owner, $return, $payment, '456.7800');
        $order = $order->fresh();
        $payments = app(SalesOrderPaymentCalculator::class);
        $this->assertSame('0.0000', $payments->remainingAmount($order), 'the order is not reopened');
        $this->assertSame('paid', $order->payment_status->value);
        $this->assertSame('0.0050', app(ReturnRefundBoundary::class)->roundingDifference($order), 'explicit, never posted');
        $this->assertSame('0.0000', app(ReturnRefundBoundary::class)->owedCap($order));

        // The page offers nothing more and states the difference explicitly.
        $this->actingAs($owner)->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('refundSummary.remaining', '0.0000')->where('refundSummary.eligible', '0.0000')
            ->where('refundSummary.rounding_difference', '0.0050')->where('refundSummary.debt_reduction', '0.0000')
            ->where('stage', 'refunded'));
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '0.0100'), 'amount');
    }

    public function test_final_return_settles_everything_without_a_fractional_residue(): void
    {
        [$owner, $order, $payment] = $this->invoicedOrder();
        $first = $this->receivedReturn($owner, $order, '1.0000');
        $this->refund($owner, $first, $payment, '456.7800');
        $second = $this->receivedReturn($owner, $order, '1.0000');
        $this->assertSame('456.7850', (string) $second->total_incl_tax, 'the last return absorbs the exact residual');

        // Now the whole order is returned: 913.57 collected, 456.78 refunded, 456.79 owed back and executable.
        $this->assertSame('456.7900', app(ReturnRefundBoundary::class)->owedCap($order->fresh()));
        $this->refund($owner, $second, $payment, '456.7900');

        $order = $order->fresh();
        $payments = app(SalesOrderPaymentCalculator::class);
        $this->assertSame($payments->collectedAmount($order), $payments->refundedAmount($order), 'every collected centime paid back, no more');
        $this->assertSame('0.0000', $payments->remainingAmount($order));
        $this->assertSame('0.0000', app(ReturnRefundBoundary::class)->roundingDifference($order));
        $this->assertSame('0.0000', app(FinanceReceivablesService::class)->refundObligationAsOf($order->organization, now(), $order->store));
    }

    public function test_rounded_obligation_is_allowed_when_the_collection_already_absorbed_the_half_centime(): void
    {
        // RET-00021 shape when the order total itself carries the half centime: 456.7850 sold, 456.79 collected.
        [$owner, $order, $payment] = $this->invoicedOrder('1.0000', '456.7900');
        $return = $this->receivedReturn($owner, $order, '1.0000');
        $this->assertSame('456.7900', app(ReturnRefundBoundary::class)->owedCap($order->fresh()));
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '456.8000'), 'amount', 'one centime above the rounded obligation');

        $this->refund($owner, $return, $payment, '456.7900');
        $order = $order->fresh();
        $payments = app(SalesOrderPaymentCalculator::class);
        $this->assertSame($payments->collectedAmount($order), $payments->refundedAmount($order));
        $this->assertSame('0.0000', $payments->remainingAmount($order));
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '0.0100'), 'amount', 'nothing left: no over-refund');
    }

    public function test_amounts_just_below_and_above_the_cap_and_several_refunds_on_one_return(): void
    {
        [$owner, $order, $payment] = $this->invoicedOrder();
        $return = $this->receivedReturn($owner, $order, '1.0000');
        $this->refund($owner, $return, $payment, '456.7700');
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '0.0200'), 'amount', '0.01 above the remaining cap');
        $this->refund($owner, $return, $payment, '0.0100');
        $this->assertSame(2, PaymentRefund::query()->where('customer_return_id', $return->id)->count());
        $this->assertRefused(fn () => $this->refund($owner, $return, $payment, '0.0100'), 'amount');
    }

    public function test_the_original_payment_allocation_bounds_the_refund(): void
    {
        [$owner, $order] = $this->invoicedOrder('2.0000', null, split: true);
        $return = $this->receivedReturn($owner, $order, '1.0000');
        $card = Payment::query()->where('organization_id', $order->organization_id)->where('method', 'card')->sole();
        $cash = Payment::query()->where('organization_id', $order->organization_id)->where('method', 'cash')->sole();
        // The card paid 100.00 only: 100.01 on it is refused even though 456.78 is owed back.
        $this->assertRefused(fn () => $this->refund($owner, $return, $card, '100.0100'), 'amount');
        $this->refund($owner, $return, $card, '100.0000');
        $this->refund($owner, $return, $cash, '356.7800');
        $this->assertSame('0.0000', app(ReturnRefundBoundary::class)->owedCap($order->fresh()));
    }

    public function test_damaged_disposition_and_credit_note_do_not_change_the_boundary(): void
    {
        [$owner, $order, $payment] = $this->invoicedOrder();
        $return = $this->receivedReturn($owner, $order, '1.0000', 'damaged');
        $this->assertSame('issued', $return->creditNotes()->sole()->status, 'credit note issued at reception');
        $this->assertSame('456.7850', (string) $return->creditNotes()->sole()->total_incl_tax, 'documents keep the exact internal value');
        $this->refund($owner, $return, $payment, '456.7800');
        $this->assertSame('0.0000', app(SalesOrderPaymentCalculator::class)->remainingAmount($order->fresh()));
    }

    public function test_page_suggests_the_executable_amount_and_two_identical_refunds_with_new_operation_ids_both_post(): void
    {
        [$owner, $order, $payment] = $this->invoicedOrder();
        $return = $this->receivedReturn($owner, $order, '1.0000');
        $this->actingAs($owner)->get("/sales/returns/{$return->id}")->assertInertia(fn (Assert $page) => $page
            ->where('refundSummary.remaining', '456.7800')->where('payments.0.suggested_amount', '456.7800'));

        // FIX-06: two refunds of the same amount on the same payment are two refunds when each has its own operation id.
        foreach ([1, 2] as $attempt) {
            $this->post("/sales/returns/{$return->id}/refunds", ['payment_id' => $payment->id, 'amount' => '100.00', 'reason' => 'Acompte de remboursement',
                'client_operation_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        }
        $this->assertSame(2, PaymentRefund::query()->where('customer_return_id', $return->id)->count());
        // An imprecise amount is refused with a visible field error, never silently.
        $this->post("/sales/returns/{$return->id}/refunds", ['payment_id' => $payment->id, 'amount' => '10.005', 'reason' => 'x',
            'client_operation_id' => (string) Str::uuid()])->assertSessionHasErrors('amount');
    }

    /** @return array{User, SalesOrder, Payment} */
    private function invoicedOrder(string $quantity = '2.0000', ?string $paid = null, bool $split = false): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $settings = $organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $organization->settings = $settings;
        $organization->save();
        $variant = $this->createProduct($organization, 'Lampe Ziz', 'ZIZ-R03', ['default_sale_price' => '456.7850'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, $quantity);
        $payload = $this->posPayload($warehouse, [$this->posCatalogLine($variant, ['quantity' => $quantity])]);
        if ($split) {
            $cash = $this->createPosAccount($organization, 'cash', 'R03-CASH');
            $card = $this->createPosAccount($organization, 'card_clearing', 'R03-CARD');
            $payload['payments'] = [$this->posPayment($cash, '813.5700'), $this->posPayment($card, '100.0000', ['method' => 'card', 'cash_received' => null])];
        } elseif ($paid !== null) {
            $payload['payments'][0]['amount'] = $paid;
            $payload['payments'][0]['cash_received'] = $paid;
        }
        $this->actingAs($owner)->post(route('pos.sales.store'), $payload)->assertRedirect();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->sole();
        $this->assertSame($quantity === '1.0000' ? '456.7850' : '913.5700', (string) $order->total_incl_tax, 'fixture: no tax, exact price');
        app(IssueInvoiceAction::class)->execute($owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order));
        $payment = Payment::query()->whereHas('allocations', fn ($query) => $query->where('sales_order_id', $order->id))->orderBy('id')->firstOrFail();

        return [$owner, $order->fresh(), $payment];
    }

    private function receivedReturn(User $owner, SalesOrder $order, string $quantity, string $disposition = 'restock'): CustomerReturn
    {
        $return = app(CreateCustomerReturnAction::class)->execute($owner, $order->fresh(), [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity]],
            'Retour client', $disposition, (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($owner, $return);

        return $return->fresh();
    }

    private function refund(User $owner, CustomerReturn $return, Payment $payment, string $amount): PaymentRefund
    {
        return app(RefundCustomerReturnAction::class)->execute($owner, $return->fresh(), $payment, $amount, 'Remboursement', (string) Str::uuid());
    }

    private function assertRefused(callable $attempt, string $field, string $message = ''): void
    {
        try {
            $attempt();
            $this->fail('Expected a refusal on '.$field.($message !== '' ? ' ('.$message.')' : ''));
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), $message);
        }
    }
}
