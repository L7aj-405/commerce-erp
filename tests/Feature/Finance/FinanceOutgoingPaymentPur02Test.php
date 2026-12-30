<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Finance\ReverseFinanceOutgoingPaymentAction;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PaymentTestCase;

/** PUR-02 T08: RT-12 (P-10) and RT-13 (P-13). */
class FinanceOutgoingPaymentPur02Test extends PaymentTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Store $otherStore;

    private FinancialAccount $account;

    private Supplier $supplier;

    private Supplier $otherSupplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-15 10:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner, 'Casa');
        $this->otherStore = $this->createStore($this->organization, $this->owner, 'Rabat');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->account = $this->createFinancialAccount($this->organization, ['type' => 'bank', 'code' => 'BANK-T08', 'accepted_methods' => ['bank_transfer', 'cheque']]);
        $this->supplier = $this->supplier('Fournisseur A');
        $this->otherSupplier = $this->supplier('Fournisseur B');
    }

    public function test_payment_naming_another_supplier_than_the_obligation_is_refused(): void
    {
        $obligation = $this->obligation(['supplier_id' => $this->supplier->id]);

        $this->assertRefused(fn () => $this->pay([$obligation], ['supplier_id' => $this->otherSupplier->id]), 'supplier_id');
        $this->assertNothingPosted();
    }

    public function test_supplier_and_store_are_derived_from_the_obligations_and_the_request_can_be_replayed(): void
    {
        $first = $this->obligation(['supplier_id' => $this->supplier->id, 'store_id' => $this->store->id]);
        $second = $this->obligation(['supplier_id' => $this->supplier->id, 'store_id' => $this->store->id]);
        $unattached = $this->obligation();
        $key = (string) Str::uuid();

        $payment = $this->pay([$first, $second, $unattached], ['idempotency_key' => $key]);
        $this->assertSame($this->supplier->id, (int) $payment->supplier_id);
        $this->assertSame($this->store->id, (int) $payment->store_id);

        $replay = $this->pay([$first, $second, $unattached], ['idempotency_key' => $key]);
        $this->assertSame($payment->id, $replay->id);
        $this->assertDatabaseCount('finance_outgoing_payments', 1);

        $this->assertRefused(fn () => $this->pay([$first, $second, $unattached], ['idempotency_key' => $key, 'supplier_id' => $this->otherSupplier->id]), 'idempotency_key');
    }

    public function test_obligations_of_different_suppliers_cannot_share_one_payment(): void
    {
        $first = $this->obligation(['supplier_id' => $this->supplier->id]);
        $second = $this->obligation(['supplier_id' => $this->otherSupplier->id]);

        $this->assertRefused(fn () => $this->pay([$first, $second]), 'supplier_id');
        $this->assertRefused(fn () => $this->pay([$first, $second], ['supplier_id' => $this->supplier->id]), 'supplier_id');
        $this->assertNothingPosted();
    }

    public function test_store_mismatch_and_mixed_stores_are_refused(): void
    {
        $casa = $this->obligation(['store_id' => $this->store->id]);
        $rabat = $this->obligation(['store_id' => $this->otherStore->id]);

        $this->assertRefused(fn () => $this->pay([$casa], ['store_id' => $this->otherStore->id]), 'store_id');
        $this->assertRefused(fn () => $this->pay([$casa, $rabat]), 'store_id');
        $this->assertNothingPosted();
    }

    public function test_obligation_without_supplier_or_store_keeps_the_requested_values(): void
    {
        $payment = $this->pay([$this->obligation()], ['supplier_id' => $this->supplier->id, 'store_id' => $this->store->id]);

        $this->assertSame($this->supplier->id, (int) $payment->supplier_id);
        $this->assertSame($this->store->id, (int) $payment->store_id);
    }

    public function test_future_payment_date_is_refused_and_the_business_today_is_accepted(): void
    {
        // 23:30 UTC on 15 November is already 16 November in a business timezone ahead of UTC. REGRESSION-FIX-01: the
        // zone was Africa/Casablanca, whose offset on that date depends on the installed tz database (2026.x puts it at
        // UTC+0); Asia/Tokyo has had no daylight-saving rule since 1951, so the business day is the 16th everywhere.
        $this->organization->settings = [...($this->organization->settings ?? []), 'timezone' => 'Asia/Tokyo'];
        $this->organization->save();
        $this->organization = $this->organization->fresh();
        $this->travelTo(Carbon::parse('2026-11-15 23:30:00', 'UTC'));
        $this->assertSame('2026-11-16', Carbon::now('Asia/Tokyo')->toDateString());
        $obligation = $this->obligation();

        $this->assertRefused(fn () => $this->pay([$obligation], ['payment_date' => '2026-11-17']), 'payment_date');
        $this->assertNothingPosted();

        $payment = $this->pay([$obligation], ['payment_date' => '2026-11-16']);
        $this->assertSame('2026-11-16', $payment->payment_date->toDateString());
    }

    public function test_http_payment_dated_tomorrow_is_refused(): void
    {
        $this->withFreshAuthentication(level: 1);
        $obligation = $this->obligation();

        $this->actingAs($this->owner)
            ->postJson(route('finance.monthly-situation.payments.store'), $this->paymentData([$obligation], ['payment_date' => '2026-11-16']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_date');
        $this->assertNothingPosted();
    }

    public function test_reversal_takes_no_date_and_is_stamped_at_the_present_instant(): void
    {
        $payment = $this->pay([$this->obligation()], ['payment_date' => '2026-11-15']);

        $reversed = app(ReverseFinanceOutgoingPaymentAction::class)->execute($this->owner, $payment, 'Erreur de saisie');

        $this->assertTrue($reversed->reversed_at->equalTo(now()));
    }

    public function test_instrument_clearing_still_records_the_payment(): void
    {
        $obligation = $this->obligation(['supplier_id' => $this->supplier->id, 'store_id' => $this->store->id]);
        $instruments = app(ManageFinancePaymentInstrumentAction::class);
        $cheque = $instruments->create($this->owner, $obligation, [
            'type' => 'cheque', 'external_reference' => 'CHQ-T08', 'amount' => '100.0000', 'issue_date' => '2026-11-01',
            'maturity_date' => '2026-11-20', 'financial_account_id' => $this->account->id,
        ]);

        $cleared = $instruments->clear($this->owner, $cheque);

        $this->assertSame($this->supplier->id, (int) $cleared->outgoingPayment->supplier_id);
        $this->assertSame($this->store->id, (int) $cleared->outgoingPayment->store_id);
        $this->assertSame('2026-11-15', $cleared->outgoingPayment->payment_date->toDateString());
    }

    private function supplier(string $name): Supplier
    {
        $supplier = new Supplier;
        $supplier->organization_id = $this->organization->id;
        $supplier->name = $name;
        $supplier->active = true;
        $supplier->save();

        return $supplier;
    }

    private function obligation(array $overrides = []): FinanceObligation
    {
        return app(ManageFinanceObligationAction::class)->create($this->owner, $this->organization, array_replace([
            'store_id' => null, 'category' => 'supplier', 'label' => 'Dette fournisseur', 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur',
            'reference' => null, 'due_date' => '2026-11-20', 'planned_amount' => '100.0000', 'currency_code' => 'MAD',
            'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null,
        ], $overrides));
    }

    /**
     * @param  list<FinanceObligation>  $obligations  each allocated 10.0000
     * @return array<string, mixed>
     */
    private function paymentData(array $obligations, array $overrides = []): array
    {
        return array_replace([
            'store_id' => null, 'financial_account_id' => $this->account->id, 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur',
            'payment_method' => 'bank_transfer', 'amount' => count($obligations) * 10 .'.0000', 'currency_code' => 'MAD',
            'payment_date' => '2026-11-15', 'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
            'allocations' => array_map(fn (FinanceObligation $obligation) => ['obligation_id' => $obligation->id, 'amount' => '10.0000'], $obligations),
        ], $overrides);
    }

    /** @param list<FinanceObligation> $obligations */
    private function pay(array $obligations, array $overrides = []): FinanceOutgoingPayment
    {
        return app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->organization, $this->paymentData($obligations, $overrides));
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

    private function assertNothingPosted(): void
    {
        $this->assertDatabaseCount('finance_outgoing_payments', 0);
        $this->assertDatabaseCount('finance_outgoing_payment_allocations', 0);
    }
}
