<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Models\FinanceObligation;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PaymentTestCase;

/** PUR-02 T19 (P-24 / P-25): an account only pays by the methods it accepts; cheques and traites go through instruments. */
class FinancePaymentMethodPur02Test extends PaymentTestCase
{
    private User $owner;

    private Organization $organization;

    private FinancialAccount $bank;

    private FinancialAccount $cash;

    private FinanceObligation $obligation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $store = $this->createStore($this->organization, $this->owner);
        $this->activate($this->owner, $this->organization, $store);
        $this->bank = $this->createFinancialAccount($this->organization, ['type' => 'bank', 'code' => 'BANK', 'accepted_methods' => ['bank_transfer', 'cheque']]);
        $this->cash = $this->createFinancialAccount($this->organization, ['type' => 'cash', 'code' => 'CASH-2', 'accepted_methods' => ['cash']]);
        $this->obligation = app(ManageFinanceObligationAction::class)->create($this->owner, $this->organization, [
            'store_id' => null, 'category' => 'rent', 'label' => 'Loyer', 'supplier_id' => null, 'beneficiary_name' => 'Bailleur', 'reference' => null,
            'due_date' => '2026-10-25', 'planned_amount' => '1000.0000', 'currency_code' => 'MAD', 'planned_payment_method' => null,
            'preferred_financial_account_id' => null, 'notes' => null,
        ]);
        $this->actingAs($this->owner)->postJson(route('security.confirm.password'), ['password' => 'password'])->assertOk();
    }

    public function test_payment_by_a_method_the_account_does_not_accept_is_refused(): void
    {
        $this->pay($this->cash, 'bank_transfer')->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        $this->pay($this->bank, 'cash')->assertStatus(422)->assertJsonValidationErrors('financial_account_id');

        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    public function test_instrument_on_an_account_that_does_not_accept_its_method_is_refused(): void
    {
        $chequeOnly = $this->createFinancialAccount($this->organization, ['type' => 'cheque_clearing', 'code' => 'CHQ']);

        foreach ([[$this->cash, 'cheque'], [$this->cash, 'traite'], [$chequeOnly, 'traite']] as [$account, $type]) {
            $this->postJson(route('finance.monthly-situation.instruments.store', $this->obligation), $this->instrumentData($account, $type))
                ->assertStatus(422)->assertJsonValidationErrors('financial_account_id');
        }

        $this->assertDatabaseCount('finance_payment_instruments', 0);
    }

    public function test_direct_cheque_or_traite_payment_is_refused_over_http_and_in_the_action(): void
    {
        foreach (['cheque', 'traite'] as $method) {
            $this->pay($this->bank, $method)->assertStatus(422)->assertJsonValidationErrors('payment_method');

            // A forged instrument id does not turn a direct payment into a clearing.
            foreach ([[], ['instrument_id' => 1]] as $extra) {
                try {
                    app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->organization, $this->paymentData($this->bank, $method) + $extra);
                    $this->fail("A direct {$method} payment must be refused.");
                } catch (ValidationException $e) {
                    $this->assertArrayHasKey('payment_method', $e->errors());
                }
            }
        }

        $this->assertDatabaseCount('finance_outgoing_payments', 0);
    }

    public function test_clearing_a_cheque_or_a_traite_still_records_the_payment(): void
    {
        $instruments = app(ManageFinancePaymentInstrumentAction::class);

        foreach (['cheque', 'traite'] as $type) {
            $instrument = $instruments->create($this->owner, $this->obligation, $this->instrumentData($this->bank, $type));
            $instruments->clear($this->owner, $instrument);

            $payment = $instrument->fresh()->outgoingPayment;
            $this->assertSame($type, $payment->payment_method->value);
            $this->assertSame('100.0000', (string) $payment->amount);
        }

        $this->assertDatabaseCount('finance_outgoing_payments', 2);
    }

    public function test_accepted_method_passes(): void
    {
        $this->pay($this->cash, 'cash')->assertRedirect();
        $this->pay($this->bank, 'bank_transfer')->assertRedirect();

        $this->assertDatabaseCount('finance_outgoing_payments', 2);
    }

    public function test_monthly_situation_exposes_the_accepted_methods_of_each_account(): void
    {
        $this->get(route('finance.monthly-situation.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('financialAccounts', function ($accounts): bool {
                $byCode = collect($accounts)->keyBy('code');

                return $byCode['BANK']['accepted_methods'] === ['bank_transfer', 'cheque']
                    && $byCode['CASH-2']['accepted_methods'] === ['cash'];
            }));
    }

    private function pay(FinancialAccount $account, string $method)
    {
        return $this->postJson(route('finance.monthly-situation.payments.store'), $this->paymentData($account, $method));
    }

    /** @return array<string, mixed> */
    private function paymentData(FinancialAccount $account, string $method): array
    {
        return [
            'store_id' => null, 'financial_account_id' => $account->id, 'supplier_id' => null, 'beneficiary_name' => 'Bailleur',
            'payment_method' => $method, 'amount' => '100.0000', 'currency_code' => 'MAD', 'payment_date' => '2026-10-20',
            'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['obligation_id' => $this->obligation->id, 'amount' => '100.0000']],
        ];
    }

    /** @return array<string, mixed> */
    private function instrumentData(FinancialAccount $account, string $type): array
    {
        return [
            'type' => $type, 'external_reference' => "EXT-{$type}", 'amount' => '100.0000', 'issue_date' => '2026-10-01',
            'maturity_date' => '2026-10-20', 'financial_account_id' => $account->id, 'notes' => null,
        ];
    }
}
