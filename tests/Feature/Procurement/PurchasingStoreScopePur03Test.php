<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\QuotationTestCase;

/** PUR-03 T06 (D-A2, P-15) — RT-03-08: purchase orders are store-scoped unless the role holds procurement.all_stores. */
class PurchasingStoreScopePur03Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $main;

    private Store $annex;

    private PurchaseOrder $annexOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->main = $this->createStore($this->organization, $this->owner);
        $this->annex = $this->createStore($this->organization, $this->owner, 'Annexe');
        $variant = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();

        $this->activate($this->owner, $this->organization, $this->annex);
        $this->annexOrder = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->annex->id, 'supplier_id' => $supplier->id,
            'lines' => [['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '1']],
        ]);
    }

    public function test_a_buyer_of_another_store_neither_lists_nor_opens_the_order(): void
    {
        $buyer = $this->member(['procurement.view', 'procurement.manage']);

        $this->actingAs($buyer)->get(route('procurement.purchase-orders.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('purchaseOrders.total', 0));
        $this->actingAs($buyer)->get(route('procurement.purchase-orders.show', $this->annexOrder))->assertForbidden();
    }

    public function test_organisation_wide_access_lists_and_opens_every_store(): void
    {
        $buyer = $this->member(['procurement.view', 'procurement.all_stores']);

        $this->actingAs($buyer)->get(route('procurement.purchase-orders.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('purchaseOrders.total', 1));
        $this->actingAs($buyer)->get(route('procurement.purchase-orders.show', $this->annexOrder))->assertOk();
    }

    public function test_the_migration_grants_owner_and_admin_system_roles(): void
    {
        $permissionId = DB::table('permissions')->where('key', 'procurement.all_stores')->value('id');
        $this->assertNotNull($permissionId);
        $this->assertTrue($this->owner->hasPermission($this->organization, 'procurement.all_stores'));
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Acheteur '.count($permissions));
        $this->addStoreMember($this->main, $user);
        $this->activate($user, $this->organization, $this->main);

        return $user;
    }
}
