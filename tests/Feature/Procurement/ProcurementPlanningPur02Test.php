<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Enums\SupplierProcurementStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\QuotationTestCase;

/** PUR-02 P-22 / A-07 (RT-30, RT-31): partial requirements stay orderable; the page says why ordering is unavailable. */
class ProcurementPlanningPur02Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $variant;

    private Supplier $mifa;

    private Supplier $other;

    private SalesOrder $order;

    private SalesOrderLine $line;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $this->variant = $this->createProduct($this->organization, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '100.0000', 'tax_rate_id' => $tax->id])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->mifa = $this->supplier('MIFA');
        $this->other = $this->supplier('Autre fournisseur');

        // No internal stock: the 10 units are all missing.
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store, null);
        $this->line = $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => '10']);
        $this->order = $order->fresh();
    }

    public function test_a_requirement_smaller_than_the_shortage_is_orderable_with_the_residue_shown(): void
    {
        $requirement = $this->raise($this->mifa, '4');

        $line = $this->planLine();
        $this->assertSame(SalesOrderProcurementPlanner::REQUIRED, $line['state']);
        $this->assertSame('4.0000', $line['remaining_to_order']);
        $this->assertSame('6.0000', $line['uncovered_quantity']);
        $this->assertSame('6.0000', $line['complementary_quantity']);
        $this->assertNull($line['order_unavailable_reason']);
        $this->assertSame([$requirement->id], $this->plan()['summary']['suppliers'][0]['requirement_ids']);
        $this->assertTrue($this->plan()['summary']['ready_for_ordering']);
        $this->assertFalse($this->plan()['summary']['confirmation_ready']);

        $purchaseOrder = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $this->order->fresh(), $this->mifa);
        $this->assertSame('4.0000', $purchaseOrder->lines->sole()->quantity);

        $line = $this->planLine();
        $this->assertSame(SalesOrderProcurementPlanner::UNRESOLVED, $line['state']);
        $this->assertSame('quantity_below_shortage', $line['order_unavailable_reason']);
        $this->assertSame('6.0000', $line['complementary_quantity']);
    }

    public function test_a_complementary_requirement_covers_only_the_residue_and_may_use_another_supplier(): void
    {
        $first = $this->raise($this->mifa, '4');

        $this->assertRefused('quantity', fn () => $this->raise($this->other, '6.0001'));
        $second = $this->raise($this->other, '6');

        $line = $this->planLine();
        $this->assertSame('10.0000', $line['procurement_quantity']);
        $this->assertSame('0.0000', $line['uncovered_quantity']);
        $this->assertSame(
            [[$this->mifa->id, [$first->id]], [$this->other->id, [$second->id]]],
            array_map(fn (array $group) => [$group['supplier']['id'], $group['requirement_ids']], $this->plan()['summary']['suppliers']),
        );
        // Nothing is left: no third requirement.
        $this->assertRefused('line', fn () => $this->raise($this->other, '1'));

        app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $this->order->fresh(), $this->mifa);
        // The second supplier keeps its own button once the first is ordered.
        $line = $this->planLine();
        $this->assertSame(SalesOrderProcurementPlanner::REQUIRED, $line['state']);
        $this->assertSame($this->other->id, $line['supplier']['id']);
        $this->assertSame([$this->other->id], array_column(array_column($this->plan()['summary']['suppliers'], 'supplier'), 'id'));

        app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $this->order->fresh(), $this->other);
        $this->assertSame(SalesOrderProcurementPlanner::ORDERED, $this->planLine()['state']);
        $this->assertSame('already_ordered', $this->planLine()['order_unavailable_reason']);
    }

    public function test_no_complementary_requirement_beside_an_awaited_supplier_answer(): void
    {
        $requirement = $this->raise($this->mifa, '4');
        $requirement->status = SupplierProcurementStatus::PendingSupplier;
        $requirement->save();

        $line = $this->planLine();
        $this->assertSame('supplier_pending', $line['order_unavailable_reason']);
        $this->assertSame('0.0000', $line['complementary_quantity']);
        $this->assertRefused('line', fn () => $this->raise($this->other, '2'));
        $this->assertSame(1, SalesOrderProcurement::query()->count());
    }

    public function test_the_order_page_says_why_the_purchase_order_cannot_be_created(): void
    {
        $this->raise($this->mifa, '4');

        $this->actingAs($this->owner)->get(route('sales.orders.show', $this->order))
            ->assertInertia(fn (Assert $page) => $page
                ->where('procurementPlan.create_blocked_reason', null)
                ->where('procurementPlan.can.createPurchaseOrder', true)
                ->where('procurementPlan.lines.0.state', SalesOrderProcurementPlanner::REQUIRED)
                ->where('procurementPlan.lines.0.uncovered_quantity', '6.0000'));

        $seller = User::factory()->create();
        $this->addOrganizationMember($this->organization, $seller, ['sales_orders.view']);
        $this->addStoreMember($this->store, $seller);
        $this->activate($seller, $this->organization, $this->store);

        $this->actingAs($seller)->get(route('sales.orders.show', $this->order))
            ->assertInertia(fn (Assert $page) => $page
                ->where('procurementPlan.create_blocked_reason', 'missing_permission')
                ->where('procurementPlan.can.createPurchaseOrder', false));
    }

    private function raise(Supplier $supplier, string $quantity): SalesOrderProcurement
    {
        return app(CreateProcurementAction::class)->execute($this->owner, $this->order->fresh(), $this->line->fresh(), $supplier, ['quantity' => $quantity]);
    }

    /** @return array{summary: array<string, mixed>, lines: list<array<string, mixed>>} */
    private function plan(): array
    {
        return app(SalesOrderProcurementPlanner::class)->plan($this->order->fresh());
    }

    /** @return array<string, mixed> */
    private function planLine(): array
    {
        return $this->plan()['lines'][0];
    }

    private function assertRefused(string $field, callable $callback): void
    {
        try {
            $callback();
            $this->fail('The requirement must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function supplier(string $name): Supplier
    {
        $supplier = new Supplier;
        $supplier->organization_id = $this->organization->id;
        $supplier->name = $name;
        $supplier->active = true;
        $supplier->save();

        return $supplier;
    }
}
