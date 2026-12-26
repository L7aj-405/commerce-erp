<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUR-06 T01: `inventory.valuation.view` (valuation report, unvalued worklist, valuation exports),
 * `inventory.valuation.declare` (prepare, cancel and reverse opening valuations) and `inventory.valuation.approve`
 * (approve an opening valuation; never the preparer). Cost figures on products and in the movement journal stay gated by
 * the existing `product_cost.view`. Owner and Admin (system roles) get the three; other roles are granted explicitly.
 */
return new class extends Migration
{
    private const KEYS = ['inventory.valuation.view', 'inventory.valuation.declare', 'inventory.valuation.approve'];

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
