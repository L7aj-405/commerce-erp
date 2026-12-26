<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CancelPurchaseRequestAction;
use App\Actions\Procurement\ConvertPurchaseRequestAction;
use App\Actions\Procurement\CreatePurchaseRequestAction;
use App\Actions\Procurement\DeleteReplenishmentRuleAction;
use App\Actions\Procurement\SaveReplenishmentRuleAction;
use App\Actions\Procurement\UpdatePurchaseOrderDraftAction;
use App\Enums\PurchaseOrderLineDemandType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseRequestStatus;
use App\Models\InventoryReplenishmentRule;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Replenishment\ReplenishmentPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-03 T05 (R-04, R-05, Q-03-2) — RT-03-07: min / max rules, proposals, purchase requests and their conversion. */
class ReplenishmentPur03Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $mifa;

    private Supplier $sono;

    private ProductVariant $cable;

    private ProductVariant $jack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->jack = $this->createProduct($this->organization, 'Jack', 'JCK-1')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->mifa = $this->supplier('MIFA');
        $this->sono = $this->supplier('SONO');
    }

    public function test_rules_are_validated_and_unique_per_warehouse_and_variant(): void
    {
        $this->rule($this->cable, '5', '20');

        foreach ([
            [['min_quantity' => '-1'], 'min_quantity'],
            [['min_quantity' => '10', 'max_quantity' => '5'], 'max_quantity'],
            [[], 'product_variant_id'], // duplicate
        ] as [$override, $key]) {
            try {
                app(SaveReplenishmentRuleAction::class)->execute($this->owner, $this->organization, array_replace([
                    'warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->cable->id, 'min_quantity' => '1', 'max_quantity' => '2',
                ], $override));
                $this->fail("{$key} accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }
        $this->assertTrue(DB::table('audit_logs')->where('event', 'replenishment_rule.created')->exists());
    }

    public function test_the_planner_tops_up_to_max_when_available_plus_incoming_is_below_min(): void
    {
        $this->stock($this->cable, '3');
        $rule = $this->rule($this->cable, '5', '20', $this->mifa);
        $this->rule($this->jack, '0', '10'); // available 0 is not below min 0

        $proposals = app(ReplenishmentPlanner::class)->proposals($this->organization);

        $this->assertCount(1, $proposals);
        $this->assertSame($rule->id, $proposals[0]['rule_id']);
        $this->assertSame('3.0000', $proposals[0]['available']);
        $this->assertSame('17.0000', $proposals[0]['suggested_quantity']);
        $this->assertSame($this->mifa->id, $proposals[0]['supplier']['id']);
    }

    public function test_accepting_a_proposal_twice_creates_one_demand_and_converting_twice_one_purchase_order_line(): void
    {
        $rule = $this->rule($this->cable, '5', '20', $this->mifa);
        $request = $this->request([['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '20', 'suggested_supplier_id' => $this->mifa->id, 'replenishment_rule_id' => $rule->id]]);

        // The open request counts as incoming: no proposal any more, and a second acceptance is refused.
        $this->assertCount(0, app(ReplenishmentPlanner::class)->proposals($this->organization));
        try {
            $this->request([['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '20', 'replenishment_rule_id' => $rule->id]]);
            $this->fail('second acceptance accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.replenishment_rule_id', $e->errors());
        }

        $created = app(ConvertPurchaseRequestAction::class)->execute($this->owner, $request);
        $again = app(ConvertPurchaseRequestAction::class)->execute($this->owner, $request->refresh());

        $this->assertCount(1, $created);
        $this->assertCount(0, $again);
        $po = $created->first();
        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);
        $this->assertSame(PurchaseOrderLineDemandType::Stock, $po->lines->sole()->demand_type);
        $this->assertSame(PurchaseRequestStatus::Converted, $request->refresh()->status);
        $this->assertSame(1, DB::table('purchase_order_lines')->where('organization_id', $this->organization->id)->count());
        // Still incoming through the open purchase-order line.
        $this->assertCount(0, app(ReplenishmentPlanner::class)->proposals($this->organization));
    }

    public function test_conversion_splits_by_supplier_and_needs_a_supplier_on_every_line(): void
    {
        $request = $this->request([
            ['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '2', 'suggested_supplier_id' => $this->mifa->id],
            ['product_variant_id' => $this->jack->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '3'],
        ]);
        try {
            app(ConvertPurchaseRequestAction::class)->execute($this->owner, $request);
            $this->fail('line without supplier converted');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $jackLine = $request->lines->firstWhere('product_variant_id', $this->jack->id);

        $created = app(ConvertPurchaseRequestAction::class)->execute($this->owner, $request->refresh(), ['suppliers' => [$jackLine->id => $this->sono->id]]);

        $this->assertCount(2, $created);
        $this->assertEqualsCanonicalizing([$this->mifa->id, $this->sono->id], $created->pluck('supplier_id')->all());
    }

    public function test_removing_a_converted_line_from_the_draft_reopens_the_request(): void
    {
        $request = $this->request([
            ['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '2', 'suggested_supplier_id' => $this->mifa->id],
            ['product_variant_id' => $this->jack->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '3', 'suggested_supplier_id' => $this->mifa->id],
        ]);
        $po = app(ConvertPurchaseRequestAction::class)->execute($this->owner, $request)->sole();
        $keep = $po->lines->firstWhere('product_variant_id', $this->cable->id);

        app(UpdatePurchaseOrderDraftAction::class)->execute($this->owner, $po, ['supplier_id' => $this->mifa->id, 'lines' => [
            ['id' => $keep->id, 'product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '2'],
        ]]);

        $this->assertSame(PurchaseRequestStatus::Open, $request->refresh()->status);
        $this->assertNull($request->lines()->where('product_variant_id', $this->jack->id)->value('purchase_order_line_id'));
    }

    public function test_cancel_only_before_conversion_and_rule_delete_deactivates_a_used_rule(): void
    {
        $rule = $this->rule($this->cable, '5', '20', $this->mifa);
        $request = $this->request([['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '1', 'replenishment_rule_id' => $rule->id]]);

        $this->assertSame(PurchaseRequestStatus::Cancelled, app(CancelPurchaseRequestAction::class)->execute($this->owner, $request, 'Doublon')->status);
        $this->assertFalse(app(DeleteReplenishmentRuleAction::class)->execute($this->owner, $rule));
        $this->assertFalse($rule->refresh()->active);

        $unused = $this->rule($this->jack, '1', '2');
        $this->assertTrue(app(DeleteReplenishmentRuleAction::class)->execute($this->owner, $unused));
        $this->assertNull(InventoryReplenishmentRule::query()->find($unused->id));
    }

    public function test_permissions(): void
    {
        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->organization, $viewer, ['procurement.view', 'procurement.manage'], roleName: 'Lecteur');
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->organization, $this->store);

        $this->actingAs($viewer)->get(route('procurement.replenishment.index'))->assertForbidden();
        $this->expectException(HttpException::class);
        app(SaveReplenishmentRuleAction::class)->execute($viewer, $this->organization, ['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->cable->id, 'min_quantity' => '1', 'max_quantity' => '2']);
    }

    public function test_the_pages_render(): void
    {
        $this->rule($this->cable, '5', '20', $this->mifa);
        $this->actingAs($this->owner)->get(route('procurement.replenishment.index'))->assertOk();
        $request = $this->request([['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '1', 'suggested_supplier_id' => $this->mifa->id]]);
        $this->actingAs($this->owner)->get(route('procurement.purchase-requests.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('procurement.purchase-requests.show', $request))->assertOk();
        $this->actingAs($this->owner)->post(route('procurement.purchase-requests.convert', $request))->assertRedirect();
        $this->assertSame(1, PurchaseOrder::query()->where('organization_id', $this->organization->id)->count());
    }

    private function rule(ProductVariant $variant, string $min, string $max, ?Supplier $supplier = null): InventoryReplenishmentRule
    {
        return app(SaveReplenishmentRuleAction::class)->execute($this->owner, $this->organization, [
            'warehouse_id' => $this->warehouse->id, 'product_variant_id' => $variant->id, 'min_quantity' => $min, 'max_quantity' => $max,
            'preferred_supplier_id' => $supplier?->id,
        ]);
    }

    /** @param list<array<string, mixed>> $lines */
    private function request(array $lines): PurchaseRequest
    {
        return app(CreatePurchaseRequestAction::class)->execute($this->owner, $this->organization, ['store_id' => $this->store->id, 'source' => 'reorder', 'lines' => $lines]);
    }

    private function stock(ProductVariant $variant, string $quantity): void
    {
        DB::table('inventory_balances')->insert(['organization_id' => $this->organization->id, 'warehouse_id' => $this->warehouse->id,
            'product_variant_id' => $variant->id, 'on_hand' => $quantity, 'reserved' => '0', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function supplier(string $name): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => $name, 'active' => true])->save();

        return $supplier;
    }
}
