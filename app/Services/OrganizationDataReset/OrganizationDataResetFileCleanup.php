<?php

namespace App\Services\OrganizationDataReset;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OrganizationDataResetFileCleanup
{
    /**
     * Binaries of the procurement attachments a reset is about to delete (read BEFORE the rows go).
     *
     * @param  list<int|string>|null  $ids  null = every attachment of the organization
     * @return list<array{disk:string,path:string}>
     */
    public function procurementAttachmentFiles(int $organizationId, ?array $ids = null): array
    {
        return DB::table('procurement_attachments')->where('organization_id', $organizationId)
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('id')->get(['disk', 'storage_key'])
            ->map(fn (object $row) => ['disk' => (string) $row->disk, 'path' => (string) $row->storage_key])
            ->all();
    }

    /** @param list<array{disk:string,path:string}> $files */
    public function afterCommit(array $files): void
    {
        if ($files === []) {
            return;
        }

        DB::afterCommit(function () use ($files): void {
            foreach ($files as $file) {
                Storage::disk($file['disk'])->delete($file['path']);
            }
        });
    }
}
