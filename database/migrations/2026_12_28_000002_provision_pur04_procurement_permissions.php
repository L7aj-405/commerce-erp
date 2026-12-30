<?php

use App\Services\PermissionProvisioner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUR-04 T01: `procurement.consultations.manage` (consultations, supplier quotations, award and conversion),
 * `procurement.documents.send` (issue purchase-order revisions, e-mail and WhatsApp links),
 * `procurement.attachments.manage` (add / remove purchasing attachments). Owner and Admin (system roles) get all three;
 * other roles are granted explicitly.
 */
return new class extends Migration
{
    private const KEYS = ['procurement.consultations.manage', 'procurement.documents.send', 'procurement.attachments.manage'];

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
