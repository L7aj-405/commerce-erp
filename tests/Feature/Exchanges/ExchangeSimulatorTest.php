<?php

namespace Tests\Feature\Exchanges;

use App\Actions\Exchanges\CreateCustomerExchangeAction;
use App\Actions\Exchanges\ReceiveCustomerExchangeReturnAction;
use App\Models\CustomerExchange;
use App\Models\CustomerReturn;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PosTestCase;

/** FC-03.3: live exchange simulation, exchange register and the unified order summary. */
class ExchangeSimulatorTest extends PosTestCase
{
    public function test_dearer_exchange_projects_a_price_difference_and_an_open_balance(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');

        $data = $this->simulate($owner, $order, $lineId, $new)->json('data');

        $this->assertSame('100.0000', $data['returned_total']);
        $this->assertSame('120.0000', $data['replacement_total']);
        $this->assertSame('20.0000', $data['difference']);
        $this->assertSame('220.0000', $data['projected_net_commercial']);
        $this->assertSame('20.0000', $data['projected_outstanding']);
        $this->assertSame('0.0000', $data['projected_refund_obligation']);
        $this->assertSame('200.0000', $data['position']['net_commercial']);
        $this->assertSame('0.0000', $data['position']['outstanding']);
    }

    public function test_cheaper_exchange_projects_a_refund_obligation_and_no_debt(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('60.0000');

        $data = $this->simulate($owner, $order, $lineId, $new)->json('data');

        $this->assertSame('-40.0000', $data['difference']);
        $this->assertSame('160.0000', $data['projected_net_commercial']);
        $this->assertSame('0.0000', $data['projected_outstanding']);
        $this->assertSame('40.0000', $data['projected_refund_obligation']);
    }

    public function test_equal_exchange_changes_nothing(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('100.0000');

        $data = $this->simulate($owner, $order, $lineId, $new)->json('data');

        $this->assertSame('0.0000', $data['difference']);
        $this->assertSame('200.0000', $data['projected_net_commercial']);
        $this->assertSame('0.0000', $data['projected_outstanding']);
        $this->assertSame('0.0000', $data['projected_refund_obligation']);
    }

    public function test_simulation_creates_no_return_exchange_payment_or_stock_movement(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $before = [CustomerReturn::count(), CustomerExchange::count(), Payment::count(), InventoryMovement::count()];

        $this->simulate($owner, $order, $lineId, $new)->assertOk();

        $this->assertSame($before, [CustomerReturn::count(), CustomerExchange::count(), Payment::count(), InventoryMovement::count()]);
    }

    public function test_simulation_rejects_a_quantity_above_what_can_still_be_returned(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');

        $this->actingAs($owner)->postJson(route('sales.orders.exchanges.simulate', $order), [
            'returned_items' => [['sales_order_line_id' => $lineId, 'quantity' => '3.0000']],
            'replacement_items' => [['product_variant_id' => $new->id, 'quantity' => '1.0000']],
        ])->assertStatus(422);
    }

    public function test_confirmation_is_refused_when_the_expected_difference_is_stale(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $payload = [
            'client_operation_id' => (string) Str::uuid(), 'reason' => 'Échange', 'disposition' => 'restock',
            'returned_items' => [['sales_order_line_id' => $lineId, 'quantity' => '1.0000']],
            'replacement_items' => [['product_variant_id' => $new->id, 'quantity' => '1.0000']],
        ];

        $this->actingAs($owner)->post(route('sales.orders.exchanges.store', $order), [...$payload, 'expected_difference' => '5.0000'])->assertSessionHasErrors('expected_difference');
        $this->assertSame(0, CustomerExchange::count());

        $this->actingAs($owner)->post(route('sales.orders.exchanges.store', $order), [...$payload, 'expected_difference' => '20.0000'])->assertSessionHasNoErrors();
        $this->assertSame(1, CustomerExchange::count());
    }

    public function test_users_without_payment_access_cannot_simulate_and_get_no_figures_on_create(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $clerk = User::factory()->create();
        $this->addOrganizationMember($order->organization, $clerk, ['sales_orders.view', 'sales_exchanges.view', 'sales_exchanges.create', 'sales_returns.create']);
        $this->addStoreMember($order->store, $clerk);
        $this->activate($clerk, $order->organization, $order->store);

        $this->simulate($clerk, $order, $lineId, $new)->assertForbidden();
        $this->actingAs($clerk)->get(route('sales.orders.exchanges.create', $order))->assertInertia(fn (Assert $page) => $page
            ->where('position', null)->where('simulateUrl', null));
    }

    public function test_register_lists_filters_and_paginates_exchanges_of_the_active_store(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $exchange = $this->makeExchange($owner, $order, $lineId, $new);

        $this->actingAs($owner)->get(route('sales.exchanges.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Sales/Exchanges/Index')->where('seesAmounts', true)->has('exchanges.data', 1)
            ->where('exchanges.data.0.exchange_number', $exchange->exchange_number)
            ->where('exchanges.data.0.difference_amount', '20.0000')
            ->where('exchanges.data.0.order.order_number', $order->order_number)
            ->where('exchanges.data.0.returned_items.0.quantity', '1.0000')
            ->where('exchanges.data.0.replacement_items.0.quantity', '1.0000'));

        $this->actingAs($owner)->get(route('sales.exchanges.index', ['search' => $order->order_number]))->assertInertia(fn (Assert $page) => $page->has('exchanges.data', 1));
        $this->actingAs($owner)->get(route('sales.exchanges.index', ['search' => 'NOPE-0000']))->assertInertia(fn (Assert $page) => $page->has('exchanges.data', 0));
        $this->actingAs($owner)->get(route('sales.exchanges.index', ['status' => 'completed']))->assertInertia(fn (Assert $page) => $page->has('exchanges.data', 0));
        $this->actingAs($owner)->get(route('sales.exchanges.index', ['status' => $exchange->status]))->assertInertia(fn (Assert $page) => $page->has('exchanges.data', 1));
        $this->actingAs($owner)->get(route('sales.exchanges.index', ['from' => now()->addDay()->toDateString()]))->assertInertia(fn (Assert $page) => $page->has('exchanges.data', 0));
        $this->actingAs($owner)->get(route('sales.exchanges.index', ['status' => 'bogus']))->assertSessionHasErrors('status');
    }

    public function test_register_hides_amounts_without_payment_access_and_requires_the_view_permission(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $this->makeExchange($owner, $order, $lineId, $new);

        $viewer = User::factory()->create();
        $this->addOrganizationMember($order->organization, $viewer, ['sales_exchanges.view']);
        $this->addStoreMember($order->store, $viewer);
        $this->activate($viewer, $order->organization, $order->store);
        $this->actingAs($viewer)->get(route('sales.exchanges.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('seesAmounts', false)->has('exchanges.data', 1)->missing('exchanges.data.0.difference_amount')->missing('exchanges.data.0.remaining_settlement'));

        $nobody = User::factory()->create();
        $this->addOrganizationMember($order->organization, $nobody, ['sales_orders.view']);
        $this->addStoreMember($order->store, $nobody);
        $this->activate($nobody, $order->organization, $order->store);
        $this->actingAs($nobody)->get(route('sales.exchanges.index'))->assertForbidden();
    }

    public function test_register_never_leaks_exchanges_of_another_organization(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $this->makeExchange($owner, $order, $lineId, $new);

        $other = User::factory()->create();
        $otherOrganization = $this->createOrganization($other);
        $otherStore = $this->createStore($otherOrganization, $other);
        $this->activate($other, $otherOrganization, $otherStore);

        $this->actingAs($other)->get(route('sales.exchanges.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('exchanges.data', 0));
    }

    public function test_order_summary_is_one_consistent_ledger_after_an_exchange(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $exchange = $this->makeExchange($owner, $order, $lineId, $new);
        app(ReceiveCustomerExchangeReturnAction::class)->execute($owner, $exchange);

        $this->actingAs($owner)->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('financialRecap.gross', '200.0000')
            ->where('financialRecap.returns', '100.0000')
            ->where('financialRecap.net_commercial', '100.0000')
            ->where('financialRecap.collected', '200.0000'));
    }

    public function test_order_history_lists_real_exchange_and_return_events_per_permission(): void
    {
        [$owner, $order, $lineId, $new] = $this->scenario('120.0000');
        $exchange = $this->makeExchange($owner, $order, $lineId, $new);
        app(ReceiveCustomerExchangeReturnAction::class)->execute($owner, $exchange);

        $events = array_column($this->actingAs($owner)->getJson("/timeline/sales_order/{$order->id}?per_page=50")->assertOk()->json('entries'), 'event');
        $this->assertContains('sales_exchange.created', $events);
        $this->assertContains('sales_exchange.return_received', $events);
        $this->assertContains('sales_return.created', $events);
        $this->assertSame(array_unique($events), array_values(array_unique($events)));

        $viewer = User::factory()->create();
        $this->addOrganizationMember($order->organization, $viewer, ['sales_orders.view']);
        $this->addStoreMember($order->store, $viewer);
        $this->activate($viewer, $order->organization, $order->store);
        $hidden = array_column($this->actingAs($viewer)->getJson("/timeline/sales_order/{$order->id}?per_page=50")->assertOk()->json('entries'), 'event');
        $this->assertNotContains('sales_exchange.created', $hidden);
        $this->assertNotContains('sales_return.created', $hidden);
    }

    private function simulate(User $user, SalesOrder $order, int $lineId, ProductVariant $new)
    {
        return $this->actingAs($user)->postJson(route('sales.orders.exchanges.simulate', $order), [
            'returned_items' => [['sales_order_line_id' => $lineId, 'quantity' => '1.0000']],
            'replacement_items' => [['product_variant_id' => $new->id, 'quantity' => '1.0000']],
        ]);
    }

    private function makeExchange(User $owner, SalesOrder $order, int $lineId, ProductVariant $new): CustomerExchange
    {
        return app(CreateCustomerExchangeAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(),
            [['sales_order_line_id' => $lineId, 'quantity' => '1.0000']], [['product_variant_id' => $new->id, 'quantity' => '1.0000']], 'Échange', 'restock');
    }

    /** @return array{User,SalesOrder,int,ProductVariant} a fully paid POS sale of 2 × 100 MAD and a replacement variant priced $price */
    private function scenario(string $price): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $settings = $organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $organization->settings = $settings;
        $organization->save();
        $variant = $this->createProduct($organization, 'Sim Product', 'SIM-1', ['default_sale_price' => '100.0000'])->variants->first();
        $new = $this->createProduct($organization, 'Sim Replacement', 'SIM-NEW', ['default_sale_price' => $price])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '2.0000');
        $this->openStock($owner, $organization, $warehouse, $new, '5.0000');
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant, ['quantity' => '2.0000'])]))->assertRedirect();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->where('store_id', $store->id)->sole();

        return [$owner, $order, (int) $order->lines()->first()->id, $new];
    }
}
