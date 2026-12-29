<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Actions\Finance\ManageFinanceSupplierInstallmentPlanAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Models\FinanceObligation;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PaymentTestCase;

/** PUR-02 T09: RT-14 (P-11) and RT-15 (P-12). */
class FinanceObligationGuardsPur02Test extends PaymentTestCase
{
    public function test_amount_cannot_drop_below_paid_plus_committed_instruments(): void
    {
        [$owner, $organization, , $account] = $this->fixture();
        $obligation = $this->obligation($owner, $organization);
        $this->payment($owner, $organization, $account, $obligation, '20000.0000');
        $instruments = app(ManageFinancePaymentInstrumentAction::class);
        $instruments->create($owner, $obligation, $this->instrumentData($account, 'cheque', '30000.0000'));
        $presented = $instruments->create($owner, $obligation, $this->instrumentData($account, 'cheque', '10000.0000', 'EXT-002'));
        $instruments->present($owner, $presented);
        $action = app(ManageFinanceObligationAction::class);

        $this->assertRefused(fn () => $action->update($owner, $obligation, $this->obligationData(['planned_amount' => '59999.9999'])), 'planned_amount');
        $this->assertSame('100000.0000', (string) $obligation->fresh()->planned_amount);

        $updated = $action->update($owner, $obligation, $this->obligationData(['planned_amount' => '60000.0000']));
        $this->assertSame('60000.0000', (string) $updated->fresh()->planned_amount);
    }

    public function test_cancel_is_refused_while_an_instrument_is_committed_and_allowed_after_its_cancellation(): void
    {
        [$owner, $organization, , $account] = $this->fixture();
        $obligation = $this->obligation($owner, $organization);
        $instruments = app(ManageFinancePaymentInstrumentAction::class);
        $cheque = $instruments->create($owner, $obligation, $this->instrumentData($account, 'cheque', '40000.0000'));
        $action = app(ManageFinanceObligationAction::class);

        $this->assertRefused(fn () => $action->cancel($owner, $obligation, 'Doublon'), 'obligation');
        $instruments->present($owner, $cheque);
        $this->assertRefused(fn () => $action->cancel($owner, $obligation, 'Doublon'), 'obligation');
        $this->assertNull($obligation->fresh()->cancelled_at);

        $instruments->cancel($owner, $cheque->fresh(), 'Chèque annulé');
        $action->cancel($owner, $obligation, 'Doublon');
        $this->assertNotNull($obligation->fresh()->cancelled_at);
    }

    public function test_plan_linked_obligation_changes_only_through_the_plan(): void
    {
        [$owner, $organization, $store, $account, $supplier] = $this->fixture();
        $plans = app(ManageFinanceSupplierInstallmentPlanAction::class);
        $plan = $plans->create($owner, $organization, $this->planData($supplier, $store, $account, ['60000.0000', '60000.0000']));
        $obligation = $plan->obligations->first();
        $action = app(ManageFinanceObligationAction::class);

        $this->assertRefused(fn () => $action->update($owner, $obligation, $this->obligationData(['planned_amount' => '50000.0000'])), 'obligation');
        $this->assertRefused(fn () => $action->cancel($owner, $obligation, 'Doublon'), 'obligation');
        $this->assertSame('60000.0000', (string) $obligation->fresh()->planned_amount);
        $this->assertNull($obligation->fresh()->cancelled_at);

        $updated = $plans->update($owner, $plan, $this->planData($supplier, $store, $account, ['50000.0000', '70000.0000']));
        $this->assertSame(['50000.0000', '70000.0000'], $updated->obligations->pluck('planned_amount')->all());
    }

    private function assertRefused(Closure $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('Expected a validation refusal.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    /** @return array{User, Organization, Store, FinancialAccount, Supplier} */
    private function fixture(): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $this->activate($owner, $organization, $store);
        $account = $this->createFinancialAccount($organization, ['type' => 'bank', 'code' => 'BANK-'.Str::random(5), 'accepted_methods' => ['bank_transfer', 'cheque']]);
        $supplier = new Supplier;
        $supplier->organization_id = $organization->id;
        $supplier->name = 'Fournisseur '.Str::random(4);
        $supplier->active = true;
        $supplier->save();

        return [$owner, $organization, $store, $account, $supplier];
    }

    private function obligation(User $owner, Organization $organization): FinanceObligation
    {
        return app(ManageFinanceObligationAction::class)->create($owner, $organization, $this->obligationData());
    }

    /** @return array<string, mixed> */
    private function obligationData(array $overrides = []): array
    {
        return array_replace(['store_id' => null, 'category' => 'supplier', 'label' => 'Dette fournisseur', 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur', 'reference' => null, 'due_date' => '2026-10-20', 'planned_amount' => '100000.0000', 'currency_code' => 'MAD', 'planned_payment_method' => 'cheque', 'preferred_financial_account_id' => null, 'notes' => null], $overrides);
    }

    private function payment(User $owner, Organization $organization, FinancialAccount $account, FinanceObligation $obligation, string $amount): void
    {
        app(RecordFinanceOutgoingPaymentAction::class)->execute($owner, $organization, ['store_id' => null, 'financial_account_id' => $account->id, 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur', 'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => 'MAD', 'payment_date' => '2026-10-10', 'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(), 'allocations' => [['obligation_id' => $obligation->id, 'amount' => $amount]]]);
    }

    /** @return array<string, mixed> */
    private function instrumentData(FinancialAccount $account, string $type, string $amount, string $reference = 'EXT-001'): array
    {
        return ['type' => $type, 'external_reference' => $reference, 'amount' => $amount, 'issue_date' => '2026-10-01', 'maturity_date' => '2026-10-20', 'financial_account_id' => $account->id, 'notes' => null];
    }

    /**
     * @param  array{string, string}  $amounts
     * @return array<string, mixed>
     */
    private function planData(Supplier $supplier, Store $store, FinancialAccount $account, array $amounts): array
    {
        return ['supplier_id' => $supplier->id, 'sales_order_procurement_id' => null, 'store_id' => $store->id, 'label' => 'Facture fournisseur', 'reference' => 'INV-2026-77', 'agreed_total' => '120000.0000', 'currency_code' => 'MAD', 'planned_payment_method' => 'cheque', 'preferred_financial_account_id' => $account->id, 'notes' => null, 'installments' => [['due_date' => '2026-10-20', 'amount' => $amounts[0]], ['due_date' => '2026-11-20', 'amount' => $amounts[1]]]];
    }
}
