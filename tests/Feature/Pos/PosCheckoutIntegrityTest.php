<?php

namespace Tests\Feature\Pos;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PosTestCase;

/**
 * POS checkout integrity: a Payment only ever carries the method the cashier chose, and the
 * "Client comptoir" sale is a draft without a customer, which stays optional.
 */
class PosCheckoutIntegrityTest extends PosTestCase
{
    private const SELECT_METHOD = 'Veuillez sélectionner une modalité de paiement.';

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function unusableMethods(): array
    {
        return [
            'missing' => [[], ['method']],
            'null' => [['method' => null], []],
            'empty' => [['method' => ''], []],
            'unknown' => [['method' => 'bitcoin'], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $removed
     */
    #[DataProvider('unusableMethods')]
    public function test_a_payment_without_a_valid_method_is_rejected_without_any_mutation(array $overrides, array $removed): void
    {
        [$owner, $organization, , $warehouse, $variant, $cash, $draft] = $this->draftContext();
        $payment = array_diff_key($this->posPayment($cash, '100.0000', $overrides), array_flip($removed));
        $movements = InventoryMovement::query()->count();

        $this->actingAs($owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$payment]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payments.0.method' => self::SELECT_METHOD]);

        $this->assertDraftUntouched($draft, $organization, $warehouse, $variant, $movements);
    }

    public function test_a_split_row_without_a_method_rejects_the_whole_checkout(): void
    {
        [$owner, $organization, , $warehouse, $variant, $cash, $draft] = $this->draftContext();
        $incomplete = $this->posPayment($cash, '60.0000', ['method' => '']);
        $movements = InventoryMovement::query()->count();

        $this->actingAs($owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [
            $this->posPayment($cash, '40.0000'),
            $incomplete,
        ]))->assertUnprocessable()->assertJsonValidationErrors('payments.1.method');

        $this->assertDraftUntouched($draft, $organization, $warehouse, $variant, $movements);
    }

    public function test_a_payment_without_an_account_or_amount_is_rejected(): void
    {
        [$owner, $organization, , $warehouse, $variant, $cash, $draft] = $this->draftContext();
        $movements = InventoryMovement::query()->count();

        foreach (['financial_account_id', 'amount'] as $field) {
            $payment = $this->posPayment($cash, '100.0000', [$field => null]);
            $this->actingAs($owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$payment]))
                ->assertUnprocessable()->assertJsonValidationErrors("payments.0.{$field}");
        }

        $this->assertDraftUntouched($draft, $organization, $warehouse, $variant, $movements);
    }

    public function test_an_inactive_account_rolls_the_checkout_back(): void
    {
        [$owner, $organization, , $warehouse, $variant, $cash, $draft] = $this->draftContext();
        $cash->status = 'inactive';
        $cash->save();
        $movements = InventoryMovement::query()->count();

        $this->actingAs($owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($cash, '100.0000')]))
            ->assertUnprocessable()->assertJsonValidationErrors('financial_account_id');

        $this->assertDraftUntouched($draft, $organization, $warehouse, $variant, $movements);
    }

    public function test_another_organizations_account_cannot_receive_a_pos_payment(): void
    {
        [$owner, $organization, , $warehouse, $variant, , $draft] = $this->draftContext();
        $stranger = User::factory()->create();
        $foreign = $this->createPosAccount($this->createOrganization($stranger), 'cash', 'FOREIGN', 'Foreign Cash');
        $movements = InventoryMovement::query()->count();

        $this->actingAs($owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($foreign, '100.0000')]))
            ->assertNotFound();

        $this->assertDraftUntouched($draft, $organization, $warehouse, $variant, $movements);
    }

    public function test_walk_in_checkout_needs_no_customer_record(): void
    {
        [$owner, , , , , $cash, $draft] = $this->draftContext();

        $this->actingAs($owner)->get(route('pos.index'))
            ->assertInertia(fn ($page) => $page->where('activeSale.customer', null));
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($cash, '100.0000')]))
            ->assertRedirect(route('pos.index'))->assertSessionHasNoErrors();

        $this->assertNull($draft->fresh()->customer_id);
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_attaching_a_customer_preserves_the_cart_and_checkout_choices(): void
    {
        [$owner, $organization, , $warehouse, , , $draft] = $this->draftContext();
        $this->actingAs($owner)->patchJson(route('pos.drafts.update', $draft), [
            'global_discount_type' => 'percentage', 'global_discount_value' => '10',
            'fulfillment_mode' => 'delivery', 'fulfillment_origin' => 'showroom',
            'shipping_fee' => '25', 'delivery_address' => 'Rue 1', 'delivery_phone' => '0600000000',
        ])->assertOk();
        $before = $this->actingAs($owner)->patchJson(route('pos.drafts.update', $draft), [])->assertOk()->json('active_sale');
        $customer = $this->createCustomer($organization, 'Amina');

        $after = $this->actingAs($owner)->patchJson(route('pos.drafts.update', $draft), ['customer_id' => (string) $customer->id])
            ->assertOk()->json('active_sale');

        $this->assertSame($customer->id, $after['customer']['id']);
        foreach (['id', 'warehouse', 'lines', 'checkout', 'summary'] as $key) {
            $this->assertSame($before[$key], $after[$key], $key);
        }
        $this->assertSame($warehouse->id, $after['warehouse']['id']);
    }

    public function test_a_refused_customer_attachment_leaves_the_draft_unchanged(): void
    {
        [$owner, , , , , , $draft] = $this->draftContext();
        $stranger = User::factory()->create();
        $foreign = $this->createCustomer($this->createOrganization($stranger), 'Foreign');

        $response = $this->actingAs($owner)->patchJson(route('pos.drafts.update', $draft), ['customer_id' => (string) $foreign->id]);

        $this->assertContains($response->status(), [403, 404, 422]);
        $this->assertNull($draft->fresh()->customer_id);
        $this->assertSame(1, $draft->lines()->count());
    }

    public function test_a_new_customer_is_created_once_then_attached_to_the_draft(): void
    {
        [$owner, , , , , , $draft] = $this->draftContext();

        $created = $this->actingAs($owner)->postJson(route('pos.customers.store'), [
            'type' => 'company', 'company_name' => 'Atlas SARL', 'phone' => '0611111111',
        ])->assertCreated()->json('data');
        // Retrying the attachment reuses the same record.
        foreach ([1, 2] as $attempt) {
            $this->actingAs($owner)->patchJson(route('pos.drafts.update', $draft), ['customer_id' => (string) $created['id']])->assertOk();
        }

        $this->assertSame($created['id'], $draft->fresh()->customer_id);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_customer_creation_without_the_permission_is_refused(): void
    {
        [$owner, $organization, $store] = $this->draftContext();
        $member = User::factory()->create();
        $this->addOrganizationMember($organization, $member, ['pos.access'], roleName: 'POS Without Customers');
        $this->addStoreMember($store, $member);
        $this->activate($member, $organization, $store);

        $this->actingAs($member)->postJson(route('pos.customers.store'), ['type' => 'individual', 'display_name' => 'Nope'])
            ->assertForbidden();

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_bank_transfer_stays_bank_transfer_from_the_payment_to_the_invoice(): void
    {
        [$owner, $organization, , , , $cash, $draft] = $this->draftContext();
        $bank = $this->createPosAccount($organization, 'bank', 'BANK', 'Main Bank');

        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [
            $this->posPayment($bank, '100.0000', ['method' => 'bank_transfer', 'cash_received' => null]),
        ]))->assertRedirect(route('pos.index'))->assertSessionHasNoErrors();

        $payment = Payment::query()->sole();
        $this->assertSame('bank_transfer', $payment->method->value);
        $this->assertSame($bank->id, $payment->financial_account_id);
        $this->assertSame('100.0000', $payment->amount);
        $this->assertSame(0, $cash->payments()->count());
        $order = $draft->fresh();
        $this->assertSame('paid', $order->payment_status->value);
        $this->assertSame('VIREMENT', app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order)->payment_method_summary);
    }

    public function test_a_deferred_sale_has_no_payment_method_on_its_invoice(): void
    {
        [$owner, , , , , , $draft] = $this->draftContext();

        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, []))
            ->assertRedirect(route('pos.index'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('payments', 0);
        $order = $draft->fresh();
        $this->assertSame('unpaid', $order->payment_status->value);
        $this->assertNull(app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order)->payment_method_summary);
    }

    private function assertDraftUntouched(SalesOrder $draft, Organization $organization, Warehouse $warehouse, ProductVariant $variant, int $movements): void
    {
        $fresh = $draft->fresh();
        $this->assertSame('draft', $fresh->status->value);
        $this->assertNull($fresh->client_operation_id);
        $this->assertSame(1, $fresh->lines()->count());
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_allocations', 0);
        $this->assertSame(0, InventoryReservation::query()->count());
        $this->assertSame($movements, InventoryMovement::query()->count());
        $this->assertSame('10.0000', $this->balance($organization, $warehouse, $variant)->on_hand);
        $this->assertSame('0.0000', $this->balance($organization, $warehouse, $variant)->reserved);
    }

    /** @return array{User, Organization, Store, Warehouse, ProductVariant, FinancialAccount, SalesOrder} */
    private function draftContext(): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Integrity Product', 'INTEGRITY', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant);
        $cash = $this->createPosAccount($organization, 'cash', 'CASH', 'Main Cash');
        $draft = $this->createPosDraft($owner, $organization, $store, $warehouse);
        $this->actingAs($owner)->postJson(route('pos.drafts.lines.store', $draft), $this->posCatalogLine($variant, [
            'warehouse_id' => $warehouse->getKey(), 'quantity' => '1',
        ]))->assertOk();

        return [$owner, $organization, $store, $warehouse, $variant, $cash, $draft->fresh()];
    }
}
