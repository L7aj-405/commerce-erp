<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Inventory Integrity Center permissions and grants them to the system
 * Owner role only. No other role changes.
 */
return new class extends Migration
{
    private const KEYS = [
        'inventory.integrity.view', 'inventory.integrity.preview',
        'inventory.integrity.apply', 'inventory.integrity.history',
    ];

    public function up(): void
    {
        app(PermissionProvisioner::class)->provisionKeysOrFail(self::KEYS);
        $permissionIds = DB::table('permissions')->whereIn('key', self::KEYS)->pluck('id');

        DB::table('roles')->where('slug', 'owner')->where('is_system', true)->orderBy('id')
            ->each(function (object $role) use ($permissionIds) {
                DB::table('role_permission')->insertOrIgnore($permissionIds->map(fn ($id) => [
                    'organization_id' => $role->organization_id, 'role_id' => $role->id, 'permission_id' => $id,
                ])->all());
            });
    }

    public function down(): void
    {
        // Retain the permissions and any custom assignments: a rollback must not
        // silently change access control.
    }
};
