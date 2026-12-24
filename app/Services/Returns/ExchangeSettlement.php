<?php

namespace App\Services\Returns;

use App\Enums\PaymentStatus;
use App\Models\CustomerExchange;
use App\Services\Finance\ReturnRefundBoundary;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\Money;

/**
 * R03 - what the settlement of an exchange still requires, from the financial position of the WHOLE exchanged order
 * (original sale, received return, replacement goods, posted payments and refunds), never from the price difference
 * alone. Other orders and invoices are never offset.
 *
 *   dearer replacement   collect the difference, never more than the order still owes;
 *   cheaper replacement  refund only what the order retains above its value, never more than the difference;
 *   otherwise            nothing: any balance still owed stays on the order, visible as to collect.
 *
 * Nothing is paid or refunded automatically. The stored price difference is never rewritten.
 *
 * UAT-FIX-03 closure: a refund requirement is the EXECUTABLE amount (ReturnRefundBoundary::refundable(), the rule the refund
 * itself enforces). A sub-minor-unit residue (e.g. 0.0050 MAD after refunding 456.78 of 456.7850) can never be paid out
 * without creating customer debt: it no longer keeps the exchange waiting for an impossible refund; it is returned as
 * `rounding_difference` and stays visible on the order and in the refund-obligation reports (never written off).
 */
class ExchangeSettlement
{
    public const NONE = 'none';

    public const PAYMENT = 'payment';

    public const REFUND = 'refund';

    public function __construct(private readonly SalesOrderPaymentCalculator $payments) {}

    /** @return array{direction: string, amount: string, balance_due: string, owed_back: string, rounding_difference: string} */
    public function requirement(CustomerExchange $exchange): array
    {
        $order = $exchange->salesOrder()->firstOrFail();
        $retention = $this->payments->retention($order);
        $due = Money::outstanding($retention['commercial_total'], $this->nonNegative($retention['paid']), $order->currency_code);
        $owed = $this->payments->owedBackAmount($order);
        $direction = self::NONE;
        $amount = '0.0000';
        $rounding = '0.0000';
        $difference = $exchange->replacement_fulfilled_at === null ? '0.0000' : (string) $exchange->difference_amount;

        if (Decimal::compare($difference, '0') > 0) {
            $paid = $exchange->payments()->get()->where('status', PaymentStatus::Posted)->reduce(fn (string $sum, $payment) => Decimal::add($sum, $payment->amount), '0.0000');
            $amount = $this->smallest($this->nonNegative(Decimal::subtract($difference, $paid)), $due);
            $direction = self::PAYMENT;
        } elseif (Decimal::compare($difference, '0') < 0) {
            $refunded = $exchange->customerReturn()->firstOrFail()->refunds()->where('status', 'posted')->get()
                ->reduce(fn (string $sum, $refund) => Decimal::add($sum, $refund->amount), '0.0000');
            $exact = $this->smallest($this->nonNegative(Decimal::subtract(Decimal::subtract('0.0000', $difference), $refunded)), $owed);
            $amount = ReturnRefundBoundary::refundable($exact, $order->currency_code);
            $rounding = Decimal::subtract($exact, $amount);
            $direction = self::REFUND;
        }
        if (Decimal::compare($amount, '0') <= 0) {
            [$direction, $amount] = [self::NONE, '0.0000'];
        }

        return ['direction' => $direction, 'amount' => $amount, 'balance_due' => $due, 'owed_back' => $owed, 'rounding_difference' => $rounding];
    }

    private function smallest(string $a, string $b): string
    {
        return Decimal::compare($a, $b) <= 0 ? $a : $b;
    }

    private function nonNegative(string $amount): string
    {
        return Decimal::compare($amount, '0') < 0 ? '0.0000' : $amount;
    }
}
