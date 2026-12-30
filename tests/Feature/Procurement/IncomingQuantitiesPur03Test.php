<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Exports\Reports\InventoryStockReport;
use App\Services\Procurement\IncomingPurchaseQuantities;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\QuotationTestCase;

/** PUR-03 T09 (R-05): "À recevoir" = open remainder of lines on placed purchase orders, per article. */
class IncomingQuantitiesPur03Test extends QuotationTestCase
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

    public function test_only_placed_orders_count_and_receipts_and_closures_reduce_it(): void
    {
        $this->draft('7'); // a draft is not incoming
        $placed = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('5'))->load('lines');
        $this->assertSame('5.0000', $this->incoming());

        app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $placed->refresh(), $placed->lines->sole()->id, $this->warehouse, ['quantity' => '2']);
        $this->assertSame('3.0000', $this->incoming());

        DB::table('purchase_orders')->where('id', $placed->id)->update(['status' => 'pending_approval']);
        $this->assertNull(app(IncomingPurchaseQuantities::class)->forVariants($this->organization->id, [$this->variant->id])[$this->variant->id] ?? null);
    }

    public function test_the_stock_page_and_export_show_it(): void
    {
        app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('4'));

        $this->actingAs($this->owner)->get(route('inventory.stock.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('balances.data.0.incoming', '4.0000'));

        $dataset = app(InventoryStockReport::class)->dataset($this->owner, $this->organization, [], 1000);
        $this->assertSame('4.0000', $dataset->records[0]['cells']['incoming']);
    }

    private function incoming(): ?string
    {
        return app(IncomingPurchaseQuantities::class)->forVariants($this->organization->id, [$this->variant->id])[$this->variant->id] ?? null;
    }

    private function draft(string $quantity): PurchaseOrder
    {
        return app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id,
            'lines' => [['product_variant_id' => $this->variant->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => '1', 'tax_rate' => '0']],
        ]);
    }
}
