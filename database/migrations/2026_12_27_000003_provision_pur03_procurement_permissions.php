<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUR-03: `procurement.orders.create` (purchase orders without a sales order: stock / new product),
 * `procurement.replenishment.manage` (reorder rules, proposals, purchase requests) and `procurement.approve`
 * (approve purchase orders above the organisation threshold; never one's own).
 *
 * Owner (system) gets all three; Admin (system) gets create + replenishment. Approval is granted explicitly
 * otherwise (segregation of duties). Sales roles are unchanged: sales-driven purchase orders keep `procurement.manage`.
 */
return new class extends Migration
{
    private const GRANTS = [
        'owner' => ['procurement.orders.create', 'procurement.replenishment.manage', 'procurement.approve'],
        'admin' => ['procurement.orders.create', 'procurement.replenishment.manage'],
    ];

    public function up(): void
    {
        app(PermissionProvisioner::class)->provisionKeysOrFail(self::GRANTS['owner']);
        $ids = DB::table('permissions')->whereIn('key', self::GRANTS['owner'])->pluck('id', 'key');

        foreach (self::GRANTS as $slug => $keys) {
            DB::table('roles')->where('slug', $slug)->where('is_system', true)->orderBy('id')
                ->each(function (object $role) use ($keys, $ids) {
                    foreach ($keys as $key) {
                        DB::table('role_permission')->insertOrIgnore([
                            'organization_id' => $role->organization_id, 'role_id' => $role->id, 'permission_id' => $ids[$key],
                        ]);
                    }
                });
        }
    }

    public function down(): void
    {
        // Retain the permissions and any assignment: a rollback must not silently change access control.
    }
};
