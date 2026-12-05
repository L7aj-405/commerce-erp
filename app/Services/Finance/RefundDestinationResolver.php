<?php

namespace App\Services\Finance;

use App\Enums\FinancialAccountStatus;
use App\Enums\PaymentMethod;
use App\Models\FinancialAccount;
use App\Models\Payment;
use Illuminate\Validation\ValidationException;

/**
 * Decides the REAL outgoing method and financial account of a customer refund.
 *
 * Default (no override): the original payment's method and account — historical behavior.
 * Override: the money may leave through another authorized account/method (e.g. a bank-transfer
 * receipt refunded in cash). The original payment is never touched; this only chooses where the
 * separate outgoing payment_refunds row is booked. Same validation as an incoming payment
 * (RecordPaymentAction): same organization, active account, same currency, method accepted by
 * the account. No external transfer is ever initiated. Must be called inside the refund
 * transaction (locks the account row).
 */
class RefundDestinationResolver
{
    /** @return array{account: FinancialAccount, method: PaymentMethod} */
    public function resolve(Payment $payment, ?int $financialAccountId, ?string $method): array
    {
        $methodEnum = $method === null || $method === '' ? $payment->method : PaymentMethod::tryFrom($method);
        if ($methodEnum === null) {
            throw ValidationException::withMessages(['method' => 'Mode de remboursement invalide.']);
        }

        $accountId = $financialAccountId ?: $payment->financial_account_id;
        $account = FinancialAccount::query()
            ->where('organization_id', $payment->organization_id)
            ->whereKey($accountId)
            ->lockForUpdate()
            ->first();
        if (! $account) {
            throw ValidationException::withMessages(['financial_account_id' => 'Compte financier de remboursement introuvable.']);
        }

        $isOverride = (int) $account->getKey() !== (int) $payment->financial_account_id || $methodEnum !== $payment->method;
        if ($isOverride) {
            if ($account->status !== FinancialAccountStatus::Active) {
                throw ValidationException::withMessages(['financial_account_id' => 'Seul un compte financier actif peut servir au remboursement.']);
            }
            if ($account->currency_code !== $payment->currency_code) {
                throw ValidationException::withMessages(['financial_account_id' => 'La devise du compte de remboursement doit correspondre à celle du paiement.']);
            }
            if (! $account->acceptsMethod($methodEnum)) {
                throw ValidationException::withMessages(['financial_account_id' => 'Le compte financier sélectionné n’est pas compatible avec ce mode de remboursement.']);
            }
        }

        return ['account' => $account, 'method' => $methodEnum];
    }
}
