<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Exports\Reports\InventoryStockReport;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\QuotationTestCase;

/** PUR-05 T03/T05 (RT-05-03, RT-05-04, RT-05-05): quarantine decisions and reversal of a posted goods receipt. */
class GoodsReceiptQuarantineAndReversalPur05Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private TaxRate $tax;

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
        $this->tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $product = fn (string $name, string $sku) => $this->createProduct($this->organization, $name, $sku, ['default_sale_price' => '500.0000', 'tax_rate_id' => $this->tax->id])->variants->firstOrFail();
        $this->cable = $product('Câble HP', 'CAB-HP');
        $this->stand = $product('Pied de micro', 'PDM-01');
        $this->micro = $product('Micro', 'MIC-01');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();
    }

    public function test_releasing_quarantine_adds_stock_with_a_supplier_receipt_movement(): void
    {
        [, $receipt, $lineId] = $this->quarantined('2');

        $this->resolve($receipt, $lineId, 'release', '1')->assertSessionHasNoErrors();

        $this->assertSame('1.0000', $this->onHand($this->cable));
        $movement = DB::table('inventory_movements')->where('organization_id', $this->organization->id)->sole();
        $this->assertSame('supplier_receipt', $movement->movement_type);
        $this->assertSame(GoodsReceipt::class, $movement->reference_type);
        $this->assertSame($receipt->id, (int) $movement->reference_id);
        $this->assertSame('1.0000', InventoryQuantity::normalize((string) $movement->quantity));
        $row = DB::table('inventory_condition_movements')->where('kind', 'released')->sole();
        $this->assertSame('-1.0000', InventoryQuantity::normalize((string) $row->quantity));
        $this->assertSame((int) $movement->id, (int) $row->inventory_movement_id);
        $this->assertSame('1.0000', $this->held($lineId));
    }

    public function test_write_off_needs_inventory_adjust_and_moves_no_stock(): void
    {
        [, $receipt, $lineId] = $this->quarantined('2');
        $clerk = $this->member(['procurement.view', 'procurement.receive'], 'Magasinier');

        $this->resolve($receipt, $lineId, 'write_off', '1', ['reason' => 'Cassé'], $clerk)->assertForbidden();
        $this->assertDatabaseCount('inventory_condition_movements', 1);

        $this->resolve($receipt, $lineId, 'write_off', '1', ['reason' => 'Cassé'])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('0.0000', $this->onHand($this->cable));
        $row = DB::table('inventory_condition_movements')->where('kind', 'written_off')->sole();
        $this->assertSame('-1.0000', InventoryQuantity::normalize((string) $row->quantity));
        $this->assertNull($row->inventory_movement_id);
        $this->assertSame('1.0000', $this->held($lineId));
    }

    public function test_returning_quarantine_to_the_supplier_reopens_the_purchase_order_line(): void
    {
        [$po, $receipt, $lineId] = $this->quarantined('2');
        $orderLine = $this->lineOf($po, $this->cable);

        $this->resolve($receipt, $lineId, 'return', '2', ['reason' => 'Non conforme'])->assertSessionHasNoErrors();

        $this->assertSame('0.0000', InventoryQuantity::normalize((string) $orderLine->refresh()->received_quantity));
        $this->assertSame('3.0000', InventoryQuantity::normalize($orderLine->openQuantity()));
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('0.0000', $this->held($lineId));
    }

    public function test_a_return_covered_by_a_supplier_invoice_is_refused(): void
    {
        [$po, $receipt, $lineId] = $this->quarantined('2', '1');
        $this->invoice($po, $this->lineOf($po, $this->cable), '2');

        $this->resolve($receipt, $lineId, 'return', '2', ['reason' => 'Non conforme'])->assertSessionHasErrors('quantity');

        $this->assertSame('3.0000', (string) $this->lineOf($po, $this->cable)->refresh()->received_quantity);
        $this->assertSame('2.0000', $this->held($lineId));

        // Returning only the part that is not invoiced stays possible.
        $this->resolve($receipt, $lineId, 'return', '1', ['reason' => 'Non conforme'])->assertSessionHasNoErrors();
        $this->assertSame('1.0000', $this->held($lineId));
    }

    public function test_more_than_the_held_quantity_is_refused(): void
    {
        [, $receipt, $lineId] = $this->quarantined('2');

        foreach (['release', 'write_off', 'return'] as $decision) {
            $this->resolve($receipt, $lineId, $decision, '3', ['reason' => 'Trop'])->assertSessionHasErrors('quantity');
        }

        $this->assertDatabaseCount('inventory_condition_movements', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_a_retried_decision_with_the_same_operation_key_is_a_no_op(): void
    {
        [, $receipt, $lineId] = $this->quarantined('2');
        $data = ['operation_key' => '0d8f6a3e-7d55-4f0e-9a1f-2b7a4c9e1d11'];

        $this->resolve($receipt, $lineId, 'release', '2', $data)->assertSessionHasNoErrors();
        $this->resolve($receipt, $lineId, 'release', '2', $data)->assertSessionHasNoErrors();

        $this->assertSame('2.0000', $this->onHand($this->cable));
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseCount('inventory_condition_movements', 2);
    }

    public function test_the_stock_page_and_export_show_the_quarantine(): void
    {
        $this->quarantined('2', '1');

        $this->actingAs($this->owner)->get(route('inventory.stock.index', ['search' => 'CAB-HP']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('balances.data.0.quarantine', '2.0000'));
        $this->assertSame('2.0000', $this->exportedQuarantine($this->cable));
    }

    public function test_the_export_shows_quarantine_of_an_article_that_never_had_stock(): void
    {
        $this->quarantined('2');

        $this->assertSame('2.0000', $this->exportedQuarantine($this->cable));
    }

    public function test_reversing_a_stock_receipt_compensates_stock_quantities_and_status(): void
    {
        [$po, $receipt] = $this->received(['accepted_quantity' => '2', 'quarantine_quantity' => '1']);
        $orderLine = $this->lineOf($po, $this->cable);

        $this->reverse($receipt)->assertSessionHasNoErrors();

        $this->assertSame('0.0000', $this->onHand($this->cable));
        $movement = DB::table('inventory_movements')->where('movement_type', 'supplier_receipt_reversal')->sole();
        $this->assertSame('-2.0000', InventoryQuantity::normalize((string) $movement->quantity));
        $this->assertSame($receipt->id, (int) $movement->reference_id);
        $this->assertSame('0.0000', InventoryQuantity::normalize((string) $orderLine->refresh()->received_quantity));
        $this->assertSame(PurchaseOrderStatus::Ordered, $po->refresh()->status);
        $this->assertSame('0.0000', $this->held((int) DB::table('goods_receipt_lines')->value('id')));
        $receipt->refresh();
        $this->assertSame(GoodsReceiptStatus::Reversed, $receipt->status);
        $this->assertSame('Erreur de saisie', $receipt->reversal_reason);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'goods_receipt.reversed')->count());
    }

    public function test_an_invoiced_receipt_cannot_be_reversed(): void
    {
        [$po, $receipt] = $this->received(['accepted_quantity' => '2']);
        $this->invoice($po, $this->lineOf($po, $this->cable), '1');

        $this->reverse($receipt)->assertSessionHasErrors('receipt');

        $this->assertStillPosted($receipt, '2.0000');
    }

    public function test_a_receipt_whose_stock_is_no_longer_available_cannot_be_reversed(): void
    {
        [, $receipt] = $this->received(['accepted_quantity' => '2']);
        DB::table('inventory_balances')->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $this->cable->id)->update(['reserved' => '1']);

        $this->reverse($receipt)->assertSessionHasErrors('receipt');

        $this->assertStillPosted($receipt, '2.0000');
    }

    public function test_a_receipt_with_partly_resolved_quarantine_cannot_be_reversed(): void
    {
        [, $receipt, $lineId] = $this->quarantined('2');
        $this->resolve($receipt, $lineId, 'release', '1')->assertSessionHasNoErrors();

        $this->reverse($receipt)->assertSessionHasErrors('receipt');

        $this->assertStillPosted($receipt, '1.0000');
    }

    public function test_an_accepted_sales_order_line_cannot_be_reversed(): void
    {
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store);
        $orderLine = $this->addCatalogLine($this->owner, $order, $this->micro, $this->warehouse, ['quantity' => '2']);
        app(CreateProcurementAction::class)->execute($this->owner, $order, $orderLine, $this->supplier, ['quantity' => '2']);
        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $order->fresh(), $this->supplier)->fresh()->load('lines');
        $this->postReceipt($po, ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '2'])->assertSessionHasNoErrors();
        $receipt = GoodsReceipt::query()->sole();

        $this->reverse($receipt)->assertSessionHasErrors('receipt');

        $this->assertSame(GoodsReceiptStatus::Posted, $receipt->refresh()->status);
        $this->assertSame('2.0000', $this->onHand($this->micro));
    }

    public function test_a_receipt_cannot_be_reversed_twice(): void
    {
        [, $receipt] = $this->received(['accepted_quantity' => '2']);
        $this->reverse($receipt)->assertSessionHasNoErrors();

        $this->reverse($receipt)->assertSessionHasErrors('receipt');

        $this->assertSame(1, DB::table('inventory_movements')->where('movement_type', 'supplier_receipt_reversal')->count());
        $this->assertSame('0.0000', $this->onHand($this->cable));
    }

    public function test_reversal_requires_its_permission(): void
    {
        [, $receipt] = $this->received(['accepted_quantity' => '2']);
        $clerk = $this->member(['procurement.view', 'procurement.receive'], 'Magasinier');

        $this->reverse($receipt, $clerk)->assertForbidden();

        $this->assertStillPosted($receipt, '2.0000');
    }

    /**
     * Posts one receipt on the cable line of a fresh order (3 cables, 3 stands).
     *
     * @param  array<string, string>  $quantities
     * @return array{PurchaseOrder, GoodsReceipt}
     */
    private function received(array $quantities): array
    {
        $line = fn (ProductVariant $variant) => ['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '3', 'unit_price' => '10', 'tax_rate' => '0'];
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'lines' => [$line($this->cable), $line($this->stand)],
        ]);
        $po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
        $this->postReceipt($po, ['purchase_order_line_id' => $this->lineOf($po, $this->cable)->id] + $quantities)->assertSessionHasNoErrors();

        return [$po, GoodsReceipt::query()->sole()];
    }

    /** @return array{PurchaseOrder, GoodsReceipt, int} order, receipt, receipt line id */
    private function quarantined(string $quarantine, string $accepted = '0'): array
    {
        [$po, $receipt] = $this->received(['accepted_quantity' => $accepted, 'quarantine_quantity' => $quarantine]);

        return [$po, $receipt, (int) DB::table('goods_receipt_lines')->value('id')];
    }

    /** @param  array<string, mixed>  $line */
    private function postReceipt(PurchaseOrder $po, array $line): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('procurement.purchase-orders.goods-receipts.store', $po),
            ['warehouse_id' => $this->warehouse->id, 'lines' => [$line]]);
    }

    /** @param  array<string, mixed>  $data */
    private function resolve(GoodsReceipt $receipt, int $lineId, string $decision, string $quantity, array $data = [], ?User $actor = null): TestResponse
    {
        // Flashed errors of a previous request must not leak into the next assertion.
        $this->flushSession();

        return $this->actingAs($actor ?? $this->owner)->post(route('procurement.goods-receipts.lines.quarantine', [$receipt->id, $lineId]),
            $data + ['decision' => $decision, 'quantity' => $quantity, 'operation_key' => (string) Str::uuid()]);
    }

    private function reverse(GoodsReceipt $receipt, ?User $actor = null): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($actor ?? $this->owner)->post(route('procurement.goods-receipts.reverse', $receipt->id), ['reason' => 'Erreur de saisie']);
    }

    /** @param  list<string>  $permissions */
    private function member(array $permissions, string $role): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: $role);
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }

    private function invoice(PurchaseOrder $po, PurchaseOrderLine $line, string $quantity): void
    {
        config(['supplier_invoices.enabled' => true]);
        app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id,
            'invoice_number' => 'F-1', 'invoice_date' => '2026-12-26', 'currency_code' => $po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'description' => 'Câble', 'quantity' => $quantity, 'unit_price_ht' => '10.00',
                'tax_rate_id' => $this->tax->id, 'purchase_order_line_id' => $line->id]],
        ]);
    }

    private function exportedQuarantine(ProductVariant $variant): string
    {
        $dataset = app(InventoryStockReport::class)->dataset($this->owner, $this->organization, [], 1000);

        return collect($dataset->records)->firstWhere('cells.sku', $variant->sku)['cells']['quarantine'];
    }

    private function assertStillPosted(GoodsReceipt $receipt, string $onHand): void
    {
        $this->assertSame(GoodsReceiptStatus::Posted, $receipt->refresh()->status);
        $this->assertSame($onHand, $this->onHand($this->cable));
        $this->assertSame(0, DB::table('inventory_movements')->where('movement_type', 'supplier_receipt_reversal')->count());
    }

    private function lineOf(PurchaseOrder $po, ProductVariant $variant): PurchaseOrderLine
    {
        return $po->lines->firstWhere('product_variant_id', $variant->id);
    }

    private function held(int $receiptLineId): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_condition_movements')->where('goods_receipt_line_id', $receiptLineId)->sum('quantity') ?: '0'));
    }

    private function onHand(ProductVariant $variant): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $variant->id)->value('on_hand') ?? '0'));
    }
}
