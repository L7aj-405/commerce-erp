<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\CreateQuotationSupplierRequestAction;
use App\Actions\Quotations\RecordQuotationSupplierAvailabilityAction;
use App\Actions\Settings\UpdateOrganizationPoliciesAction;
use App\Enums\PurchaseOrderLineDemandType;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrderProcurement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Policies\PolicyResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\QuotationTestCase;

/** PUR-03 T01: demand types on purchase-order lines, approval / invoice policies and the new permissions. */
class PurchaseOrderDemandSchemaPur03Test extends QuotationTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
    }

    public function test_existing_sales_driven_lines_default_to_the_sales_order_demand_type(): void
    {
        $organization = $this->createOrganization($this->owner);
        $store = $this->createStore($organization, $this->owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '100.0000'])->variants->firstOrFail();
        $this->activate($this->owner, $organization, $store);
        $supplier = new Supplier;
        $supplier->organization_id = $organization->id;
        $supplier->name = 'MIFA';
        $supplier->active = true;
        $supplier->save();

        $quotation = $this->createQuotation($this->owner, $organization, $store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $variant, ['quantity' => '2']);
        $request = app(CreateQuotationSupplierRequestAction::class)->execute($this->owner, $quotation->fresh(), $line, ['supplier_id' => $supplier->id]);
        app(RecordQuotationSupplierAvailabilityAction::class)->execute($this->owner, $quotation->fresh(), $request, ['outcome' => 'available', 'confirmed_quantity' => '2']);
        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $this->issueQuotation($this->owner, $quotation, false)), ['warehouse_id' => $warehouse->id])['order'];
        $requirement = SalesOrderProcurement::query()->where('sales_order_id', $order->id)->sole();

        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->execute($this->owner, $organization, $supplier, [$requirement->id]);

        $poLine = PurchaseOrderLine::query()->where('purchase_order_id', $po->id)->sole();
        $this->assertSame(PurchaseOrderLineDemandType::SalesOrder, $poLine->demand_type);
        $this->assertTrue($poLine->isForSalesOrder());
        $this->assertSame('0.0000', (string) $poLine->discount_rate);
        $this->assertNull($po->fresh()->total_ttc);
    }

    public function test_the_schema_accepts_a_stock_line_without_sales_links(): void
    {
        $organization = $this->createOrganization($this->owner);
        $store = $this->createStore($organization, $this->owner);
        $variant = $this->createProduct($organization, 'Câble', 'CAB-1')->variants->firstOrFail();
        $supplier = new Supplier;
        $supplier->organization_id = $organization->id;
        $supplier->name = 'MIFA';
        $supplier->active = true;
        $supplier->save();
        $supplierId = $supplier->id;
        $poId = DB::table('purchase_orders')->insertGetId([
            'organization_id' => $organization->id, 'store_id' => $store->id, 'supplier_id' => $supplierId, 'purchase_order_number' => 'BCF-T01',
            'status' => PurchaseOrderStatus::Draft->value, 'currency_code' => 'MAD', 'order_date' => '2026-12-27', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $lineId = DB::table('purchase_order_lines')->insertGetId([
            'organization_id' => $organization->id, 'purchase_order_id' => $poId, 'demand_type' => 'stock', 'position' => 1,
            'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'received_quantity' => '0', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $line = PurchaseOrderLine::query()->findOrFail($lineId);
        $this->assertSame(PurchaseOrderLineDemandType::Stock, $line->demand_type);
        $this->assertFalse($line->isForSalesOrder());
        $this->assertFalse($line->demand_type->reserves());
        $this->assertNull($line->sales_order_id);
    }

    public function test_approval_threshold_and_supplier_invoice_policies_resolve_with_their_fallbacks(): void
    {
        $organization = $this->createOrganization($this->owner);
        $this->activate($this->owner, $organization, $this->createStore($organization, $this->owner));
        $resolver = app(PolicyResolver::class);
        config(['supplier_invoices.enabled' => true]);

        $this->assertNull($resolver->purchaseApprovalThreshold($organization));
        $this->assertTrue($resolver->supplierInvoicesEnabled($organization));

        app(UpdateOrganizationPoliciesAction::class)->execute($this->owner, $organization, ['purchase_approval_threshold' => '5000', 'supplier_invoices_enabled' => false], 'PUR-03 settings');
        $organization->refresh();

        $this->assertSame('5000.0000', $resolver->purchaseApprovalThreshold($organization));
        $this->assertFalse($resolver->supplierInvoicesEnabled($organization));
        $this->assertSame(2, DB::table('audit_logs')->where('auditable_id', $organization->id)
            ->where(fn ($query) => $query->where('new_values', 'like', '%purchase_approval_threshold%')->orWhere('new_values', 'like', '%supplier_invoices_enabled%'))
            ->count());
    }

    public function test_a_negative_or_badly_formatted_threshold_is_refused(): void
    {
        $organization = $this->createOrganization($this->owner);
        $this->activate($this->owner, $organization, $this->createStore($organization, $this->owner));

        $this->expectException(ValidationException::class);
        app(UpdateOrganizationPoliciesAction::class)->execute($this->owner, $organization, ['purchase_approval_threshold' => '-1'], 'PUR-03 settings');
    }

    public function test_pending_approval_is_neither_editable_nor_receivable_but_counts_as_committed(): void
    {
        $this->assertFalse(PurchaseOrderStatus::PendingApproval->isEditable());
        $this->assertFalse(PurchaseOrderStatus::PendingApproval->isReceivable());
        $this->assertTrue(PurchaseOrderStatus::PendingApproval->isActive());
        $this->assertTrue(PurchaseOrderStatus::Draft->isEditable());
    }

    public function test_new_procurement_permissions_are_declared(): void
    {
        $permissions = array_keys(config('platform.permissions'));

        foreach (['procurement.orders.create', 'procurement.approve', 'procurement.replenishment.manage'] as $key) {
            $this->assertContains($key, $permissions);
        }
        $this->assertNotContains('procurement.approve', config('platform.default_roles.admin.permissions'));
        $this->assertContains('procurement.orders.create', config('platform.default_roles.admin.permissions'));
    }
}
