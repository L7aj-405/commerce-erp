<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * INV-01 T01 (D-C7): `inventory.counts.view`, `.manage` (create, scope, start, submit, recount, cancel, close), `.count`
 * (record and void own entries), `.approve` (never a counter of the line) and `.post`. Owner and Admin (system roles) get
 * the five; other roles are granted explicitly.
 */
return new class extends Migration
{
    private const KEYS = ['inventory.counts.view', 'inventory.counts.manage', 'inventory.counts.count', 'inventory.counts.approve', 'inventory.counts.post'];

    public function up(): void
    {
        app(PermissionProvisioner::class)->provisionKeysOrFail(self::KEYS);
        $permissionIds = DB::table('permissions')->whereIn('key', self::KEYS)->pluck('id');

        DB::table('roles')->whereIn('slug', ['owner', 'admin'])->where('is_system', true)->orderBy('id')
            ->each(function (object $role) use ($permissionIds) {
                foreach ($permissionIds as $permissionId) {
                    DB::table('role_permission')->insertOrIgnore([
                        'organization_id' => $role->organization_id, 'role_id' => $role->id, 'permission_id' => $permissionId,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Retain the permissions and any assignment: a rollback must not silently change access control.
    }
};
