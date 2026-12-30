<?php

namespace Tests\Feature\Uat;

use App\Actions\Finance\Customers\ManageCustomerInstrumentAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PaymentTestCase;

/**
 * UAT-FIX-02 FIX-03 (T19 investigation note): clicking "Encaissé" on an LCN "Remis en banque" changed nothing and showed nothing.
 * The transition submitted -> cleared is allowed; clearance posts the payment through RecordCustomerSettlementAction, which refuses an
 * account that does not accept the instrument's method (an effet/LCN settles as bank_transfer). That refusal came back as a session
 * error the Instruments page never rendered. These tests pin the HTTP contract the page now displays, and that an instrument not
 * cleared is never settled cash.
 */
class UatInstrumentClearanceFeedbackTest extends PaymentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->customer = $this->createCustomer($this->org, 'Atlas');
        $this->actingAs($this->owner);
    }

    public function test_clearing_an_lcn_on_an_account_that_refuses_bank_transfer_is_reported_and_changes_nothing(): void
    {
        // Receipt now refuses an incompatible account (UAT-FIX-03 FIX-07), so the account stops accepting transfers afterwards.
        $chequeOnly = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['bank_transfer', 'cheque']]);
        $id = $this->receiveLcn($chequeOnly);
        $chequeOnly->accepted_methods = ['cheque'];
        $chequeOnly->save();
        $this->etat($id, 'submitted')->assertSessionHasNoErrors();

        $this->etat($id, 'cleared')->assertRedirect('/finance/clients/instruments')
            ->assertSessionHasErrors(['financial_account_id' => 'Le compte financier sélectionné n’est pas compatible avec ce mode de paiement.']);

        $this->assertSame('submitted', DB::table('customer_payment_instruments')->where('id', $id)->value('state'), 'still "Remis en banque"');
        $this->assertNull(DB::table('customer_payment_instruments')->where('id', $id)->value('cleared_payment_id'));
        $this->assertSame(['received', 'submitted'], DB::table('customer_instrument_events')->where('instrument_id', $id)->orderBy('id')->pluck('to_state')->all(), 'no clearance event');
        $this->assertSame(0, Payment::query()->where('organization_id', $this->org->id)->count(), 'no cash recorded');
    }

    public function test_a_deposited_lcn_is_not_cash_until_cleared_then_posts_exactly_one_payment(): void
    {
        $bank = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['bank_transfer', 'cheque']]);
        $id = $this->receiveLcn($bank);
        $this->etat($id, 'in_portfolio')->assertSessionHasNoErrors();
        $this->etat($id, 'submitted')->assertSessionHasNoErrors();
        $this->assertSame(0, Payment::query()->where('organization_id', $this->org->id)->count(), 'in portfolio / deposited is not settled cash');

        $this->etat($id, 'cleared')->assertSessionHasNoErrors()->assertSessionHas('success', 'État de l’instrument mis à jour.');
        $this->etat($id, 'cleared')->assertSessionHasNoErrors(); // replay: no second payment

        $payment = Payment::query()->where('organization_id', $this->org->id)->sole();
        $this->assertSame('50.0000', (string) $payment->amount);
        $this->assertSame('bank_transfer', $payment->method->value);
        $this->assertSame((int) $bank->id, (int) $payment->financial_account_id);
        $this->assertSame('cleared', DB::table('customer_payment_instruments')->where('id', $id)->value('state'));
        $this->assertSame((int) $payment->id, (int) DB::table('customer_payment_instruments')->where('id', $id)->value('cleared_payment_id'));
    }

    private function receiveLcn(FinancialAccount $account): int
    {
        return app(ManageCustomerInstrumentAction::class)->receive($this->owner, $this->customer, [
            'type' => 'effet', 'instrument_number' => 'QA-LCN-'.Str::random(5), 'issuing_bank' => 'BMCE', 'amount' => '50.0000',
            'received_date' => now()->toDateString(), 'financial_account_id' => $account->id, 'maturity_date' => now()->addDays(5)->toDateString(),
        ], (string) Str::uuid());
    }

    private function etat(int $id, string $to)
    {
        return $this->from('/finance/clients/instruments')->post("/finance/clients/instruments/{$id}/etat", ['to' => $to, 'date' => now()->toDateString(), 'note' => null]);
    }
}
