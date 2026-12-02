<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds `sales_orders.assign_customer` (identify the customer of a confirmed anonymous order) and
 * grants it to the system Owner role only. No other role changes; no business data is touched.
 */
return new class extends Migration
{
    private const KEY = 'sales_orders.assign_customer';

    public function up(): void
    {
        app(PermissionProvisioner::class)->provisionKeysOrFail([self::KEY]);
        $permissionId = DB::table('permissions')->where('key', self::KEY)->value('id');

        DB::table('roles')->where('slug', 'owner')->where('is_system', true)->orderBy('id')
            ->each(function (object $role) use ($permissionId) {
                DB::table('role_permission')->insertOrIgnore([
                    'organization_id' => $role->organization_id, 'role_id' => $role->id, 'permission_id' => $permissionId,
                ]);
            });
    }

    public function down(): void
    {
        // Retain the permission and any custom assignment: a rollback must not silently change access control.
    }
};
