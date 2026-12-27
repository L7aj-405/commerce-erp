<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\ClosePurchaseOrderLineRemainderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\ReceiveProcurementAction;
use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\CreateQuotationSupplierRequestAction;
use App\Actions\Quotations\RecordQuotationSupplierAvailabilityAction;
use App\Actions\Sales\CancelSalesOrderAction;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierProcurementStatus;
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
 * PUR-02 T04/T05 (P-05, P-06, P-07): close-short of a purchase-order line remainder, cancellation scoped to the purchase
 * order's own receipts and invoices, open quantity = ordered − received − closed everywhere. RT-05..RT-08.
 */
class PurchaseOrderCloseAndCancelPur02Test extends QuotationTestCase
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

    // RT-07 — close-short ends the commitment; the remainder becomes orderable again.
    public function test_closing_a_partly_received_line_ends_the_commitment(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $line = $po->lines->sole();
        $this->receive($requirement, $line->id, '1');

        app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $po->fresh(), $line->id, 'Fournisseur en rupture définitive');

        $line->refresh();
        $this->assertSame(['3.0000', '1.0000'], [(string) $line->closed_quantity, (string) $line->received_quantity]);
        $this->assertSame('0.0000', $line->openQuantity());
        $this->assertSame('Fournisseur en rupture définitive', $line->close_reason);
        $po->refresh();
        $this->assertSame(PurchaseOrderStatus::Received, $po->status);
        $this->assertNotNull($po->closed_short_at);
        $this->assertSame(SupplierProcurementStatus::PartiallyReceived, $requirement->fresh()->status);
        $this->assertSame('1.0000', SalesOrderProcurement::activePurchaseOrderQuantities($this->organization->id, [$requirement->id])[$requirement->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'purchase_order_line.closed_short', 'auditable_id' => $line->id, 'actor_id' => $this->owner->id]);

        // The 3 not delivered can be ordered again, and nothing more is receivable on the closed line.
        $second = $this->createPurchaseOrder([$requirement->id]);
        $this->assertSame('3.0000', (string) $second->lines->sole()->quantity);
    }

    public function test_closing_an_unreceived_line_returns_the_requirement_to_supplier_confirmed(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('2');
        $po = $this->createPurchaseOrder([$requirement->id]);

        app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $po, $po->lines->sole()->id, 'Commande refusée par le fournisseur');

        $this->assertSame(SupplierProcurementStatus::SupplierConfirmed, $requirement->fresh()->status);
        $this->assertSame(PurchaseOrderStatus::Received, $po->fresh()->status);
    }

    public function test_close_is_refused_when_nothing_remains_or_invoices_exceed_the_receipt(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $line = $po->lines->sole();
        $this->receive($requirement, $line->id, '1');
        $this->invoiceLine($po, $line->id, 'draft', '2.0000');

        $this->assertRefused(fn () => app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $po->fresh(), $line->id, 'Reliquat'), 'line');
        $this->assertSame('0.0000', (string) $line->fresh()->closed_quantity);

        [, $other] = $this->draftOrderWithRequirement('2');
        $full = $this->createPurchaseOrder([$other->id]);
        $this->receive($other, $full->lines->sole()->id, '2');
        $this->assertRefused(fn () => app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $full->fresh(), $full->lines->sole()->id, 'Reliquat'), 'line');
    }

    public function test_the_closed_remainder_can_no_longer_be_received(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $line = $po->lines->sole();
        $this->receive($requirement, $line->id, '1');
        app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $po->fresh(), $line->id, 'Reliquat');
        $this->assertSame(PurchaseOrderStatus::Received, $po->fresh()->status);
        $receipts = DB::table('procurement_receipts')->count();
        $movements = DB::table('inventory_movements')->count();
        $received = (string) $line->fresh()->received_quantity;

        // REGRESSION-FIX-01: closing the last remainder settles the order (Received). Since PUR-03 T03 only an order
        // still placed with the supplier is receivable, so the refusal comes from the line guard, before the quantity check.
        $this->assertRefused(fn () => $this->receive($requirement->fresh(), $line->id, '1'), 'purchase_order_line_id');
        $this->assertSame([$receipts, $movements, $received], [
            DB::table('procurement_receipts')->count(), DB::table('inventory_movements')->count(), (string) $line->fresh()->received_quantity,
        ]);
    }

    public function test_the_sales_order_can_be_cancelled_once_the_remainder_is_closed(): void
    {
        [$order, $requirement] = $this->draftOrderWithRequirement('4');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $line = $po->lines->sole();
        $this->receive($requirement, $line->id, '1');

        $this->assertRefused(fn () => app(CancelSalesOrderAction::class)->execute($this->owner, $order->fresh(), 'Client'), 'order');

        app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $po->fresh(), $line->id, 'Reliquat');
        $this->assertSame('cancelled', app(CancelSalesOrderAction::class)->execute($this->owner, $order->fresh(), 'Client')->status->value);
        // The received unit stays company stock.
        $this->assertSame(SupplierProcurementStatus::PartiallyReceived, $requirement->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'procurement.order_cancelled_stock_retained', 'auditable_id' => $requirement->id]);
    }

    public function test_the_close_route_requires_a_reason_and_procurement_manage(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('2');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $lineId = $po->lines->sole()->id;

        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.lines.close', [$po, $lineId]), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['procurement.view']);
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);
        $this->actingAs($clerk)->post(route('procurement.purchase-orders.lines.close', [$po, $lineId]), ['reason' => 'Reliquat'])->assertForbidden();
        $this->assertSame('0.0000', (string) $po->lines->sole()->fresh()->closed_quantity);
    }

    // RT-06 — a purchase order is cancellable when the requirement was partly received through ANOTHER purchase order.
    public function test_cancel_is_scoped_to_the_purchase_orders_own_receipts(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('4');
        $first = $this->createPurchaseOrder([$requirement->id], ['quantities' => [$requirement->id => '2']]);
        $second = $this->createPurchaseOrder([$requirement->id]);
        $this->receive($requirement, $first->lines->sole()->id, '2');

        app(CancelPurchaseOrderAction::class)->execute($this->owner, $second->fresh(), 'Doublon');

        $this->assertSame(PurchaseOrderStatus::Cancelled, $second->fresh()->status);
        $this->assertSame(SupplierProcurementStatus::PartiallyReceived, $requirement->fresh()->status);
        $this->assertSame('2.0000', SalesOrderProcurement::activePurchaseOrderQuantities($this->organization->id, [$requirement->id])[$requirement->id]);
        $this->assertRefused(fn () => app(CancelPurchaseOrderAction::class)->execute($this->owner, $first->fresh(), 'Erreur'), 'purchase_order');
    }

    public function test_cancel_returns_an_unreceived_requirement_to_supplier_confirmed(): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('2');
        $po = $this->createPurchaseOrder([$requirement->id]);

        app(CancelPurchaseOrderAction::class)->execute($this->owner, $po, 'Erreur');

        $this->assertSame(SupplierProcurementStatus::SupplierConfirmed, $requirement->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'procurement.order_reverted', 'auditable_id' => $requirement->id]);
    }

    // RT-08 — a supplier invoice (draft or approved) blocks the cancellation; a void one does not.
    /** @return iterable<string, array{string, bool}> */
    public static function invoiceStatuses(): iterable
    {
        yield 'draft' => ['draft', false];
        yield 'approved' => ['approved', false];
        yield 'void' => ['void', true];
    }

    #[DataProvider('invoiceStatuses')]
    public function test_cancel_respects_supplier_invoices(string $status, bool $cancellable): void
    {
        [, $requirement] = $this->draftOrderWithRequirement('2');
        $po = $this->createPurchaseOrder([$requirement->id]);
        $this->invoiceLine($po, $po->lines->sole()->id, $status, '1.0000');

        if ($cancellable) {
            app(CancelPurchaseOrderAction::class)->execute($this->owner, $po, 'Erreur');
            $this->assertSame(PurchaseOrderStatus::Cancelled, $po->fresh()->status);

            return;
        }
        $this->assertRefused(fn () => app(CancelPurchaseOrderAction::class)->execute($this->owner, $po, 'Erreur'), 'purchase_order');
        $this->assertSame(PurchaseOrderStatus::Ordered, $po->fresh()->status);
    }

    private function receive(SalesOrderProcurement $requirement, int $purchaseOrderLineId, string $quantity): void
    {
        app(ReceiveProcurementAction::class)->execute($this->owner, $requirement->fresh(), $this->warehouse, [
            'quantity' => $quantity, 'purchase_order_line_id' => $purchaseOrderLineId,
        ]);
    }

    private function assertRefused(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail("Expected a validation refusal on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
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

    private function invoiceLine(PurchaseOrder $po, int $purchaseOrderLineId, string $status, string $quantity = '1.0000'): void
    {
        $invoiceId = DB::table('supplier_invoices')->insertGetId([
            'organization_id' => $this->organization->id, 'store_id' => $this->store->id, 'internal_number' => 'FF-T04-'.$status.'-'.$purchaseOrderLineId,
            'supplier_id' => $this->mifa->id, 'purchase_order_id' => $po->id, 'invoice_number' => 'INV-'.$status.'-'.$purchaseOrderLineId,
            'invoice_date' => '2026-12-26', 'currency_code' => $po->currency_code, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('supplier_invoice_lines')->insert([
            'organization_id' => $this->organization->id, 'supplier_invoice_id' => $invoiceId, 'position' => 1, 'cost_nature' => 'inventory',
            'product_variant_id' => $this->xlr->id, 'purchase_order_line_id' => $purchaseOrderLineId, 'description' => 'XLR',
            'quantity' => $quantity, 'unit_price_ht' => '10.0000', 'tax_rate_percent' => '20.0000',
            'line_ht' => '10.0000', 'line_tva' => '2.0000', 'line_ttc' => '12.0000', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
