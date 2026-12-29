<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUR-07 T01: `procurement.returns.manage` (prepare, ship and cancel supplier returns), `supplier_credit_notes.manage`
 * (enter credit-note drafts, void), `supplier_credit_notes.approve` (approve; never the person who entered it) and
 * `supplier_credit_notes.allocate` (allocate an approved credit to open payables). Owner and Admin (system roles) get
 * them; other roles are granted explicitly.
 */
return new class extends Migration
{
    private const KEYS = ['procurement.returns.manage', 'supplier_credit_notes.manage', 'supplier_credit_notes.approve', 'supplier_credit_notes.allocate'];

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
