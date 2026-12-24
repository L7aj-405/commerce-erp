<?php

namespace App\Actions\Returns;

use App\Enums\PaymentStatus;
use App\Models\CustomerReturn;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\InvoiceCoverage;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\Finance\RefundDestinationResolver;
use App\Services\Finance\ReturnRefundBoundary;
use App\Services\PaymentRefundNumberGenerator;
use App\Services\SalesOrderPaymentCalculator;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundCustomerReturnAction
{
    public function __construct(
        private readonly PaymentRefundNumberGenerator $numbers,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly AuditLogger $audit,
        private readonly FinanceClosedPeriodGuard $periods,
        private readonly InvoiceCoverage $coverage,
        private readonly ReturnRefundBoundary $boundary,
    ) {}

    public function execute(User $actor, CustomerReturn $customerReturn, Payment $payment, string $amount, string $reason, string $operationId, ?int $financialAccountId = null, ?string $method = null): PaymentRefund
    {
        app(SandboxContext::class)->assertSameEnvironment($customerReturn->sandbox_id);
        abort_unless($actor->active_organization_id === $customerReturn->organization_id && $actor->active_store_id === $customerReturn->store_id, 404);
        abort_unless($customerReturn->store()->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))->exists(), 404);
        abort_unless($actor->hasPermission($customerReturn->organization_id, 'payments.refund'), 403);
        // The payment must live in the same ledger as the return (Test payments only refund Test returns).
        abort_unless($payment->isSandboxInventory() === app(SandboxContext::class)->isSandbox(), 404);
        $amount = Decimal::positive($amount);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Le motif du remboursement est obligatoire.']);
        }

        return DB::transaction(function () use ($actor, $customerReturn, $payment, $amount, $reason, $operationId, $financialAccountId, $method) {
            // The Sales Order is locked FIRST (same order as reception): two refunds of one order, even of different
            // returns or payments, are serialized and each sees what the other already paid back.
            $order = SalesOrder::query()->where('organization_id', $customerReturn->organization_id)
                ->whereKey($customerReturn->sales_order_id)->lockForUpdate()->firstOrFail();
            $customerReturn = CustomerReturn::query()->where('organization_id', $customerReturn->organization_id)->where('store_id', $customerReturn->store_id)
                ->whereKey($customerReturn->id)->lockForUpdate()->with(['organization', 'store', 'salesOrder', 'creditNotes'])->firstOrFail();
            if ($customerReturn->status !== 'received') {
                throw ValidationException::withMessages(['return' => 'Le retour doit être réceptionné avant le remboursement.']);
            }
            $existing = PaymentRefund::query()->where('organization_id', $customerReturn->organization_id)->where('store_id', $customerReturn->store_id)->where('client_operation_id', $operationId)->first();
            if ($existing) {
                if ($existing->customer_return_id !== $customerReturn->id || $existing->payment_id !== $payment->id || Decimal::compare($existing->amount, $amount) !== 0 || $existing->reason !== trim($reason)
                    || ($financialAccountId !== null && (int) $existing->financial_account_id !== $financialAccountId)
                    || ($method !== null && $method !== '' && $existing->method->value !== $method)) {
                    throw ValidationException::withMessages(['client_operation_id' => 'Cet identifiant d’opération a déjà été utilisé avec un autre remboursement.']);
                }

                return $existing;
            }
            $payment = Payment::query()->where('organization_id', $customerReturn->organization_id)->where('store_id', $customerReturn->store_id)->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== PaymentStatus::Posted) {
                throw ValidationException::withMessages(['payment' => 'Seul un paiement comptabilisé peut être remboursé.']);
            }
            $allocation = PaymentAllocation::query()->where('organization_id', $customerReturn->organization_id)->where('payment_id', $payment->id)->where('sales_order_id', $customerReturn->sales_order_id)->lockForUpdate()->firstOrFail();
            $returnRefunded = PaymentRefund::query()->where('organization_id', $customerReturn->organization_id)->where('customer_return_id', $customerReturn->id)->where('status', 'posted')->lockForUpdate()->sum('amount');
            $paymentRefunded = PaymentRefund::query()->where('organization_id', $customerReturn->organization_id)->where('payment_id', $payment->id)->where('sales_order_id', $customerReturn->sales_order_id)->where('status', 'posted')->lockForUpdate()->sum('amount');
            // UAT-FIX-03 FIX-02: cash is refunded in the currency's minor units, against currency-precision caps computed by
            // the ONE boundary the return page also uses (ReturnRefundBoundary). Comparing a 2-decimal refund with a raw
            // 4-decimal balance (456.79 vs 456.7850) refused the very amount the page displayed.
            $currency = (string) $order->currency_code;
            ReturnRefundBoundary::assertExecutable($amount, $currency);
            if (Decimal::compare($amount, ReturnRefundBoundary::returnCap((string) $customerReturn->total_incl_tax, (string) $returnRefunded, $currency)) > 0) {
                throw ValidationException::withMessages(['amount' => 'Le remboursement dépasse le solde de ce retour.']);
            }
            if (Decimal::compare($amount, ReturnRefundBoundary::paymentCap((string) $allocation->amount, (string) $paymentRefunded, $currency)) > 0) {
                throw ValidationException::withMessages(['amount' => 'Le remboursement dépasse le solde du paiement sélectionné.']);
            }
            // R04: an invoiced return is refunded only once its credit note exists.
            if ($this->coverage->returns($order)['awaiting']->contains(fn ($line) => (int) $line->customer_return_id === (int) $customerReturn->id)) {
                throw ValidationException::withMessages(['amount' => __('returns.refund_awaits_credit')]);
            }
            // Only money actually owed back leaves the company: what is retained above the order's value after its
            // received returns (exchanges included, R03). A return on a partly paid order reduces the balance instead.
            // The owed cap never lets a refund reopen the order nor create customer debt at the currency precision.
            if (Decimal::compare($amount, $this->boundary->owedCap($order)) > 0) {
                throw ValidationException::withMessages(['amount' => __('returns.refund_exceeds_owed')]);
            }
            $refundDate = BusinessTime::today($customerReturn->organization);
            $this->periods->assertOpen($customerReturn->organization, $refundDate, 'refund_date');
            // Real outgoing account/method: defaults to the original payment's, or an authorized alternative.
            $destination = app(RefundDestinationResolver::class)->resolve($payment, $financialAccountId, $method);
            $refund = new PaymentRefund;
            $refund->organization_id = $customerReturn->organization_id;
            $refund->store_id = $customerReturn->store_id;
            $refund->payment_id = $payment->id;
            $refund->sales_order_id = $customerReturn->sales_order_id;
            $refund->customer_return_id = $customerReturn->id;
            $refund->client_operation_id = $operationId;
            $refund->financial_account_id = $destination['account']->getKey();
            $refund->refund_number = $this->numbers->next($customerReturn->organization);
            $refund->method = $destination['method'];
            $refund->status = 'posted';
            $refund->amount = $amount;
            $refund->currency_code = $payment->currency_code;
            $refund->refund_date = $refundDate;
            $refund->reason = trim($reason);
            $refund->refunded_by_user_id = $actor->id;
            $refund->save();
            $this->payments->recalculate($customerReturn->salesOrder);
            $this->audit->record('payment.refunded', $actor, $customerReturn->organization, $customerReturn->store, $refund, newValues: [
                'refund_number' => $refund->refund_number,
                'refund_date' => $refund->refund_date->toDateString(),
                'order_number' => $customerReturn->salesOrder->order_number,
                'return_number' => $customerReturn->return_number,
                'credit_note_numbers' => $customerReturn->creditNotes->where('status', 'issued')->pluck('credit_note_number')->values()->all(),
                'payment_number' => $payment->payment_number,
                'method' => $destination['method']->value,
                'financial_account_id' => $destination['account']->getKey(),
                'original_method' => $payment->method->value,
                'original_financial_account_id' => $payment->financial_account_id,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
            ]);

            return $refund;
        }, 3);
    }
}
