<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\CreateQuotationSupplierRequestAction;
use App\Actions\Quotations\RecordQuotationSupplierAvailabilityAction;
use App\Enums\SupplierProcurementStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use Carbon\CarbonImmutable;
use Tests\Support\QuotationTestCase;

/** PUR-03 T08 (A-11, D-B2): a sales line covered by several suppliers together derives one requirement per supplier. */
class MultiSupplierDerivationPur03Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $xlr;

    private Supplier $mifa;

    private Supplier $sono;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->xlr = $this->createProduct($this->organization, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '100.0000'])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->mifa = $this->supplier('MIFA');
        $this->sono = $this->supplier('SONO');
    }

    public function test_a_6_plus_4_split_derives_two_requirements_and_each_supplier_is_orderable(): void
    {
        $order = $this->order('10', ['6', '4']);

        $requirements = SalesOrderProcurement::query()->where('sales_order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(2, $requirements);
        $this->assertEqualsCanonicalizing(
            [[$this->mifa->id, '6.0000'], [$this->sono->id, '4.0000']],
            $requirements->map(fn ($r) => [(int) $r->supplier_id, (string) $r->quantity])->all()
        );
        $this->assertTrue($requirements->every(fn ($r) => $r->status === SupplierProcurementStatus::SupplierConfirmed));

        $plan = app(SalesOrderProcurementPlanner::class)->plan($order->fresh());
        $line = collect($plan['lines'])->firstWhere('product_variant_id', $this->xlr->id);
        $this->assertSame(SalesOrderProcurementPlanner::REQUIRED, $line['state']);
        $this->assertSame('0.0000', $line['uncovered_quantity']);
        $this->assertCount(2, $plan['summary']['suppliers']);

        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $order->fresh(), $this->sono);
        $this->assertSame('4.0000', (string) $po->lines->sole()->quantity);
        $this->assertSame($this->sono->id, $po->supplier_id);
    }

    public function test_a_split_that_still_falls_short_derives_nothing(): void
    {
        $order = $this->order('10', ['6', '3']);

        $this->assertSame(0, SalesOrderProcurement::query()->where('sales_order_id', $order->id)->count());
        $line = collect(app(SalesOrderProcurementPlanner::class)->plan($order->fresh())['lines'])->firstWhere('product_variant_id', $this->xlr->id);
        $this->assertSame(SalesOrderProcurementPlanner::UNRESOLVED, $line['state']);
    }

    /** @param list<string> $confirmations confirmed quantity per supplier (MIFA, SONO) */
    private function order(string $quantity, array $confirmations): SalesOrder
    {
        $quotation = $this->createQuotation($this->owner, $this->organization, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->xlr, ['quantity' => $quantity]);
        foreach ([$this->mifa, $this->sono] as $index => $supplier) {
            $this->confirm($quotation, $line, $supplier, $confirmations[$index]);
        }

        return app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $this->issueQuotation($this->owner, $quotation->fresh(), true)), ['warehouse_id' => $this->warehouse->id])['order'];
    }

    private function confirm(Quotation $quotation, QuotationLine $line, Supplier $supplier, string $confirmed): void
    {
        $request = app(CreateQuotationSupplierRequestAction::class)->execute($this->owner, $quotation->fresh(), $line, ['supplier_id' => $supplier->id]);
        app(RecordQuotationSupplierAvailabilityAction::class)->execute($this->owner, $quotation->fresh(), $request, ['outcome' => 'available', 'confirmed_quantity' => $confirmed]);
    }

    private function supplier(string $name): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => $name, 'active' => true])->save();

        return $supplier;
    }
}
