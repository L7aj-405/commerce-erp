<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * INV-02 T01: `inventory.periods.view` (history, reconciliation, comparison, snapshots), `inventory.periods.close` and
 * `inventory.periods.reopen` (mandatory reason, audited). Valuation figures stay gated by `inventory.valuation.view`. Owner and
 * Admin get the three; other roles are granted explicitly.
 */
return new class extends Migration
{
    private const KEYS = ['inventory.periods.view', 'inventory.periods.close', 'inventory.periods.reopen'];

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
