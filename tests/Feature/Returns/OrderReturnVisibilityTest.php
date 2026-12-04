<?php

namespace Tests\Feature\Returns;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Exchanges\CreateCustomerExchangeAction;
use App\Actions\Exchanges\ReceiveCustomerExchangeReturnAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Actions\Returns\CancelCustomerReturnAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\CustomerReturn;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PosTestCase;

/** FC-03.3: the Sales Order page identifies returned lines, keeps delivery history intact and gates money figures. */
class OrderReturnVisibilityTest extends PosTestCase
{
    public function test_order_without_returns_stays_clean(): void
    {
        [$owner, $order, $lineId] = $this->sale('2.0000');

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$lineId.status", 'none')
            ->where("lineReturns.$lineId.returned", '0.0000')
            ->where("lineReturns.$lineId.retained", '2.0000')
            ->where("lineReturns.$lineId.returns", [])
            ->where('financialRecap', null));
    }

    public function test_pending_return_is_shown_but_does_not_reduce_the_retained_quantity(): void
    {
        [$owner, $order, $lineId] = $this->sale('2.0000');
        $return = $this->makeReturn($owner, $order, $lineId, '1');

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$lineId.status", 'awaiting_reception')
            ->where("lineReturns.$lineId.returned", '0.0000')
            ->where("lineReturns.$lineId.pending_return", '1.0000')
            ->where("lineReturns.$lineId.retained", '2.0000')
            ->where("lineReturns.$lineId.returns.0.number", $return->return_number)
            ->where('fulfillment.lines.0.return_status', 'awaiting_reception')
            ->where('fulfillment.lines.0.retained', '2.0000'));
    }

    public function test_partial_received_return_splits_delivered_returned_and_retained(): void
    {
        [$owner, $order, $lineId] = $this->sale('3.0000');
        $this->receive($owner, $this->makeReturn($owner, $order, $lineId, '1'));

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$lineId.status", 'partial')
            ->where("lineReturns.$lineId.ordered", '3.0000')
            ->where("lineReturns.$lineId.delivered", '3.0000')
            ->where("lineReturns.$lineId.returned", '1.0000')
            ->where("lineReturns.$lineId.retained", '2.0000')
            // The historical shipment quantity is untouched; the split is per line, not per shipment.
            ->where('fulfillment.lines.0.delivered', '3.0000')
            ->where('fulfillment.lines.0.returned', '1.0000')
            ->where('fulfillment.lines.0.retained', '2.0000')
            ->where('order.lines.0.quantity', '3.0000'));
    }

    public function test_full_line_return(): void
    {
        [$owner, $order, $lineId] = $this->sale('2.0000');
        $this->receive($owner, $this->makeReturn($owner, $order, $lineId, '2'));

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$lineId.status", 'full')
            ->where("lineReturns.$lineId.returned", '2.0000')
            ->where("lineReturns.$lineId.retained", '0.0000')
            ->where('fulfillment.lines.0.return_status', 'full'));
    }

    public function test_multiple_received_returns_accumulate_on_the_same_line_and_cancelled_ones_are_ignored(): void
    {
        [$owner, $order, $lineId] = $this->sale('4.0000');
        $this->receive($owner, $this->makeReturn($owner, $order, $lineId, '1'));
        $this->receive($owner, $this->makeReturn($owner, $order, $lineId, '1'));
        $cancelled = $this->makeReturn($owner, $order, $lineId, '1');
        app(CancelCustomerReturnAction::class)->execute($owner, $cancelled, 'Erreur');

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$lineId.status", 'partial')
            ->where("lineReturns.$lineId.returned", '2.0000')
            ->where("lineReturns.$lineId.retained", '2.0000')
            ->has("lineReturns.$lineId.returns", 2));
    }

    public function test_exchange_return_is_attributed_to_its_original_line_with_the_exchange_reference(): void
    {
        [$owner, $order, $lineId, $warehouse] = $this->sale('2.0000');
        app(IssueInvoiceAction::class)->execute($owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order));
        $new = $this->createProduct($order->organization, 'Replacement', 'VIS-NEW', ['default_sale_price' => '120.0000'])->variants->first();
        $this->openStock($owner, $order->organization, $warehouse, $new, '2.0000');
        $exchange = app(CreateCustomerExchangeAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(),
            [['sales_order_line_id' => $lineId, 'quantity' => '1.0000']], [['product_variant_id' => $new->id, 'quantity' => '1.0000']], 'Échange', 'restock');
        app(ReceiveCustomerExchangeReturnAction::class)->execute($owner, $exchange);

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.$lineId.status", 'partial')
            ->where("lineReturns.$lineId.returned", '1.0000')
            ->where("lineReturns.$lineId.returns.0.exchange_number", $exchange->fresh()->exchange_number));
    }

    public function test_pos_complement_line_is_tracked_independently_of_the_original_line(): void
    {
        [$owner, $order, $lineId, $warehouse] = $this->sale('2.0000');
        $variant = $this->createProduct($order->organization, 'Complement', 'VIS-ADD', ['default_sale_price' => '75.0000'])->variants->first();
        $this->openStock($owner, $order->organization, $warehouse, $variant, '2.0000');
        app(AddItemsToCompletedPosOrderAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(), [['product_variant_id' => $variant->id, 'quantity' => '1.0000']]);
        $addendumLine = $order->fresh()->lines()->whereNotNull('sales_order_addendum_id')->sole();
        $this->receive($owner, $this->makeReturn($owner, $order, $addendumLine->id, '1'));

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where("lineReturns.{$addendumLine->id}.status", 'full')
            ->where("lineReturns.{$addendumLine->id}.retained", '0.0000')
            ->where("lineReturns.$lineId.status", 'none')
            ->where('financialRecap.additions', '75.0000')
            ->where('financialRecap.initial', '200.0000'));
    }

    public function test_pending_financial_treatment_is_distinct_from_issued_credit_notes_and_refunds(): void
    {
        [$owner, $order, $lineId] = $this->sale('2.0000');
        $return = $this->receive($owner, $this->makeReturn($owner, $order, $lineId, '1'));
        CustomerReturn::query()->whereKey($return->id)->update(['financial_status' => 'pending']);

        $this->show($owner, $order)->assertInertia(fn (Assert $page) => $page
            ->where('financialRecap.returns', '100.0000')
            ->where('financialRecap.net_commercial', '100.0000')
            ->where('financialRecap.pending_treatment', '100.0000')
            ->where('financialRecap.credit_notes_issued', '0.0000')
            ->where('financialRecap.refunded', '0.0000')
            ->where('financialRecap.collected', '200.0000')
            ->where('financialRecap.refund_obligation', '100.0000')
            ->where('financialRecap.outstanding_receivable', '0.0000'));
    }

    public function test_viewers_without_payment_access_receive_no_money_figures_but_keep_quantities(): void
    {
        [$owner, $order, $lineId] = $this->sale('2.0000');
        $this->receive($owner, $this->makeReturn($owner, $order, $lineId, '1'));

        $warehouseUser = User::factory()->create();
        $this->addOrganizationMember($order->organization, $warehouseUser, ['sales_orders.view', 'fulfillment.view']);
        $this->addStoreMember($order->store, $warehouseUser);
        $this->activate($warehouseUser, $order->organization, $order->store);

        $response = $this->actingAs($warehouseUser)->get(route('sales.orders.show', $order))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('financialRecap', null)
            ->where("lineReturns.$lineId.retained", '1.0000')
            ->missing("lineReturns.$lineId.returned_value")
            ->missing("lineReturns.$lineId.returns.0.value"));
    }

    private function show(User $user, SalesOrder $order)
    {
        return $this->actingAs($user)->get(route('sales.orders.show', $order))->assertOk();
    }

    private function makeReturn(User $owner, SalesOrder $order, int $lineId, string $quantity): CustomerReturn
    {
        return app(CreateCustomerReturnAction::class)->execute($owner, $order->fresh(), [['sales_order_line_id' => $lineId, 'quantity' => $quantity]], 'Retour client', 'restock', (string) Str::uuid());
    }

    private function receive(User $owner, CustomerReturn $return): CustomerReturn
    {
        return app(ReceiveCustomerReturnAction::class)->execute($owner, $return);
    }

    /** @return array{User,SalesOrder,int,Warehouse} a fully paid, fulfilled POS sale of one 100 MAD line */
    private function sale(string $quantity): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $settings = $organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $organization->settings = $settings;
        $organization->save();
        $variant = $this->createProduct($organization, 'Visibility Product', 'VIS-1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, $quantity);
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant, ['quantity' => $quantity])]))->assertRedirect();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->where('store_id', $store->id)->sole();

        return [$owner, $order, (int) $order->lines()->first()->id, $warehouse];
    }
}
