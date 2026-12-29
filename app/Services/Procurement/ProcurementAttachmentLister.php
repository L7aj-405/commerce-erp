<?php

namespace App\Services\Procurement;

use App\Models\Organization;
use App\Models\ProcurementAttachment;

/** PUR-04 T06: page props for the attachments of one purchasing document. The caller has already authorized the document. */
class ProcurementAttachmentLister
{
    /** @return list<array{id: int, original_name: string, mime: string, size_bytes: int, uploaded_by: ?string, created_at: ?string, url: string}> */
    public function for(Organization $organization, string $type, int $id): array
    {
        return ProcurementAttachment::query()->where('organization_id', $organization->getKey())
            ->where('attachable_type', $type)->where('attachable_id', $id)
            ->with('uploadedBy:id,name')->orderBy('id')->get()
            ->map(fn (ProcurementAttachment $attachment) => [
                'id' => (int) $attachment->getKey(),
                'original_name' => $attachment->original_name,
                'mime' => $attachment->mime,
                'size_bytes' => $attachment->size_bytes,
                'uploaded_by' => $attachment->uploadedBy?->name,
                'created_at' => $attachment->created_at?->toIso8601String(),
                'url' => route('procurement.attachments.show', $attachment),
            ])->values()->all();
    }
}
