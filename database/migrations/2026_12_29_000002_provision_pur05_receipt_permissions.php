<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUR-05 T01: `procurement.substitutions.approve` (approve a different variant for a purchase-order line; never the
 * requester) and `procurement.receipts.reverse` (reverse a posted goods receipt by compensating movements). Owner and
 * Admin (system roles) get both; other roles are granted explicitly. Posting receipts keeps `procurement.receive`.
 */
return new class extends Migration
{
    private const KEYS = ['procurement.substitutions.approve', 'procurement.receipts.reverse'];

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
