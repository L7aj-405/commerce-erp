<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\DecidePurchaseOrderApprovalAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\CreateQuotationSupplierRequestAction;
use App\Actions\Quotations\RecordQuotationSupplierAvailabilityAction;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-03 T03 (R-03, D-A4, Q-03-1) — RT-03-04: submit, approval threshold, approve / reject, segregation of duties. */
class PurchaseOrderApprovalPur03Test extends QuotationTestCase
{
    private User $owner;

    private User $approver;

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
        $this->variant = $this->createProduct($this->organization, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '100.0000'])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();

        $this->approver = User::factory()->create();
        $this->addOrganizationMember($this->organization, $this->approver, ['procurement.view', 'procurement.approve'], roleName: 'Approbateur');
        $this->addStoreMember($this->store, $this->approver);
        $this->activate($this->approver, $this->organization, $this->store);
    }

    public function test_without_threshold_a_submitted_draft_is_ordered_at_once(): void
    {
        $po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('100'));

        $this->assertSame(PurchaseOrderStatus::Ordered, $po->status);
        $this->assertNotNull($po->ordered_at);
        $this->assertSame($this->owner->id, $po->submitted_by_user_id);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'purchase_order.ordered')->where('auditable_id', $po->id)->exists());
    }

    public function test_below_the_threshold_it_is_ordered_above_it_waits_for_approval(): void
    {
        $this->threshold('500');

        $this->assertSame(PurchaseOrderStatus::Ordered, app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('500'))->status);
        $pending = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('500.0001'));
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $pending->status);
        $this->assertNull($pending->ordered_at);
    }

    public function test_an_unpriced_order_needs_approval_when_a_threshold_is_set(): void
    {
        $this->threshold('1000');

        $this->assertSame(PurchaseOrderStatus::PendingApproval, app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft(null))->status);
    }

    public function test_another_user_approves_and_the_order_is_placed(): void
    {
        $this->threshold('10');
        $po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('100'));

        $po = app(DecidePurchaseOrderApprovalAction::class)->approve($this->approver, $po, $po->updated_at->toIso8601String());

        $this->assertSame(PurchaseOrderStatus::Ordered, $po->status);
        $this->assertSame($this->approver->id, $po->approved_by_user_id);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'purchase_order.approved')->where('auditable_id', $po->id)->exists());
        // A retried approval is a no-op.
        $this->assertSame(PurchaseOrderStatus::Ordered, app(DecidePurchaseOrderApprovalAction::class)->approve($this->approver, $po)->status);
    }

    public function test_self_approval_is_refused_even_for_the_owner(): void
    {
        $this->threshold('10');
        $po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('100'));

        $this->expectException(ValidationException::class);
        app(DecidePurchaseOrderApprovalAction::class)->approve($this->owner, $po);
    }

    public function test_approval_requires_the_permission(): void
    {
        $this->threshold('10');
        $po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('100'));
        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['procurement.view', 'procurement.manage'], roleName: 'Acheteur');
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);

        $this->expectException(HttpException::class);
        app(DecidePurchaseOrderApprovalAction::class)->approve($clerk, $po);
    }

    public function test_a_rejection_needs_a_reason_and_returns_the_order_to_draft(): void
    {
        $this->threshold('10');
        $po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft('100'));

        try {
            app(DecidePurchaseOrderApprovalAction::class)->reject($this->approver, $po, '  ');
            $this->fail('empty reason accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $po = app(DecidePurchaseOrderApprovalAction::class)->reject($this->approver, $po, 'Prix trop élevé');

        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);
        $this->assertSame('Prix trop élevé', $po->rejection_reason);
        // Approving after the rejection is refused; the buyer corrects and submits again.
        try {
            app(DecidePurchaseOrderApprovalAction::class)->approve($this->approver, $po);
            $this->fail('approval of a rejected order accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame(PurchaseOrderStatus::PendingApproval, app(SubmitPurchaseOrderAction::class)->execute($this->owner, $po)->status);
        $this->assertNull($po->refresh()->rejection_reason);
    }

    public function test_a_sales_driven_order_above_the_threshold_waits_and_its_requirement_is_ordered_only_on_approval(): void
    {
        $this->threshold('10');
        $requirement = $this->requirement('4');

        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)
            ->execute($this->owner, $this->organization, $this->supplier, [$requirement->id], ['unit_prices' => [$requirement->id => '50']]);

        $this->assertSame(PurchaseOrderStatus::PendingApproval, $po->status);
        $this->assertSame(SupplierProcurementStatus::SupplierConfirmed, $requirement->refresh()->status);

        app(DecidePurchaseOrderApprovalAction::class)->approve($this->approver, $po->refresh());
        $this->assertSame(SupplierProcurementStatus::Ordered, $requirement->refresh()->status);
    }

    public function test_a_sales_driven_order_below_the_threshold_is_unchanged(): void
    {
        $requirement = $this->requirement('4');

        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)
            ->execute($this->owner, $this->organization, $this->supplier, [$requirement->id], ['unit_prices' => [$requirement->id => '50']]);

        $this->assertSame(PurchaseOrderStatus::Ordered, $po->status);
        $this->assertSame(SupplierProcurementStatus::Ordered, $requirement->refresh()->status);
        $this->assertSame('200.0000', (string) $po->refresh()->total_ttc); // no VAT on the variant
    }

    public function test_the_http_routes(): void
    {
        $this->threshold('10');
        $po = $this->draft('100');
        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.submit', $po))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->approver)->post(route('procurement.purchase-orders.reject', $po), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->approver)->post(route('procurement.purchase-orders.approve', $po))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Ordered, $po->refresh()->status);
    }

    private function draft(?string $unitPrice): PurchaseOrder
    {
        return app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id,
            'lines' => [['product_variant_id' => $this->variant->id, 'demand_type' => 'stock', 'quantity' => '1', 'unit_price' => $unitPrice, 'tax_rate' => '0']],
        ]);
    }

    private function threshold(string $amount): void
    {
        DB::table('organizations')->where('id', $this->organization->id)->update(['purchase_approval_threshold' => $amount]);
    }

    private function requirement(string $quantity): SalesOrderProcurement
    {
        $quotation = $this->createQuotation($this->owner, $this->organization, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => $quantity]);
        $request = app(CreateQuotationSupplierRequestAction::class)->execute($this->owner, $quotation->fresh(), $line, ['supplier_id' => $this->supplier->id]);
        app(RecordQuotationSupplierAvailabilityAction::class)->execute($this->owner, $quotation->fresh(), $request, ['outcome' => 'available', 'confirmed_quantity' => $quantity]);
        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $this->issueQuotation($this->owner, $quotation, false)), ['warehouse_id' => $this->warehouse->id])['order'];

        return SalesOrderProcurement::query()->where('sales_order_id', $order->id)->sole();
    }
}
