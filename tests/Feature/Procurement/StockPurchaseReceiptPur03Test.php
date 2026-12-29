<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderLineDemandType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-03 T04 (P-02, D-B1): receipt of stock / new-product lines — free stock, no reservation, no sales order. */
class StockPurchaseReceiptPur03Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->variant = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();
    }

    public function test_a_stock_receipt_raises_on_hand_without_reserving_and_completes_the_order(): void
    {
        $po = $this->orderedPurchaseOrder('stock', '5');
        $line = $po->lines->sole();

        $receipt = $this->receive($po, $line->id, ['quantity' => '2', 'expected_received_quantity' => '0']);

        $this->assertNull($receipt->sales_order_procurement_id);
        $this->assertNull($receipt->inventory_reservation_id);
        $this->assertSame(PurchaseOrderLineDemandType::Stock, $receipt->demand_type);
        $this->assertSame('2.0000', (string) $this->onHand());
        $this->assertSame(0, DB::table('inventory_reservations')->where('organization_id', $this->organization->id)->count());
        $movement = DB::table('inventory_movements')->where('id', $receipt->inventory_movement_id)->first();
        $this->assertSame(InventoryMovementType::SupplierReceipt->value, $movement->movement_type);
        $this->assertSame(PurchaseOrder::class, $movement->reference_type);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->refresh()->status);

        $this->receive($po, $line->id); // the rest by default
        $this->assertSame('5.0000', (string) $this->onHand());
        $this->assertSame(PurchaseOrderStatus::Received, $po->refresh()->status);
        $this->assertSame('5.0000', (string) $line->refresh()->received_quantity);
    }

    public function test_over_receipt_stale_figures_and_future_dates_are_refused(): void
    {
        $po = $this->orderedPurchaseOrder('stock', '3');
        $lineId = $po->lines->sole()->id;

        foreach ([
            [['quantity' => '3.0001'], 'quantity'],
            [['quantity' => '1', 'expected_received_quantity' => '1'], 'quantity'],
            [['quantity' => '1', 'received_on' => '2026-12-28'], 'received_on'],
        ] as [$data, $key]) {
            try {
                $this->receive($po, $lineId, $data);
                $this->fail("{$key} accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }
        $this->assertSame('0.0000', (string) $this->onHand());
    }

    public function test_a_retried_submit_with_the_same_operation_id_receives_once(): void
    {
        $po = $this->orderedPurchaseOrder('stock', '3');
        $lineId = $po->lines->sole()->id;
        $operation = '0d8f6a3e-7d55-4f0e-9a1f-2b7a4c9e1d11';

        $first = $this->receive($po, $lineId, ['quantity' => '1', 'client_operation_id' => $operation]);
        $second = $this->receive($po, $lineId, ['quantity' => '1', 'client_operation_id' => $operation]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('1.0000', (string) $this->onHand());
    }

    public function test_a_new_product_line_is_received_only_once_the_article_is_validated(): void
    {
        $this->variant->forceFill(['status' => 'inactive'])->save();
        $po = $this->orderedPurchaseOrder('new_product', '2');
        $lineId = $po->lines->sole()->id;

        try {
            $this->receive($po, $lineId);
            $this->fail('inactive article received');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('purchase_order_line_id', $e->errors());
        }

        $this->variant->forceFill(['status' => 'active'])->save();
        $this->receive($po, $lineId);
        $this->assertSame('2.0000', (string) $this->onHand());
    }

    public function test_a_draft_or_pending_order_is_not_received(): void
    {
        $po = $this->draft('stock', '2');

        $this->expectException(ValidationException::class);
        $this->receive($po, $po->lines->sole()->id);
    }

    public function test_receipt_requires_the_receive_permission(): void
    {
        $po = $this->orderedPurchaseOrder('stock', '2');
        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['procurement.view', 'procurement.manage'], roleName: 'Acheteur');
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);

        $this->expectException(HttpException::class);
        app(ReceivePurchaseOrderStockLineAction::class)->execute($clerk, $po, $po->lines->sole()->id, $this->warehouse, []);
    }

    public function test_the_existing_receive_route_handles_stock_lines(): void
    {
        $po = $this->orderedPurchaseOrder('stock', '2');

        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.lines.receive', [$po, $po->lines->sole()->id]), [
            'quantity' => '2', 'warehouse_id' => $this->warehouse->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('2.0000', (string) $this->onHand());
    }

    public function test_the_new_product_dialog_creates_an_inactive_article_that_cannot_be_received_before_validation(): void
    {
        $response = $this->actingAs($this->owner)->postJson(route('procurement.purchase-orders.new-product'), [
            'name' => 'Pied de micro', 'variant' => ['sku' => 'PDM-01', 'public_price_ttc' => '120'],
        ])->assertCreated();
        $variant = ProductVariant::query()->findOrFail($response->json('data.id'));
        $this->assertSame('inactive', $variant->status->value);
        $this->assertSame('inactive', $variant->product->status->value);

        $this->variant = $variant;
        $po = $this->orderedPurchaseOrder('new_product', '1');
        $this->expectException(ValidationException::class);
        $this->receive($po, $po->lines->sole()->id);
    }

    private function draft(string $type, string $quantity): PurchaseOrder
    {
        return app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id,
            'lines' => [['product_variant_id' => $this->variant->id, 'demand_type' => $type, 'quantity' => $quantity, 'unit_price' => '10', 'tax_rate' => '0']],
        ]);
    }

    private function orderedPurchaseOrder(string $type, string $quantity): PurchaseOrder
    {
        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft($type, $quantity))->load('lines');
    }

    /** @param array<string, mixed> $data */
    private function receive(PurchaseOrder $po, int $lineId, array $data = [])
    {
        return app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $po->refresh(), $lineId, $this->warehouse, $data);
    }

    private function onHand(): string
    {
        // Raw column read: SQLite drops the decimal padding MySQL keeps, so normalize to the exact 4-decimal string.
        return InventoryQuantity::normalize((string) (DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $this->variant->id)->value('on_hand') ?? '0'));
    }
}
