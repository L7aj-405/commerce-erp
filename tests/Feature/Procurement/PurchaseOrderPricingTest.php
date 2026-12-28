<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\UpdatePurchaseOrderLinePriceAction;
use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\CreateQuotationSupplierRequestAction;
use App\Actions\Quotations\RecordQuotationSupplierAvailabilityAction;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\ProductVariantSupplier;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\QuotationTestCase;

/**
 * PUR-02 T02 (P-01, A-05): purchase-order line prices — explicit buyer price, compatible catalogue proposal or none;
 * never the deprecated supplier_unit_cost; audited correction until an approved supplier invoice freezes the line;
 * one currency per purchase order. RT-01, RT-02, RT-26.
 */
class PurchaseOrderPricingTest extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $xlr;

    private Supplier $mifa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 10:00:00'));

        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $this->xlr = $this->createProduct($this->organization, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '100.0000', 'tax_rate_id' => $tax->id])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);

        $this->mifa = new Supplier;
        $this->mifa->organization_id = $this->organization->id;
        $this->mifa->name = 'MIFA';
        $this->mifa->active = true;
        $this->mifa->save();
    }

    // RT-01 — explicit price is stored as 'manual'; nothing is read from supplier_unit_cost.
    public function test_an_explicit_buyer_price_is_stored_and_supplier_unit_cost_is_ignored(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        DB::table('sales_order_procurements')->where('id', $requirement->id)->update(['supplier_unit_cost' => '999.0000']);

        $po = $this->createPurchaseOrder([$requirement->id], ['unit_prices' => [$requirement->id => '42.5']]);

        $line = $po->lines->sole();
        $this->assertSame('42.5000', (string) $line->unit_price);
        $this->assertSame('manual', $line->price_source);
        // Decoded, not matched as text: MySQL's JSON column re-serializes the document (spacing, key order).
        $audit = json_decode((string) DB::table('audit_logs')->where('event', 'purchase_order.created')->where('auditable_id', $po->id)->value('new_values'), true);
        $this->assertCount(1, $audit['lines']);
        $this->assertSame('manual', $audit['lines'][0]['price_source']);
        $this->assertSame('42.5000', $audit['lines'][0]['unit_price']);
        $this->assertSame($requirement->id, $audit['lines'][0]['procurement_id']);
    }

    public function test_without_price_or_catalogue_the_line_stays_unpriced(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        DB::table('sales_order_procurements')->where('id', $requirement->id)->update(['supplier_unit_cost' => '999.0000']);

        $line = $this->createPurchaseOrder([$requirement->id])->lines->sole();

        $this->assertNull($line->unit_price);
        $this->assertNull($line->price_source);
    }

    // RT-02 — the catalogue term is proposed only when compatible (active, same currency, MOQ, multiple).
    public function test_a_compatible_catalogue_price_is_proposed(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $this->catalogTerm(['purchase_price' => '30.0000', 'minimum_order_quantity' => '2.0000', 'order_multiple' => '2.0000']);

        $line = $this->createPurchaseOrder([$requirement->id], ['apply_catalog_prices' => true])->lines->sole();

        $this->assertSame('30.0000', (string) $line->unit_price);
        $this->assertSame('catalog', $line->price_source);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function incompatibleTerms(): iterable
    {
        yield 'other currency' => [['currency_code' => 'EUR']];
        yield 'below minimum' => [['minimum_order_quantity' => '10.0000']];
        yield 'not a multiple' => [['order_multiple' => '3.0000']];
        yield 'inactive relation' => [['status' => 'inactive']];
        yield 'no purchase price' => [['purchase_price' => null]];
    }

    #[DataProvider('incompatibleTerms')]
    public function test_an_incompatible_catalogue_price_is_not_proposed(array $overrides): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $this->catalogTerm($overrides);

        $line = $this->createPurchaseOrder([$requirement->id], ['apply_catalog_prices' => true])->lines->sole();

        $this->assertNull($line->unit_price);
        $this->assertNull($line->price_source);
    }

    public function test_an_explicit_price_wins_over_the_catalogue(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $this->catalogTerm(['purchase_price' => '30.0000']);

        $line = $this->createPurchaseOrder([$requirement->id], ['unit_prices' => [$requirement->id => '28'], 'apply_catalog_prices' => true])->lines->sole();

        $this->assertSame('28.0000', (string) $line->unit_price);
        $this->assertSame('manual', $line->price_source);
    }

    public function test_without_the_web_flag_the_catalogue_price_is_never_written(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $this->catalogTerm(['purchase_price' => '30.0000']);

        $this->assertNull($this->createPurchaseOrder([$requirement->id])->lines->sole()->unit_price);
    }

    public function test_the_sales_order_page_applies_a_compatible_catalogue_price(): void
    {
        [$order] = $this->draftOrderWithRequirement('4');
        $this->catalogTerm(['purchase_price' => '30.0000']);

        $this->actingAs($this->owner)->post(route('sales.orders.purchase-orders.store', $order), ['supplier_id' => $this->mifa->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $line = PurchaseOrder::query()->sole()->lines->sole();
        $this->assertSame(['30.0000', 'catalog'], [(string) $line->unit_price, $line->price_source]);
    }

    public function test_a_price_for_a_requirement_outside_the_order_is_refused(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');

        $this->expectException(ValidationException::class);
        $this->createPurchaseOrder([$requirement->id], ['unit_prices' => [$requirement->id + 999 => '10']]);
    }

    public function test_the_sales_order_page_passes_prices_through_the_request(): void
    {
        [$order, $requirement] = $this->draftOrderWithRequirement('4');

        $this->actingAs($this->owner)->post(route('sales.orders.purchase-orders.store', $order), [
            'supplier_id' => $this->mifa->id, 'unit_prices' => [$requirement->id => '12.3456'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('12.3456', (string) PurchaseOrder::query()->sole()->lines->sole()->unit_price);

        $this->actingAs($this->owner)->post(route('sales.orders.purchase-orders.store', $order), [
            'supplier_id' => $this->mifa->id, 'unit_prices' => [$requirement->id => '-1'],
        ])->assertSessionHasErrors('unit_prices.'.$requirement->id);
    }

    // RT-26 — audited correction, stale guard, frozen after an approved supplier invoice, refused when cancelled.
    public function test_a_line_price_is_corrected_with_audit_and_stale_guard(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $line = $po->lines->sole();

        $this->actingAs($this->owner)->patch(route('procurement.purchase-orders.lines.price', [$po, $line->id]), [
            'unit_price' => '15.5', 'expected_unit_price' => null,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame('15.5000', (string) $line->unit_price);
        $this->assertSame('manual', $line->price_source);
        $this->assertSame($this->owner->id, $line->price_updated_by_user_id);
        $this->assertNotNull($line->price_updated_at);
        $this->assertDatabaseHas('audit_logs', ['event' => 'purchase_order_line.price_updated', 'auditable_id' => $line->id, 'actor_id' => $this->owner->id]);

        // A form prepared before that change is refused.
        $this->actingAs($this->owner)->patch(route('procurement.purchase-orders.lines.price', [$po, $line->id]), [
            'unit_price' => '16', 'expected_unit_price' => null,
        ])->assertSessionHasErrors('unit_price');
        $this->assertSame('15.5000', (string) $line->fresh()->unit_price);
    }

    public function test_an_approved_supplier_invoice_freezes_the_line_price(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id], ['unit_prices' => [$requirement->id => '10']]);
        $line = $po->lines->sole();
        $this->invoiceLine($po, $line->id, 'approved');

        try {
            app(UpdatePurchaseOrderLinePriceAction::class)->execute($this->owner, $po, $line->id, ['unit_price' => '11', 'expected_unit_price' => '10']);
            $this->fail('An approved supplier invoice must freeze the price.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('unit_price', $exception->errors());
        }
        $this->assertSame('10.0000', (string) $line->fresh()->unit_price);
    }

    public function test_a_draft_supplier_invoice_does_not_freeze_the_line_price(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id], ['unit_prices' => [$requirement->id => '10']]);
        $line = $po->lines->sole();
        $this->invoiceLine($po, $line->id, 'draft');

        app(UpdatePurchaseOrderLinePriceAction::class)->execute($this->owner, $po, $line->id, ['unit_price' => '11', 'expected_unit_price' => '10']);

        $this->assertSame('11.0000', (string) $line->fresh()->unit_price);
    }

    public function test_a_cancelled_purchase_order_price_cannot_change(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        app(CancelPurchaseOrderAction::class)->execute($this->owner, $po, 'Erreur');

        $this->expectException(ValidationException::class);
        app(UpdatePurchaseOrderLinePriceAction::class)->execute($this->owner, $po->fresh(), $po->lines->sole()->id, ['unit_price' => '5']);
    }

    public function test_a_user_without_procurement_manage_cannot_change_a_price(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['procurement.view']);
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);

        $this->actingAs($clerk)->patch(route('procurement.purchase-orders.lines.price', [$po, $po->lines->sole()->id]), [
            'unit_price' => '5', 'expected_unit_price' => null,
        ])->assertForbidden();
        $this->assertNull($po->lines->sole()->fresh()->unit_price);
    }

    // A-05 — one currency per purchase order.
    public function test_requirements_of_orders_in_different_currencies_cannot_share_a_purchase_order(): void
    {
        [$first, $a] = $this->draftOrderWithRequirement('2');
        [$second] = $this->draftOrderWithRequirement('3');
        $b = SalesOrderProcurement::query()->where('sales_order_id', $second->id)->sole();
        DB::table('sales_orders')->where('id', $second->id)->update(['currency_code' => 'EUR']);

        try {
            $this->createPurchaseOrder([$a->id, $b->id]);
            $this->fail('Orders in different currencies must not be consolidated.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('requirement_ids', $exception->errors());
        }
        $this->assertSame(0, PurchaseOrder::query()->count());
        $this->assertSame($first->currency_code, SalesOrder::query()->find($first->id)->currency_code);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** @return array{SalesOrder, SalesOrderProcurement} */
    private function draftOrderWithRequirement(string $quantity): array
    {
        $quotation = $this->createQuotation($this->owner, $this->organization, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->xlr, ['quantity' => $quantity]);
        $request = app(CreateQuotationSupplierRequestAction::class)->execute($this->owner, $quotation->fresh(), $line, ['supplier_id' => $this->mifa->id]);
        app(RecordQuotationSupplierAvailabilityAction::class)->execute($this->owner, $quotation->fresh(), $request, ['outcome' => 'available', 'confirmed_quantity' => $quantity]);
        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $this->issueQuotation($this->owner, $quotation, false)), ['warehouse_id' => $this->warehouse->id])['order'];

        return [$order->fresh(), SalesOrderProcurement::query()->where('sales_order_id', $order->id)->sole()];
    }

    /** @param list<int> $requirementIds @param array<string, mixed> $data */
    private function createPurchaseOrder(array $requirementIds, array $data = []): PurchaseOrder
    {
        return app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->execute($this->owner, $this->organization, $this->mifa, $requirementIds, $data)->load('lines');
    }

    /** @param array<string, mixed> $overrides */
    private function catalogTerm(array $overrides = []): ProductVariantSupplier
    {
        $term = new ProductVariantSupplier;
        $term->forceFill([
            'organization_id' => $this->organization->id,
            'supplier_id' => $this->mifa->id,
            'product_variant_id' => $this->xlr->id,
            'purchase_price' => '30.0000',
            'currency_code' => SalesOrder::query()->value('currency_code'),
            'status' => 'active',
            ...$overrides,
        ])->save();

        return $term;
    }

    private function invoiceLine(PurchaseOrder $po, int $purchaseOrderLineId, string $status): void
    {
        $invoiceId = DB::table('supplier_invoices')->insertGetId([
            'organization_id' => $this->organization->id, 'store_id' => $this->store->id, 'internal_number' => 'FF-T02-'.$status,
            'supplier_id' => $this->mifa->id, 'purchase_order_id' => $po->id, 'invoice_number' => 'INV-'.$status,
            'invoice_date' => '2026-12-26', 'currency_code' => $po->currency_code, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('supplier_invoice_lines')->insert([
            'organization_id' => $this->organization->id, 'supplier_invoice_id' => $invoiceId, 'position' => 1, 'cost_nature' => 'inventory',
            'product_variant_id' => $this->xlr->id, 'purchase_order_line_id' => $purchaseOrderLineId, 'description' => 'XLR',
            'quantity' => '1.0000', 'unit_price_ht' => '10.0000', 'tax_rate_percent' => '20.0000',
            'line_ht' => '10.0000', 'line_tva' => '2.0000', 'line_ttc' => '12.0000', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
