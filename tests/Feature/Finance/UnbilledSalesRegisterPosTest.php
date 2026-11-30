<?php

namespace Tests\Feature\Finance;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use Illuminate\Support\Str;
use Tests\Support\PosTestCase;

/** FC-03.2: POS sales and complements in the unbilled sales register, through the real checkout. */
class UnbilledSalesRegisterPosTest extends PosTestCase
{
    /** @return array<string, mixed>|null */
    private function row(SalesOrder $order): ?array
    {
        [$filters] = UnbilledOrderFilters::fromInput(FinancePeriod::fromMonth('2026-11'), null, ['u_category' => 'all', 'u_period' => 'all']);

        return app(FinanceUnbilledOrderRegister::class)->selection($order->organization->fresh(), $filters)['rows']
            ->firstWhere('order_number', $order->order_number);
    }

    public function test_a_paid_counter_sale_is_a_finalized_unbilled_sale_and_a_complement_follows_the_invoice_rule(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Article comptoir', 'POS-UB-1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '5.0000');
        // An anonymous counter sale: no registered customer.
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant, ['quantity' => '2.0000'])]))->assertRedirect();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->sole();

        $row = $this->row($order);
        $this->assertSame(['pos', 'direct', 'paid', 'finalized', 'none'],
            [$row['source'], $row['delivery_status'], $row['payment_status'], $row['category'], $row['invoice_status']]);
        $this->assertNull($row['customer_id']);
        $this->assertNotNull($row['finalized_on']);
        $this->assertSame(0, $row['age_days']);

        // A handed-over complement adds an unpaid amount: money owed takes precedence, delivery stays complete.
        app(AddItemsToCompletedPosOrderAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(), [['product_variant_id' => $variant->id, 'quantity' => '1.0000']]);
        $row = $this->row($order);
        $this->assertSame(['direct', 'partial', 'to_collect', '300.0000', '100.0000'],
            [$row['delivery_status'], $row['payment_status'], $row['category'], $row['net'], $row['outstanding']]);
        $this->assertNull($row['settlement_date']);
    }

    public function test_an_order_invoiced_before_a_complement_returns_for_the_complement_only(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Article comptoir', 'POS-UB-2', ['default_sale_price' => '100.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '5.0000');
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant)]))->assertRedirect();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->sole();
        app(IssueInvoiceAction::class)->execute($owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh()));
        $this->assertNull($this->row($order));

        app(AddItemsToCompletedPosOrderAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(), [['product_variant_id' => $variant->id, 'quantity' => '1.0000']]);

        // FC-03.3-R2 / R05: only what the issued invoice does not cover is listed.
        $row = $this->row($order);
        $this->assertSame(['complement', '100.0000', '100.0000'], [$row['invoice_status'], $row['net'], $row['outstanding']]);
    }
}
