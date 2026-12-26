<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\ManagesProcurementAttachments;
use App\Models\Organization;
use App\Models\ProcurementAttachment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\OrganizationDataReset\OrganizationDataResetFileCleanup;
use App\Services\Procurement\ProcurementAttachmentTargets;
use Illuminate\Support\Facades\DB;

/** PUR-04 T06: removes an attachment of a purchasing document (row, then the stored file once the row is committed). */
class RemoveProcurementAttachmentAction
{
    use ManagesProcurementAttachments;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProcurementAttachmentTargets $targets,
        private readonly OrganizationDataResetFileCleanup $files,
    ) {}

    public function execute(User $actor, Organization $organization, ProcurementAttachment $attachment): void
    {
        $this->authorizeAttachments($actor, $organization);
        abort_unless((int) $attachment->organization_id === (int) $organization->getKey(), 404);
        $target = $this->targets->resolve($organization, $attachment->attachable_type, (int) $attachment->attachable_id);
        $store = $this->assertAttachmentStore($actor, $organization, $this->targets->storeId($target));

        DB::transaction(function () use ($actor, $organization, $attachment, $target, $store) {
            $row = ProcurementAttachment::query()->where('organization_id', $organization->getKey())
                ->whereKey($attachment->getKey())->lockForUpdate()->firstOrFail();
            $row->delete();
            $this->audit->record('procurement_attachment.removed', $actor, $organization, $store, $target, oldValues: [
                'attachment_id' => $row->getKey(), 'file_name' => $row->original_name, 'mime' => $row->mime, 'sha256' => $row->sha256,
            ]);
            $this->files->afterCommit([['disk' => $row->disk, 'path' => $row->storage_key]]);
        }, 3);
    }
}
