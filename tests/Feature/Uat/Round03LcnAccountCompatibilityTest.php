<?php

namespace Tests\Feature\Uat;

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
 * UAT-FIX-03 FIX-07: an effet (LCN) settles as a bank transfer, a cheque as a cheque. The destination account must accept that
 * method when the instrument is recorded (its account cannot be changed afterwards), with the same rule clearance applies.
 */
class Round03LcnAccountCompatibilityTest extends PaymentTestCase
{
    private const INCOMPATIBLE = 'Le compte financier sélectionné n’est pas compatible avec ce mode de paiement.';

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

    public function test_an_lcn_cannot_be_recorded_on_an_account_that_refuses_bank_transfers(): void
    {
        $cash = $this->createFinancialAccount($this->org, ['type' => 'cash', 'code' => 'CSH', 'accepted_methods' => ['cash']]);
        $chequeOnly = $this->createFinancialAccount($this->org, ['type' => 'cheque_clearing', 'code' => 'CHQ', 'accepted_methods' => ['cheque']]);

        foreach ([$cash, $chequeOnly] as $account) {
            $this->record('effet', $account)->assertSessionHasErrors(['financial_account_id' => self::INCOMPATIBLE]);
        }

        $this->assertSame(0, DB::table('customer_payment_instruments')->where('organization_id', $this->org->id)->count());
    }

    public function test_a_cheque_needs_an_account_that_accepts_cheques(): void
    {
        $transferOnly = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['bank_transfer']]);

        $this->record('cheque', $transferOnly)->assertSessionHasErrors(['financial_account_id' => self::INCOMPATIBLE]);
        $this->assertSame(0, DB::table('customer_payment_instruments')->where('organization_id', $this->org->id)->count());
    }

    public function test_an_lcn_on_a_transfer_account_is_recorded_and_cleared_as_one_bank_transfer(): void
    {
        $bank = $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['bank_transfer']]);

        $this->record('effet', $bank)->assertSessionHasNoErrors();
        $id = (int) DB::table('customer_payment_instruments')->where('organization_id', $this->org->id)->value('id');
        foreach (['submitted', 'cleared'] as $to) {
            $this->post("/finance/clients/instruments/{$id}/etat", ['to' => $to, 'date' => now()->toDateString()])->assertSessionHasNoErrors();
        }

        $payment = Payment::query()->where('organization_id', $this->org->id)->sole();
        $this->assertSame(['bank_transfer', (int) $bank->id], [$payment->method->value, (int) $payment->financial_account_id]);
    }

    public function test_the_register_exposes_the_rule_the_form_filters_with(): void
    {
        $this->createFinancialAccount($this->org, ['type' => 'bank', 'accepted_methods' => ['bank_transfer']]);

        $this->get(route('finance.clients.instruments'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('instrumentMethods.effet', 'bank_transfer')->where('instrumentMethods.cheque', 'cheque')
            ->where('accounts.0.accepted_methods', ['bank_transfer']));
    }

    public function test_another_organizations_account_is_never_usable(): void
    {
        $foreign = $this->createOrganization(User::factory()->create(), 'Autre organisation');
        $account = $this->createFinancialAccount($foreign, ['type' => 'bank', 'accepted_methods' => ['bank_transfer']]);
        $this->activate($this->owner, $this->org, $this->store);

        $this->record('effet', $account)->assertNotFound();
        $this->assertSame(0, DB::table('customer_payment_instruments')->count());
    }

    private function record(string $type, FinancialAccount $account)
    {
        return $this->from('/finance/clients/instruments')->post(route('finance.clients.instruments.store'), [
            'idempotency_key' => (string) Str::uuid(), 'customer_id' => $this->customer->id, 'type' => $type, 'instrument_number' => 'R3-'.Str::random(6),
            'issuing_bank' => 'BMCE', 'amount' => '50.0000', 'received_date' => now()->toDateString(), 'financial_account_id' => $account->id,
        ]);
    }
}
