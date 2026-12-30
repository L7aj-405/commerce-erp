<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SaveProductVariantSupplierAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantSupplier;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\QuotationTestCase;

/**
 * PUR-UAT-FIX-01: a direct supplier purchase of a NEW article, completed and received entirely through the normal screens:
 * the article created from the order is inactive, the purchase order says which part blocks receipt, the variant is
 * activated from the product page (catalogue endpoint, permission, audit), then the receipt posts stock and value once.
 */
class DirectPurchasingWorkflowPurUatFix01Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = $this->supplierOf($this->organization, 'MIFA');
    }

    public function test_the_order_says_which_part_of_a_new_article_blocks_receipt(): void
    {
        $variant = $this->newArticle();
        $po = $this->orderedPurchaseOrder($variant, '10', '100');

        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Procurement/PurchaseOrders/Show', false)
                ->where('purchaseOrder.lines.0.article_active', false)
                ->where('purchaseOrder.lines.0.product_active', false)
                ->where('purchaseOrder.lines.0.variant_active', false)
                ->where('purchaseOrder.lines.0.product_id', $variant->product_id)
                ->where('purchaseOrder.lines.0.product_variant_id', $variant->id)
                ->where('purchaseOrder.lines.0.supplier_relation', 'none')
                ->where('can.complete_article', true)
                ->where('can.view_supplier', true));

        // Product activated alone: the variant still blocks (activating a product never activates its variants).
        $this->activateProduct($variant->product);
        $this->assertSame('inactive', $variant->refresh()->status->value);
        $this->assertRefused($po);
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.lines.0.product_active', true)->where('purchaseOrder.lines.0.variant_active', false));
    }

    public function test_an_active_variant_of_an_inactive_product_is_still_refused(): void
    {
        $variant = $this->newArticle();
        $po = $this->orderedPurchaseOrder($variant, '2', '100');
        $this->patchVariant($variant, ['status' => 'active'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertRefused($po);
    }

    public function test_the_article_is_completed_from_the_product_page_then_received_once_with_its_value(): void
    {
        $variant = $this->newArticle();
        $po = $this->orderedPurchaseOrder($variant, '10', '100');

        $this->actingAs($this->owner)->get(route('catalog.products.show', $variant->product_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.updateVariant', true)->has('taxRates'));
        $this->activateProduct($variant->product);
        $this->patchVariant($variant, ['status' => 'active'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('active', $variant->refresh()->status->value);
        $this->assertSame('150.0000', (string) $variant->public_price_ttc);
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->organization->id, 'event' => 'product_variant.updated', 'auditable_id' => $variant->id]);
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.lines.0.article_active', true));

        $operation = (string) Str::uuid();
        $first = $this->receive($po, ['quantity' => '10', 'client_operation_id' => $operation]);
        $retry = $this->receive($po, ['quantity' => '10', 'client_operation_id' => $operation]);

        $this->assertSame($first->id, $retry->id);
        $this->assertSame('10.0000', $this->onHand($variant));
        $this->assertSame(1, DB::table('inventory_movements')->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id)->count());
        $state = DB::table('inventory_cost_states')->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id)->first();
        $this->assertSame('10.0000', InventoryQuantity::normalize((string) $state->valued_quantity));
        $this->assertSame('1000.0000', InventoryQuantity::normalize((string) $state->total_value));
        $this->assertSame('received', $po->refresh()->status->value);
    }

    public function test_activating_a_variant_needs_the_product_update_permission(): void
    {
        $variant = $this->newArticle();
        $buyer = User::factory()->create();
        $this->addOrganizationMember($this->organization, $buyer, ['procurement.view', 'procurement.manage', 'products.view'], roleName: 'Acheteur');
        $this->addStoreMember($this->store, $buyer);
        $this->activate($buyer, $this->organization, $this->store);

        $this->patchVariant($variant, ['status' => 'active'], $buyer)->assertForbidden();
        $this->assertSame('inactive', $variant->refresh()->status->value);
        $po = $this->orderedPurchaseOrder($variant, '1', '100');
        $this->actingAs($buyer)->get(route('procurement.purchase-orders.show', $po))
            ->assertInertia(fn (Assert $page) => $page->where('can.complete_article', false));
    }

    public function test_a_variant_of_another_organization_cannot_be_modified(): void
    {
        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner);
        $foreign = $this->createProduct($other, 'Article étranger', 'FOREIGN-1', ['status' => 'inactive'])->variants->firstOrFail();
        $foreign->forceFill(['status' => 'inactive'])->save();

        $this->patchVariant($foreign, ['status' => 'active', 'sku' => 'FOREIGN-1'])->assertNotFound();
        $this->assertSame('inactive', $foreign->refresh()->status->value);
    }

    public function test_the_supplier_is_saved_once_as_known_supplier_without_touching_prices(): void
    {
        $variant = $this->newArticle();
        $po = $this->orderedPurchaseOrder($variant, '10', '100');
        $payload = ['supplier_id' => $this->supplier->id, 'product_variant_id' => $variant->id, 'status' => 'active', 'is_preferred' => false,
            'supplier_sku' => 'MIFA-555', 'purchase_price' => '100', 'currency_code' => 'MAD'];

        $this->actingAs($this->owner)->post(route('procurement.supplier-catalog.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('procurement.supplier-catalog.store'), $payload)->assertSessionHasErrors('supplier_id');

        $relation = ProductVariantSupplier::query()->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id)->sole();
        $this->assertSame('100.0000', InventoryQuantity::normalize((string) $relation->purchase_price));
        $this->assertFalse((bool) $relation->is_preferred);
        $this->assertNull($variant->refresh()->purchase_price);
        $this->assertSame('100.0000', InventoryQuantity::normalize((string) $po->lines()->sole()->unit_price));
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.lines.0.supplier_relation', 'active'));
    }

    public function test_an_existing_supplier_price_is_kept_when_the_order_uses_another_price(): void
    {
        $variant = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        app(SaveProductVariantSupplierAction::class)->execute($this->owner, $this->organization, [
            'supplier_id' => $this->supplier->id, 'product_variant_id' => $variant->id, 'purchase_price' => '80', 'currency_code' => 'MAD', 'status' => 'active',
        ]);
        $po = $this->orderedPurchaseOrder($variant, '3', '95', 'stock');
        $this->receive($po, ['quantity' => '3']);

        $relation = ProductVariantSupplier::query()->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id)->sole();
        $this->assertSame('80.0000', InventoryQuantity::normalize((string) $relation->purchase_price));
    }

    public function test_a_supplier_of_another_organization_cannot_be_linked(): void
    {
        $variant = $this->newArticle();
        $otherOwner = User::factory()->create();
        $foreignSupplier = $this->supplierOf($this->createOrganization($otherOwner), 'Étranger');

        $this->actingAs($this->owner)->post(route('procurement.supplier-catalog.store'), [
            'supplier_id' => $foreignSupplier->id, 'product_variant_id' => $variant->id, 'status' => 'active',
        ])->assertSessionHasErrors('supplier_id');
        $this->assertSame(0, ProductVariantSupplier::query()->withoutGlobalScopes()->where('product_variant_id', $variant->id)->count());
    }

    public function test_direct_and_numbered_receipts_are_told_apart_on_the_order(): void
    {
        $variant = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $po = $this->orderedPurchaseOrder($variant, '10', '100', 'stock');
        $this->receive($po, ['quantity' => '4']);
        $receipt = app(PostGoodsReceiptAction::class)->execute($this->owner, $po->refresh()->load('lines'), $this->warehouse, [
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '6']],
        ]);

        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertInertia(fn (Assert $page) => $page
                ->has('purchaseOrder.lines.0.receipts', 2)
                ->has('goods_receipts', 1)
                ->where('goods_receipts.0.receipt_number', $receipt->receipt_number)
                ->where('purchaseOrder.lines.0.receipts', fn ($receipts) => collect($receipts)->pluck('goods_receipt.receipt_number')->filter()->values()->all() === [$receipt->receipt_number]
                    && collect($receipts)->whereNull('goods_receipt')->count() === 1));
        $this->assertSame('10.0000', $this->onHand($variant));
        $this->assertSame(2, DB::table('inventory_movements')->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id)->count());
    }

    public function test_purchase_orders_filter_by_supplier_and_search_can_keep_to_the_supplier_catalogue(): void
    {
        $known = $this->createProduct($this->organization, 'Micro connu', 'MIC-K')->variants->firstOrFail();
        $this->createProduct($this->organization, 'Micro libre', 'MIC-L');
        app(SaveProductVariantSupplierAction::class)->execute($this->owner, $this->organization, [
            'supplier_id' => $this->supplier->id, 'product_variant_id' => $known->id, 'status' => 'active',
        ]);
        $po = $this->orderedPurchaseOrder($known, '1', '10', 'stock');
        $otherPo = $this->orderedPurchaseOrder($known, '1', '10', 'stock', $this->supplierOf($this->organization, 'Autre'));

        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.index', ['supplier_id' => $this->supplier->id]))
            ->assertInertia(fn (Assert $page) => $page->has('purchaseOrders.data', 1)->where('purchaseOrders.data.0.id', $po->id));
        $this->assertNotSame($po->id, $otherPo->id);

        $all = $this->getJson(route('procurement.purchase-orders.variant-search', ['q' => 'Micro', 'supplier_id' => $this->supplier->id]))->assertOk()->json('data');
        $this->assertCount(2, $all);
        $this->assertSame([true, false], collect($all)->sortBy('id')->pluck('known_supplier')->values()->all());
        $only = $this->getJson(route('procurement.purchase-orders.variant-search', ['q' => 'Micro', 'supplier_id' => $this->supplier->id, 'supplier_only' => 1]))->json('data');
        $this->assertSame([$known->id], collect($only)->pluck('id')->all());
    }

    private function newArticle(): ProductVariant
    {
        $response = $this->actingAs($this->owner)->postJson(route('procurement.purchase-orders.new-product'), [
            'name' => 'Product 555', 'variant' => ['sku' => '555', 'public_price_ttc' => '150'],
        ])->assertCreated();

        return ProductVariant::query()->with('product')->findOrFail($response->json('data.id'));
    }

    private function supplierOf(Organization $organization, string $name): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $organization->id, 'name' => $name, 'active' => true])->save();

        return $supplier;
    }

    private function orderedPurchaseOrder(ProductVariant $variant, string $quantity, string $price, string $type = 'new_product', ?Supplier $supplier = null): PurchaseOrder
    {
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => ($supplier ?? $this->supplier)->id,
            'lines' => [['product_variant_id' => $variant->id, 'demand_type' => $type, 'quantity' => $quantity, 'unit_price' => $price, 'tax_rate' => '0']],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    /** The payload the product page's variant dialog sends (fields not shown are sent back unchanged). */
    private function patchVariant(ProductVariant $variant, array $overrides, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->owner)->patch(route('catalog.variants.update', $variant), [
            'label' => $variant->label, 'sku' => $variant->sku, 'reference' => $variant->reference, 'barcode' => $variant->barcode,
            'image_url' => $variant->image_url, 'public_price_ttc' => '150', 'regular_sale_price' => '150', 'promotional_sale_price' => null,
            'unit_price_ht' => null, 'tax_rate_id' => null, 'status' => $variant->status->value, ...$overrides,
        ]);
    }

    private function activateProduct(Product $product): void
    {
        $this->actingAs($this->owner)->patch(route('catalog.products.update', $product), [
            'name' => $product->name, 'description' => $product->description, 'image_url' => $product->image_url,
            'brand_id' => $product->brand_id, 'category_id' => $product->default_category_id, 'unit_id' => $product->default_unit_id, 'status' => 'active',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function assertRefused(PurchaseOrder $po): void
    {
        try {
            $this->receive($po, ['quantity' => '1']);
            $this->fail('An inactive article was received.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('purchase_order_line_id', $e->errors());
        }
        $this->assertSame(0, DB::table('inventory_movements')->where('organization_id', $this->organization->id)->count());
    }

    /** @param array<string, mixed> $data */
    private function receive(PurchaseOrder $po, array $data)
    {
        $po->refresh()->load('lines');

        return app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $po, $po->lines->sole()->id, $this->warehouse, $data);
    }

    private function onHand(ProductVariant $variant): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $variant->id)->value('on_hand') ?? '0'));
    }
}
