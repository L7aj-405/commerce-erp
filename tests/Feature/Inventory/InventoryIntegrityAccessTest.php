<?php

namespace Tests\Feature\Inventory;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use App\Services\Inventory\Integrity\InventoryReconciliationService;
use App\Services\RolePermissionService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\InventoryIntegrityTestCase;

/**
 * Access boundaries. The ERP has no per-member or per-role warehouse
 * restriction: inventory permissions cover every warehouse of the organization,
 * and nothing outside it.
 */
class InventoryIntegrityAccessTest extends InventoryIntegrityTestCase
{
    private const URL = '/settings/maintenance/inventory-integrity';

    private const KEYS = ['inventory.integrity.apply', 'inventory.integrity.history', 'inventory.integrity.preview', 'inventory.integrity.view'];

    private const ALL = ['inventory.integrity.view', 'inventory.integrity.preview', 'inventory.integrity.apply', 'inventory.integrity.history'];

    /** @return array<string, list<string>> role slug => integrity permissions */
    private function grants(Organization $organization): array
    {
        return DB::table('role_permission as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('roles as r', 'r.id', '=', 'rp.role_id')->where('rp.organization_id', $organization->id)
            ->where('p.key', 'like', 'inventory.integrity.%')->orderBy('p.key')->get(['r.slug', 'p.key'])
            ->groupBy('slug')->map(fn ($rows) => $rows->pluck('key')->all())->all();
    }

    public function test_a_new_organization_gives_all_four_permissions_to_its_owner_only(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'Brand new');

        $this->assertSame(['owner' => self::KEYS], $this->grants($organization));
        foreach (self::KEYS as $permission) {
            $this->assertTrue($owner->hasPermission($organization, $permission), $permission);
        }
    }

    public function test_the_migration_grants_existing_organizations_owners_only_and_can_run_twice(): void
    {
        $ids = DB::table('permissions')->whereIn('key', self::KEYS)->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        $others = DB::table('role_permission')->count();
        $migration = require database_path('migrations/2026_12_03_000002_provision_inventory_integrity_permissions.php');

        $migration->up();
        $migration->up();

        $this->assertSame(['owner' => self::KEYS], $this->grants($this->org));
        $this->assertSame($others + 4 * DB::table('roles')->where('slug', 'owner')->where('is_system', true)->count(), DB::table('role_permission')->count());
        $this->assertTrue($this->owner->fresh()->hasPermission($this->org, 'inventory.integrity.apply'));
    }

    public function test_the_owner_can_assign_the_permissions_to_a_custom_role(): void
    {
        $role = $this->createRole($this->org, [], 'Stock controller');

        app(RolePermissionService::class)->sync($this->owner, $role, Permission::query()->whereIn('key', self::ALL)->get());

        $this->assertSame(self::KEYS, $this->grants($this->org)[$role->slug]);
    }

    public function test_a_custom_role_covers_every_warehouse_of_its_organization_and_none_outside(): void
    {
        $depot = $this->createWarehouse($this->org, 'Depot');
        $here = $this->stocked('HERE', '1.0000');
        $this->strand($here);
        $there = $this->stocked('THERE', '1.0000', $depot);
        DB::table('inventory_balances')->where('product_variant_id', $there->id)->update(['reserved' => '1.0000']);

        $foreigner = User::factory()->create();
        $other = $this->createOrganization($foreigner, 'Other');
        $foreignWarehouse = $this->createWarehouse($other, 'Foreign');
        $controller = $this->member(self::ALL);

        $this->actingAs($controller)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('summary.total', 2)->has('warehouses', 2));
        $this->get(self::URL."?warehouse={$depot->id}")->assertInertia(fn (Assert $page) => $page->where('summary.total', 1)->where('anomalies.data.0.sku', 'THERE'));
        $this->get(self::URL."?warehouse={$foreignWarehouse->id}")->assertNotFound();
        $this->getJson(self::URL."/records?warehouse_id={$foreignWarehouse->id}&product_variant_id={$here->id}")->assertUnprocessable();

        // Correcting one warehouse's record leaves the other warehouse untouched.
        $item = app(InventoryIntegrityScanner::class)->scan($this->org->id, $depot->id)->first();
        app(InventoryReconciliationService::class)->apply($controller, $this->org, [['key' => $item['key'], 'fingerprint' => $item['fingerprint']]], 'Counted depot');
        $this->assertStock($there, '1.0000', '0.0000', $depot);
        $this->assertStock($here, '1.0000', '1.0000');
    }

    public function test_releasing_an_orphan_without_the_release_permission_is_a_clear_refusal(): void
    {
        $variant = $this->stocked('ORPHAN', '1.0000');
        $this->hold($variant, '1.0000', SalesOrderProcurement::class, 999999);
        $actor = $this->member(self::ALL);
        $service = app(InventoryReconciliationService::class);
        $anomaly = app(InventoryIntegrityScanner::class)->scan($this->org->id)->sole();

        $preview = $service->preview($actor, $this->org, [$anomaly['key']]);
        $this->assertNull($preview[0]['repair']);
        $this->assertSame('release_permission_required', $preview[0]['blockers'][0]['code']);

        $result = $service->apply($actor, $this->org, [['key' => $anomaly['key'], 'fingerprint' => $anomaly['fingerprint']]], 'Counted');
        $this->assertSame(['refused', 'not_repairable'], [$result[0]['status'], $result[0]['code']]);
        $this->assertSame('release_permission_required', $result[0]['blockers'][0]['code']);
        $this->assertStock($variant, '1.0000', '1.0000');
        $this->assertDatabaseMissing('audit_logs', ['event' => 'inventory.reservation.orphan_released']);
    }
}
