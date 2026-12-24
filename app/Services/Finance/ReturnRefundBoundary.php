<?php

namespace App\Services\Finance;

use App\Enums\SalesOrderStatus;
use App\Models\SalesOrder;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * UAT-FIX-03 FIX-02 — the ONE currency-precision settlement boundary of a customer-return refund.
 *
 * Documents (orders, returns, credit notes) keep the exact internal 4-decimal scale; cash only moves in the currency's
 * minor units (Money::scale: 0, 2 or 3 decimals). A refund is therefore executed at the currency precision and bounded by
 * three authoritative currency amounts, each the internal balance rounded half-up ONCE (the same rule as every displayed
 * amount, Decimal::round):
 *
 *   return cap   = round(return TTC - posted refunds of the return)
 *   payment cap  = round(allocation of the payment to the order - posted refunds of that payment on the order)
 *   owed cap     = round(net retained - commercial total), lowered by ONE minor unit when paying that rounded amount would
 *                  leave a payable balance on the order (Money::outstanding > 0): a refund never reopens a settled order and
 *                  never creates artificial customer debt.
 *
 * Example (MAD): a return of 456.7850 on an order paid in full at its currency-rounded total gives an owed cap of 456.79 and
 * a refund of 456.79 settles everything (no residue at the currency precision). When the order's own figures cannot absorb
 * the extra half centime (e.g. order 1 000.0000 paid 1 000.00, return 456.7850) the owed cap is 456.78: the remaining
 * 0.0050 is a rounding difference stated explicitly (roundingDifference()), never a hidden over-refund nor a debt.
 *
 * Used by RefundCustomerReturnAction (validation, under the order lock) and CustomerReturnController (what the page
 * offers), so the page never proposes an amount the server refuses.
 *
 * UAT-FIX-03 closure — the same owed rule (refundable()) splits every reported refund obligation (FinanceReceivablesService
 * refund obligation rows, the refunds dashboard, the monthly situation and its exports) into the amount that can actually be
 * paid out and the sub-minor-unit rounding difference. The two parts always add up to the exact internal obligation: nothing
 * is written off, posted or hidden.
 */
final class ReturnRefundBoundary
{
    public function __construct(private readonly SalesOrderPaymentCalculator $payments) {}

    /** An internal amount rounded half-up once to the currency precision, as a canonical 4-decimal string (456.7850 -> 456.7900). */
    public static function money(string $amount, ?string $currencyCode): string
    {
        return Decimal::normalize(Decimal::round($amount, Money::scale($currencyCode)));
    }

    /** One minor unit of the currency (0.0100 MAD, 0.0010 TND, 1.0000 JPY). */
    public static function minorUnit(?string $currencyCode): string
    {
        $scale = Money::scale($currencyCode);

        return Decimal::normalize($scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1');
    }

    /** True when the amount can be paid out in this currency (no digit below its minor unit). */
    public static function isExecutable(string $amount, ?string $currencyCode): bool
    {
        return Decimal::compare(Decimal::normalize($amount), self::money($amount, $currencyCode)) === 0;
    }

    public static function assertExecutable(string $amount, ?string $currencyCode): void
    {
        if (! self::isExecutable($amount, $currencyCode)) {
            throw ValidationException::withMessages(['amount' => __('returns.refund_precision', ['decimals' => Money::scale($currencyCode)])]);
        }
    }

    /** Currency cap of what is left to refund on a return: never negative. */
    public static function returnCap(string $returnTotal, string $returnRefunded, ?string $currencyCode): string
    {
        return self::floorZero(self::money(Decimal::subtract($returnTotal, $returnRefunded), $currencyCode));
    }

    /** Currency cap of what may still be paid back on one payment allocation of the order: never negative. */
    public static function paymentCap(string $allocated, string $paymentRefunded, ?string $currencyCode): string
    {
        return self::floorZero(self::money(Decimal::subtract($allocated, $paymentRefunded), $currencyCode));
    }

    /**
     * The part of an exact internal amount owed back that can be paid out in the currency without creating a payable balance:
     * the amount rounded half-up to the minor unit, except on an exact half unit, which rounds DOWN (paying 0.01 for an owed
     * 0.0050 would leave 0.0050 the customer owes, and Money::outstanding treats half a minor unit as payable). Never negative.
     * Examples (MAD): 456.7850 -> 456.78, 456.7867 -> 456.79, 0.0050 -> 0.00, 0.0067 -> 0.01; (TND) 0.0005 -> 0.000.
     */
    public static function refundable(string $owed, ?string $currencyCode): string
    {
        if (Decimal::compare($owed, InventoryQuantity::ZERO) <= 0) {
            return InventoryQuantity::ZERO;
        }
        $cap = self::money($owed, $currencyCode);
        if (Decimal::compare(Decimal::subtract($cap, $owed), self::halfUnit($currencyCode)) === 0) {
            $cap = Decimal::subtract($cap, self::minorUnit($currencyCode));
        }

        return self::floorZero($cap);
    }

    /**
     * An exact obligation split into what is refundable now and the explicit rounding difference (owed - refundable, which
     * may be slightly negative when the half-up rounding pays a few ten-thousandths more, e.g. 0.0067 owed -> 0.01 refundable,
     * difference -0.0033, still below the payable threshold). refundable + rounding_difference = owed, always.
     *
     * @return array{owed: string, refundable: string, rounding_difference: string}
     */
    public static function split(string $owed, ?string $currencyCode): array
    {
        $owed = Decimal::normalize($owed);
        $refundable = self::refundable($owed, $currencyCode);

        return ['owed' => $owed, 'refundable' => $refundable, 'rounding_difference' => Decimal::subtract($owed, $refundable)];
    }

    /**
     * Currency cap of the money owed back on the order: refundable() of the net excess, so a refund never leaves a payable
     * balance on the order. A cancelled order owes back everything it retained, rounded half-up (no balance can reopen).
     */
    public function owedCap(SalesOrder $order): string
    {
        $currency = (string) $order->currency_code;
        $retention = $this->payments->retention($order);
        $owed = Decimal::subtract($retention['paid'], $retention['commercial_total']);
        if (Decimal::compare($owed, InventoryQuantity::ZERO) <= 0) {
            return InventoryQuantity::ZERO;
        }

        return $order->status === SalesOrderStatus::Cancelled ? self::floorZero(self::money($owed, $currency)) : self::refundable($owed, $currency);
    }

    /**
     * The explicit rounding difference left on the order once nothing more can be refunded at the currency precision:
     * net retained - commercial total - owed cap, when it is not zero (e.g. 0.0050 MAD still retained, below one centime
     * and not executable without creating debt). Read-only, for display and reconciliation; it is never posted.
     */
    public function roundingDifference(SalesOrder $order): string
    {
        $retention = $this->payments->retention($order);
        $owed = Decimal::subtract($retention['paid'], $retention['commercial_total']);
        if (Decimal::compare($owed, InventoryQuantity::ZERO) <= 0) {
            return InventoryQuantity::ZERO;
        }

        return Decimal::subtract($owed, $this->owedCap($order));
    }

    /** min() of currency amounts. */
    public static function min(string ...$amounts): string
    {
        return array_reduce($amounts, fn (?string $min, string $amount) => $min === null || Decimal::compare($amount, $min) < 0 ? $amount : $min);
    }

    private static function halfUnit(?string $currencyCode): string
    {
        return Decimal::normalize(Decimal::divide(self::minorUnit($currencyCode), '2', 4));
    }

    private static function floorZero(string $amount): string
    {
        return Decimal::compare($amount, InventoryQuantity::ZERO) < 0 ? InventoryQuantity::ZERO : $amount;
    }
}
