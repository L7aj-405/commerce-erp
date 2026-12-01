<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds `payments.correct` (fix the method, account or reference of a mis-keyed payment) and grants it
 * to the system Owner role only. It implies neither `payments.reverse` nor `payments.refund`.
 */
return new class extends Migration
{
    private const KEY = 'payments.correct';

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
