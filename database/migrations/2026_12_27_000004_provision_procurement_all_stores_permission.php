<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUR-03 T06 (D-A2): `procurement.all_stores` — purchasing documents (purchase orders, purchase requests) of every store
 * are visible to the holder; without it, lists and details are limited to the stores the user is a member of. Acting on a
 * document (submit, approve, receive, convert) still needs membership of its store (unchanged).
 *
 * Owner and Admin (system roles) get it, matching their organisation-wide role; other roles are store-scoped by default.
 */
return new class extends Migration
{
    private const KEY = 'procurement.all_stores';

    public function up(): void
    {
        app(PermissionProvisioner::class)->provisionKeysOrFail([self::KEY]);
        $permissionId = DB::table('permissions')->where('key', self::KEY)->value('id');

        DB::table('roles')->whereIn('slug', ['owner', 'admin'])->where('is_system', true)->orderBy('id')
            ->each(function (object $role) use ($permissionId) {
                DB::table('role_permission')->insertOrIgnore([
                    'organization_id' => $role->organization_id, 'role_id' => $role->id, 'permission_id' => $permissionId,
                ]);
            });
    }

    public function down(): void
    {
        // Retain the permission and any assignment: a rollback must not silently change access control.
    }
};
