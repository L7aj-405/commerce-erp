<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Promotions & Remises permissions.
 *
 *   promotions.view      see campaigns and their history  -> roles that already apply discounts
 *   promotions.manage    create / edit / duplicate / archive campaigns
 *   promotions.activate  activate, pause and schedule campaigns (price-affecting)
 *
 * manage + activate go to the system Owner and Admin roles only. Nothing else changes.
 */
return new class extends Migration
{
    private const KEYS = ['promotions.view', 'promotions.manage', 'promotions.activate'];

    public function up(): void
    {
        $provisioner = app(PermissionProvisioner::class);
        $provisioner->provisionKeysOrFail(self::KEYS);

        $ids = DB::table('permissions')->whereIn('key', self::KEYS)->pluck('id', 'key');

        DB::table('roles')->whereIn('slug', ['owner', 'admin'])->where('is_system', true)->orderBy('id')
            ->each(function (object $role) use ($ids) {
                foreach (self::KEYS as $key) {
                    DB::table('role_permission')->insertOrIgnore([
                        'organization_id' => $role->organization_id, 'role_id' => $role->id, 'permission_id' => $ids[$key],
                    ]);
                }
            });

        if (DB::table('permissions')->where('key', 'sales_orders.apply_discount')->exists()) {
            $provisioner->grantToHoldersOf('sales_orders.apply_discount', 'promotions.view');
        }
    }

    public function down(): void
    {
        // Retain the permissions and any custom assignment: a rollback must not silently change access control.
    }
};
