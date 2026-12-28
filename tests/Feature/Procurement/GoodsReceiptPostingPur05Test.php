<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryReservationStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\GoodsReceipt;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\ProcurementReceipt;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-05 T02 (RT-05-01, RT-05-04, RT-05-07): one supplier delivery = one numbered goods receipt, posted atomically. */
class GoodsReceiptPostingPur05Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private ProductVariant $cable;

    private ProductVariant $stand;

    private ProductVariant $micro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $product = fn (string $name, string $sku) => $this->createProduct($this->organization, $name, $sku, ['default_sale_price' => '500.0000', 'tax_rate_id' => $tax->id])->variants->firstOrFail();
        $this->cable = $product('Câble HP', 'CAB-HP');
        $this->stand = $product('Pied de micro', 'PDM-01');
        $this->micro = $product('Micro', 'MIC-01');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();
    }

    public function test_a_multi_line_delivery_posts_one_numbered_receipt_with_accepted_quarantine_and_rejected_quantities(): void
    {
        $po = $this->threeLineOrder();
        [$a, $b, $c] = [$this->lineOf($po, $this->cable), $this->lineOf($po, $this->stand), $this->lineOf($po, $this->micro)];

        $response = $this->postReceipt($po, [
            ['purchase_order_line_id' => $a->id, 'accepted_quantity' => '3', 'expected_received_quantity' => '0'],
            ['purchase_order_line_id' => $b->id, 'accepted_quantity' => '1', 'quarantine_quantity' => '2'],
            ['purchase_order_line_id' => $c->id, 'rejected_quantity' => '1', 'rejection_reason' => 'Emballage écrasé'],
        ], ['received_on' => '2026-12-25', 'supplier_delivery_reference' => 'BL-MIFA-12']);

        $receipt = GoodsReceipt::query()->sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('procurement.goods-receipts.show', $receipt->id));
        $this->assertSame(GoodsReceiptStatus::Posted, $receipt->status);
        $this->assertSame('BR-000001', $receipt->receipt_number);
        $this->assertDatabaseCount('goods_receipt_lines', 3);

        $this->assertSame('3.0000', $this->onHand($this->cable));
        $this->assertSame('1.0000', $this->onHand($this->stand), 'Quarantine stays outside on_hand.');
        $this->assertSame('0.0000', $this->onHand($this->micro));
        $this->assertSame('3.0000', (string) $a->refresh()->received_quantity);
        $this->assertSame('3.0000', (string) $b->refresh()->received_quantity);
        $this->assertSame('0.0000', InventoryQuantity::normalize((string) $c->refresh()->received_quantity));
        $this->assertSame('2.0000', InventoryQuantity::normalize($c->openQuantity()));
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->refresh()->status);

        $grnLines = DB::table('goods_receipt_lines')->where('goods_receipt_id', $receipt->id)->pluck('id', 'purchase_order_line_id');
        $condition = DB::table('inventory_condition_movements')->where('organization_id', $this->organization->id)->sole();
        $this->assertSame('quarantine', $condition->condition);
        $this->assertSame('received', $condition->kind);
        $this->assertSame('2.0000', InventoryQuantity::normalize((string) $condition->quantity));
        $this->assertSame((int) $grnLines[$b->id], (int) $condition->goods_receipt_line_id);
        $this->assertNull($condition->customer_return_line_id);
        $this->assertNull($condition->inventory_movement_id);

        $this->assertDatabaseCount('procurement_receipts', 2);
        foreach ([$a, $b] as $line) {
            $lineReceipt = ProcurementReceipt::query()->where('purchase_order_line_id', $line->id)->sole();
            $this->assertSame((int) $grnLines[$line->id], (int) $lineReceipt->goods_receipt_line_id);
            $occurredAt = DB::table('inventory_movements')->where('id', $lineReceipt->inventory_movement_id)->value('occurred_at');
            $this->assertSame('2026-12-25', substr((string) $occurredAt, 0, 10));
        }
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'goods_receipt.posted')->count());
    }

    public function test_one_line_over_its_open_quantity_posts_nothing_at_all(): void
    {
        $po = $this->threeLineOrder();

        $this->postReceipt($po, [
            ['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id, 'accepted_quantity' => '2'],
            ['purchase_order_line_id' => $this->lineOf($po, $this->stand)->id, 'accepted_quantity' => '2', 'quarantine_quantity' => '2'],
        ])->assertSessionHasErrors('lines.1.accepted_quantity');

        $this->assertNothingPosted();
        $this->assertDatabaseCount('goods_receipt_sequences', 0);
        $this->assertSame(PurchaseOrderStatus::Ordered, $po->refresh()->status);
    }

    public function test_invalid_line_sets_are_refused(): void
    {
        $po = $this->threeLineOrder();
        $other = $this->threeLineOrder();
        $lineId = $this->lineOf($po, $this->cable)->id;

        foreach ([
            [[['purchase_order_line_id' => $lineId, 'rejected_quantity' => '1']], 'lines.0.rejection_reason'],
            [[['purchase_order_line_id' => $lineId, 'accepted_quantity' => '0']], 'lines'],
            [[['purchase_order_line_id' => $lineId, 'accepted_quantity' => '1'], ['purchase_order_line_id' => $lineId, 'accepted_quantity' => '1']], 'lines.1.purchase_order_line_id'],
            [[['purchase_order_line_id' => $this->lineOf($other, $this->cable)->id, 'accepted_quantity' => '1']], 'lines.0.purchase_order_line_id'],
        ] as [$lines, $key]) {
            $this->postReceipt($po, $lines)->assertSessionHasErrors($key);
        }

        $this->assertNothingPosted();
    }

    public function test_a_receipt_prepared_on_stale_figures_is_refused(): void
    {
        $po = $this->threeLineOrder();
        $lineId = $this->lineOf($po, $this->cable)->id;
        $this->postReceipt($po, [['purchase_order_line_id' => $lineId, 'accepted_quantity' => '1']])->assertSessionHasNoErrors();

        $this->postReceipt($po, [['purchase_order_line_id' => $lineId, 'accepted_quantity' => '1', 'expected_received_quantity' => '0']])
            ->assertSessionHasErrors('lines.0.accepted_quantity');

        $this->assertDatabaseCount('goods_receipts', 1);
        $this->assertSame('1.0000', $this->onHand($this->cable));
    }

    public function test_a_retried_submit_with_the_same_operation_id_posts_one_receipt(): void
    {
        $po = $this->threeLineOrder();
        $lines = [['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id, 'accepted_quantity' => '1', 'expected_received_quantity' => '0']];
        $data = ['client_operation_id' => '0d8f6a3e-7d55-4f0e-9a1f-2b7a4c9e1d11'];

        $this->postReceipt($po, $lines, $data)->assertSessionHasNoErrors();
        $receipt = GoodsReceipt::query()->sole();
        $this->postReceipt($po, $lines, $data)->assertSessionHasNoErrors()->assertRedirect(route('procurement.goods-receipts.show', $receipt->id));

        $this->assertDatabaseCount('goods_receipts', 1);
        $this->assertDatabaseCount('procurement_receipts', 1);
        $this->assertSame('1.0000', $this->onHand($this->cable));
    }

    /** CONCURRENCY-FIX-01: different operation ids are different receipts (the idempotency lookup no longer locks). */
    public function test_distinct_operation_ids_post_distinct_receipts(): void
    {
        $po = $this->threeLineOrder();
        $lines = [['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id, 'accepted_quantity' => '1']];

        $this->postReceipt($po, $lines, ['client_operation_id' => '6b1d7c2e-0f3a-4c55-9e21-7a8b9c0d1e21'])->assertSessionHasNoErrors();
        $this->postReceipt($po, $lines, ['client_operation_id' => '6b1d7c2e-0f3a-4c55-9e21-7a8b9c0d1e22'])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('goods_receipts', 2);
        $this->assertDatabaseCount('procurement_receipts', 2);
        $this->assertSame('2.0000', $this->onHand($this->cable));
        $this->assertSame(2, GoodsReceipt::query()->where('status', 'posted')->distinct()->count('receipt_number'));
    }

    /** CONCURRENCY-FIX-01: an operation id is scoped to its purchase order; reusing it elsewhere posts nothing. */
    public function test_an_operation_id_already_used_for_another_order_is_refused_without_effect(): void
    {
        $first = $this->threeLineOrder();
        $second = $this->threeLineOrder();
        $data = ['client_operation_id' => '6b1d7c2e-0f3a-4c55-9e21-7a8b9c0d1e23'];
        $this->postReceipt($first, [['purchase_order_line_id' => $this->lineOf($first, $this->cable)->id, 'accepted_quantity' => '1']], $data)
            ->assertSessionHasNoErrors();

        $this->postReceipt($second, [['purchase_order_line_id' => $this->lineOf($second, $this->stand)->id, 'accepted_quantity' => '1']], $data)
            ->assertSessionHasErrors('client_operation_id');

        $this->assertDatabaseCount('goods_receipts', 1);
        $this->assertDatabaseCount('procurement_receipts', 1);
        $this->assertSame('0.0000', $this->onHand($this->stand));
    }

    public function test_an_accepted_sales_order_line_is_reserved_for_the_order(): void
    {
        [$po, $requirement] = $this->salesPurchaseOrder();
        $line = $po->lines->sole();

        $this->postReceipt($po, [['purchase_order_line_id' => $line->id, 'accepted_quantity' => '2']])->assertSessionHasNoErrors();

        $this->assertSame('2.0000', $this->onHand($this->micro));
        $reserved = DB::table('inventory_balances')->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $this->micro->id)->value('reserved');
        $this->assertSame('2.0000', InventoryQuantity::normalize((string) $reserved));
        $lineReceipt = ProcurementReceipt::query()->sole();
        $this->assertSame(DB::table('goods_receipt_lines')->value('id'), $lineReceipt->goods_receipt_line_id);
        $reservation = InventoryReservation::query()->findOrFail($lineReceipt->inventory_reservation_id);
        $this->assertSame(InventoryReservationStatus::Active, $reservation->status);
        $this->assertSame(SalesOrderProcurement::class, $reservation->reference_type);
        $this->assertSame($requirement->id, $reservation->reference_id);
        $this->assertSame(SupplierProcurementStatus::Received, $requirement->fresh()->status);
        $this->assertSame(PurchaseOrderStatus::Received, $po->refresh()->status);
    }

    public function test_a_sales_order_line_cannot_be_put_in_quarantine(): void
    {
        [$po] = $this->salesPurchaseOrder();

        $this->postReceipt($po, [['purchase_order_line_id' => $po->lines->sole()->id, 'quarantine_quantity' => '1']])
            ->assertSessionHasErrors('lines.0.quarantine_quantity');

        $this->assertNothingPosted();
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_posting_requires_the_receive_permission(): void
    {
        $po = $this->threeLineOrder();
        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['procurement.view', 'procurement.manage'], roleName: 'Acheteur');
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);

        $this->actingAs($clerk)->post(route('procurement.purchase-orders.goods-receipts.store', $po), [
            'warehouse_id' => $this->warehouse->id,
            'lines' => [['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id, 'accepted_quantity' => '1']],
        ])->assertForbidden();

        $this->assertNothingPosted();
    }

    public function test_posting_requires_membership_of_the_purchase_order_store(): void
    {
        $po = $this->threeLineOrder();
        $outsider = User::factory()->create();
        $this->addOrganizationMember($this->organization, $outsider, ['procurement.view', 'procurement.receive'], roleName: 'Magasinier');
        $this->activate($outsider, $this->organization, $this->store);

        try {
            app(PostGoodsReceiptAction::class)->execute($outsider, $po, $this->warehouse, [
                'lines' => [['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id, 'accepted_quantity' => '1']],
            ]);
            $this->fail('A user outside the store posted a receipt.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertNothingPosted();
    }

    public function test_goods_receipts_do_not_exist_in_test_mode(): void
    {
        $po = $this->threeLineOrder();
        $lineId = $this->lineOf($po, $this->cable)->id;
        $this->actingAs($this->owner);
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();

        $this->post(route('procurement.purchase-orders.goods-receipts.store', $po->id), [
            'warehouse_id' => $this->warehouse->id, 'lines' => [['purchase_order_line_id' => $lineId, 'accepted_quantity' => '1']],
        ])->assertForbidden();

        $this->get(route('procurement.goods-receipts.show', 1))
            ->assertRedirect('/test-mode');
    }

    public function test_the_show_page_lists_the_receipt_lines(): void
    {
        $po = $this->threeLineOrder();
        $this->postReceipt($po, [
            ['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id, 'accepted_quantity' => '3'],
            ['purchase_order_line_id' => $this->lineOf($po, $this->micro)->id, 'rejected_quantity' => '1', 'rejection_reason' => 'Cassé'],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get(route('procurement.goods-receipts.show', GoodsReceipt::query()->sole()->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Procurement/GoodsReceipts/Show', false)
                ->where('receipt.receipt_number', 'BR-000001')
                ->where('receipt.status', 'posted')
                ->has('receipt.lines', 2)
                ->where('receipt.lines.0.accepted_quantity', '3.0000')
                ->where('receipt.lines.1.rejected_quantity', '1.0000')
                ->where('receipt.lines.1.rejection_reason', 'Cassé'));
    }

    public function test_the_per_line_receipt_still_works_without_a_goods_receipt(): void
    {
        $po = $this->threeLineOrder();

        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.lines.receive', [$po, $this->lineOf($po, $this->cable)->id]), [
            'quantity' => '2', 'warehouse_id' => $this->warehouse->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('2.0000', $this->onHand($this->cable));
        $this->assertNull(ProcurementReceipt::query()->sole()->goods_receipt_line_id);
        $this->assertDatabaseCount('goods_receipts', 0);
    }

    /** Stock order: 3 cables, 3 stands, 2 microphones. */
    private function threeLineOrder(): PurchaseOrder
    {
        $line = fn (ProductVariant $variant, string $quantity) => ['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => '10', 'tax_rate' => '0'];
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id,
            'lines' => [$line($this->cable, '3'), $line($this->stand, '3'), $line($this->micro, '2')],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    /** @return array{PurchaseOrder, SalesOrderProcurement} */
    private function salesPurchaseOrder(): array
    {
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store);
        $orderLine = $this->addCatalogLine($this->owner, $order, $this->micro, $this->warehouse, ['quantity' => '2']);
        $requirement = app(CreateProcurementAction::class)->execute($this->owner, $order, $orderLine, $this->supplier, ['quantity' => '2']);
        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $order->fresh(), $this->supplier);

        return [$po->fresh()->load('lines'), $requirement];
    }

    private function lineOf(PurchaseOrder $po, ProductVariant $variant): PurchaseOrderLine
    {
        return $po->lines->firstWhere('product_variant_id', $variant->id);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $data
     */
    private function postReceipt(PurchaseOrder $po, array $lines, array $data = []): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('procurement.purchase-orders.goods-receipts.store', $po),
            $data + ['warehouse_id' => $this->warehouse->id, 'lines' => $lines]);
    }

    private function onHand(ProductVariant $variant): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $variant->id)->value('on_hand') ?? '0'));
    }

    private function assertNothingPosted(): void
    {
        foreach (['goods_receipts', 'goods_receipt_lines', 'procurement_receipts', 'inventory_movements', 'inventory_condition_movements'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        foreach ([$this->cable, $this->stand, $this->micro] as $variant) {
            $this->assertSame('0.0000', $this->onHand($variant));
        }
    }
}
