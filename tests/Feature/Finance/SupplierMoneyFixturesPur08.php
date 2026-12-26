<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Finance\ReverseFinanceOutgoingPaymentAction;
use App\Actions\Finance\Suppliers\ManageSupplierAdvanceAction;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinancialAccount;
use App\Services\Finance\SupplierAdvanceBalance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** PUR-08 shared helpers for test classes extending Pur07TestCase: manual payables, payments and advances. */
trait SupplierMoneyFixturesPur08
{
    /** Travels to 10:00 on the given day. */
    protected function on(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 10:00:00'));
    }

    protected function account(string $currency = 'MAD'): FinancialAccount
    {
        $account = new FinancialAccount;
        $account->forceFill(['organization_id' => $this->organization->id, 'name' => 'Banque '.Str::random(4), 'code' => 'B'.Str::upper(Str::random(8)),
            'type' => 'bank', 'status' => 'active', 'currency_code' => $currency, 'accepted_methods' => ['bank_transfer', 'cheque']])->save();

        return $account;
    }

    /** @return array<string, mixed> */
    protected function manualData(string $amount, array $overrides = []): array
    {
        return array_replace([
            'store_id' => null, 'category' => 'supplier', 'label' => 'Dette fournisseur', 'supplier_id' => $this->supplier->id,
            'beneficiary_name' => null, 'reference' => null, 'due_date' => '2027-01-15', 'planned_amount' => $amount, 'currency_code' => 'MAD',
            'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null,
        ], $overrides);
    }

    protected function manual(string $amount, array $overrides = []): FinanceObligation
    {
        return app(ManageFinanceObligationAction::class)->create($this->owner, $this->organization, $this->manualData($amount, $overrides));
    }

    /**
     * @param  list<array{0: FinanceObligation, 1: string}>  $allocations
     * @return array<string, mixed>
     */
    protected function paymentData(string $amount, array $allocations = [], array $overrides = []): array
    {
        $currency = $overrides['currency_code'] ?? 'MAD';

        return array_replace([
            'store_id' => null, 'financial_account_id' => null, 'supplier_id' => $this->supplier->id, 'beneficiary_name' => 'Fournisseur',
            'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => $currency,
            'payment_date' => now()->toDateString(), 'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
            'allocations' => array_map(fn (array $row) => ['obligation_id' => $row[0]->id, 'amount' => $row[1]], $allocations),
        ], $overrides, ['financial_account_id' => $overrides['financial_account_id'] ?? $this->account($currency)->id]);
    }

    /** @param list<array{0: FinanceObligation, 1: string}> $allocations */
    protected function payment(string $amount, array $allocations = [], array $overrides = []): FinanceOutgoingPayment
    {
        return app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->organization,
            $this->paymentData($amount, $allocations, $overrides));
    }

    /** @param list<array{0: FinanceObligation, 1: string}> $allocations */
    protected function advance(string $amount, array $allocations = [], array $overrides = []): FinanceOutgoingPayment
    {
        return $this->payment($amount, $allocations, ['is_advance' => true] + $overrides);
    }

    /** @param list<array{0: FinanceObligation, 1: string}> $allocations */
    protected function allocateAdvance(FinanceOutgoingPayment $advance, array $allocations, ?string $effectiveDate = null): FinanceOutgoingPayment
    {
        return app(ManageSupplierAdvanceAction::class)->allocate($this->owner, $advance->fresh(),
            array_map(fn (array $row) => ['obligation_id' => $row[0]->id, 'amount' => $row[1]], $allocations), $effectiveDate);
    }

    protected function reversePayment(FinanceOutgoingPayment $payment): FinanceOutgoingPayment
    {
        return app(ReverseFinanceOutgoingPaymentAction::class)->execute($this->owner, $payment->fresh(), 'Erreur de saisie');
    }

    protected function available(FinanceOutgoingPayment $advance): ?string
    {
        return SupplierAdvanceBalance::available($this->organization->id)[$advance->id] ?? null;
    }
}
