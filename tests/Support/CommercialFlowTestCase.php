<?php

namespace Tests\Support;

use App\Actions\Documents\CreateFullDeliveryNoteFromSalesOrderAction;
use App\Actions\Documents\IssueDeliveryNoteAction;
use App\Actions\Fulfillment\HandFulfillmentToCarrierAction;
use App\Actions\Fulfillment\MarkFulfillmentDeliveredAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\Fulfillment;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CP-03..CP-06 shared fixture: a professional customer ordering 10 units at 1 000 MAD (no tax), partial deliveries and
 * documents enabled through the commercial policies (never by bypassing them).
 */
abstract class CommercialFlowTestCase extends DocumentTestCase
{
    protected User $owner;

    protected Organization $organization;

    protected Store $store;

    protected Warehouse $warehouse;

    protected ProductVariant $variant;

    protected Customer $customer;

    protected OrganizationContact $carrier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-29 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->variant = $this->createProduct($this->organization, 'Enceinte Atlas', 'ATL-10', ['default_sale_price' => '1000.0000'])->variants->first();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->openStock($this->owner, $this->organization, $this->warehouse, $this->variant, '30.0000');
        $this->customer = $this->createCustomer($this->organization, 'Atlas Events SARL', ['type' => 'company', 'company_name' => 'Atlas Events SARL',
            'tax_identifier' => 'ICE-001', 'billing_address' => '12 Bd Zerktouni, Casablanca', 'email' => 'compta@atlas.test', 'phone' => '0522000000']);
        $contact = new OrganizationContact;
        $contact->forceFill(['organization_id' => $this->organization->id, 'full_name' => 'Amana', 'company_name' => 'Amana', 'contact_type' => OrganizationContact::TYPE_TRANSPORT, 'active' => true])->save();
        $this->carrier = $contact;
    }

    protected function enablePartialDeliveries(bool $allowed = true): void
    {
        DB::table('customer_financial_terms')->updateOrInsert(
            ['organization_id' => $this->organization->id, 'customer_id' => $this->customer->id],
            ['partial_delivery_notes' => $allowed, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    protected function order(string $quantity = '10', ?Customer $customer = null): SalesOrder
    {
        $this->activate($this->owner, $this->organization, $this->store);
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store, $customer ?? $this->customer, ['sale_date' => '2026-10-29']);
        $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => $quantity]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh();
    }

    /** Physical hand-over of $quantity units (the only operation that consumes stock), then delivered. */
    protected function ship(SalesOrder $order, string $quantity): Fulfillment
    {
        $line = $order->lines()->first();
        $fulfillment = app(HandFulfillmentToCarrierAction::class)->execute($this->owner, $order->fresh(), [
            'carrier_contact_id' => $this->carrier->id, 'handed_at' => '2026-10-29 09:00:00', 'items' => [$line->id => $quantity],
        ]);

        return app(MarkFulfillmentDeliveredAction::class)->execute($this->owner, $order->fresh(), $fulfillment);
    }

    protected function deliveryNote(SalesOrder $order, ?string $quantity = null): DeliveryNote
    {
        $line = $order->lines()->first();
        $note = app(CreateFullDeliveryNoteFromSalesOrderAction::class)->execute($this->owner, $order->fresh(),
            $quantity === null ? ['delivery_date' => '2026-10-29'] : ['delivery_date' => '2026-10-29', 'lines' => [$line->id => $quantity]]);

        return app(IssueDeliveryNoteAction::class)->execute($this->owner, $note)->fresh(['lines']);
    }

    protected function onHand(): string
    {
        return (string) InventoryBalance::query()->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $this->variant->id)->sole()->on_hand;
    }
}
