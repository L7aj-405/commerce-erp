<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\UpdatePurchaseOrderDraftAction;
use App\Actions\Procurement\UpdatePurchaseOrderLinePriceAction;
use App\Enums\PurchaseOrderLineDemandType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\ProductVariantSupplier;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-03 T02 (P-02, P-17, R-01, R-02): draft purchase orders for stock / new products, totals and their edits. */
class IndependentPurchaseOrderPur03Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Supplier $supplier;

    private ProductVariant $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP', ['tax_rate_id' => $tax->id])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = $this->supplier('MIFA', 'EUR');
    }

    public function test_a_stock_draft_takes_the_supplier_currency_and_computes_exact_totals(): void
    {
        $po = $this->create([
            ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '3', 'unit_price' => '10.3333', 'discount_rate' => '10'],
        ], ['freight_ht' => '5']);

        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);
        $this->assertSame('EUR', $po->currency_code);
        $line = $po->lines->sole();
        $this->assertSame(PurchaseOrderLineDemandType::Stock, $line->demand_type);
        $this->assertNull($line->sales_order_id);
        $this->assertSame('20.0000', (string) $line->tax_rate); // variant tax rate by default
        // gross 30.9999, discount 3.1000, net 27.8999, tax 5.5800, total 27.8999 + 5 + 5.5800
        $this->assertSame('27.8999', (string) $line->line_total_ht);
        $po->refresh();
        $this->assertSame('30.9999', (string) $po->subtotal_ht);
        $this->assertSame('3.1000', (string) $po->discount_total);
        $this->assertSame('5.5800', (string) $po->tax_total);
        $this->assertSame('38.4799', (string) $po->total_ttc);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'purchase_order.created')->where('auditable_id', $po->id)->exists());
    }

    public function test_an_unpriced_line_leaves_the_header_totals_unknown_and_a_compatible_catalogue_price_is_proposed(): void
    {
        $other = $this->createProduct($this->organization, 'Jack', 'JCK-1')->variants->firstOrFail();
        $term = new ProductVariantSupplier;
        $term->forceFill(['organization_id' => $this->organization->id, 'product_variant_id' => $other->id, 'supplier_id' => $this->supplier->id,
            'purchase_price' => '4.5000', 'currency_code' => 'EUR', 'status' => 'active'])->save();

        $po = $this->create([
            ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1'],
            ['product_variant_id' => $other->id, 'demand_type' => 'stock', 'quantity' => '2'],
        ]);

        [$unpriced, $catalog] = $po->lines->sortBy('position')->values()->all();
        $this->assertNull($unpriced->unit_price);
        $this->assertSame('catalog', $catalog->price_source);
        $this->assertSame('4.5000', (string) $catalog->unit_price);
        $this->assertNull($po->refresh()->total_ttc);
    }

    public function test_a_sales_order_line_type_an_inactive_stock_article_and_a_bad_discount_are_refused(): void
    {
        foreach ([
            [['demand_type' => 'sales_order'], 'lines.0.demand_type'],
            [['discount_rate' => '101'], 'lines.0.discount_rate'],
            [['quantity' => '0'], 'lines.0.quantity'],
        ] as [$override, $key]) {
            try {
                $this->create([array_replace(['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1'], $override)]);
                $this->fail("{$key} accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $this->cable->forceFill(['status' => 'inactive'])->save();
        try {
            $this->create([['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1']]);
            $this->fail('inactive stock article accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.product_variant_id', $e->errors());
        }
        // A new-product line may reference a variant not yet validated.
        $po = $this->create([['product_variant_id' => $this->cable->id, 'demand_type' => 'new_product', 'quantity' => '1']]);
        $this->assertSame(PurchaseOrderLineDemandType::NewProduct, $po->lines->sole()->demand_type);
    }

    public function test_creation_requires_the_permission_and_the_active_store(): void
    {
        $buyer = User::factory()->create();
        $this->addOrganizationMember($this->organization, $buyer, ['procurement.view', 'procurement.manage']);
        $this->addStoreMember($this->store, $buyer);
        $this->activate($buyer, $this->organization, $this->store);

        $this->expectException(HttpException::class);
        app(CreatePurchaseOrderAction::class)->execute($buyer, $this->organization, $this->payload([['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1']]));
    }

    public function test_another_store_is_refused(): void
    {
        $other = $this->createStore($this->organization, $this->owner, 'Annexe');

        $this->expectException(HttpException::class);
        app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, ['store_id' => $other->id] + $this->payload([['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1']]));
    }

    public function test_a_draft_edit_updates_adds_and_removes_lines_and_recomputes_totals(): void
    {
        $po = $this->create([
            ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1', 'unit_price' => '10'],
            ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1', 'unit_price' => '20'],
        ]);
        [$first, $second] = $po->lines->sortBy('position')->values()->all();

        $po = app(UpdatePurchaseOrderDraftAction::class)->execute($this->owner, $po, [
            'supplier_id' => $this->supplier->id, 'freight_ht' => '0', 'expected_updated_at' => $po->refresh()->updated_at->toIso8601String(),
            'lines' => [
                ['id' => $first->id, 'product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '2', 'unit_price' => '10', 'tax_rate' => '0'],
                ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1', 'unit_price' => '5', 'tax_rate' => '0'],
            ],
        ]);

        $this->assertCount(2, $po->lines);
        $this->assertFalse($po->lines->contains('id', $second->id));
        $this->assertSame('25.0000', (string) $po->refresh()->total_ttc);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'purchase_order.updated')->where('auditable_id', $po->id)->exists());
    }

    public function test_only_a_draft_can_be_edited_and_a_stale_page_is_refused(): void
    {
        $po = $this->create([['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1', 'unit_price' => '10']]);
        $lines = [['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '1']];

        try {
            app(UpdatePurchaseOrderDraftAction::class)->execute($this->owner, $po, ['supplier_id' => $this->supplier->id, 'lines' => $lines, 'expected_updated_at' => '2000-01-01T00:00:00+00:00']);
            $this->fail('stale edit accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        DB::table('purchase_orders')->where('id', $po->id)->update(['status' => PurchaseOrderStatus::Ordered->value]);
        $this->expectException(ValidationException::class);
        app(UpdatePurchaseOrderDraftAction::class)->execute($this->owner, $po->refresh(), ['supplier_id' => $this->supplier->id, 'lines' => $lines]);
    }

    public function test_a_price_change_recomputes_the_header_total(): void
    {
        $po = $this->create([['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '2', 'tax_rate' => '0']]);
        $this->assertNull($po->refresh()->total_ttc);
        $line = $po->lines->sole();

        app(UpdatePurchaseOrderLinePriceAction::class)->execute($this->owner, $po, $line->id, ['unit_price' => '7.5', 'expected_unit_price' => null]);

        $this->assertSame('15.0000', (string) $po->refresh()->total_ttc);
    }

    public function test_the_http_form_creates_a_draft(): void
    {
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.create'))->assertOk();

        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.store'), [
            'supplier_id' => $this->supplier->id, 'lines' => [['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '4', 'unit_price' => '2.5']],
        ])->assertRedirect();

        $po = PurchaseOrder::query()->where('organization_id', $this->organization->id)->sole();
        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);
        $this->assertSame($this->store->id, $po->store_id);
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $extra */
    private function create(array $lines, array $extra = []): PurchaseOrder
    {
        return app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, $this->payload($lines) + $extra);
    }

    /** @param list<array<string, mixed>> $lines @return array<string, mixed> */
    private function payload(array $lines): array
    {
        return ['store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'lines' => $lines];
    }

    private function supplier(string $name, ?string $currency): Supplier
    {
        $supplier = new Supplier;
        $supplier->organization_id = $this->organization->id;
        $supplier->name = $name;
        $supplier->active = true;
        $supplier->default_currency_code = $currency;
        $supplier->save();

        return $supplier;
    }
}
