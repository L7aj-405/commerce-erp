<?php

namespace App\Services\Procurement;

use App\Models\Organization;
use App\Models\SupplierCommunication;

/** PUR-04 T05: what was sent for one purchasing document, newest first. The caller checks visibility of the document. */
class SupplierCommunicationLog
{
    /** @return list<array<string, mixed>> */
    public function forDocument(Organization $organization, string $type, int $id): array
    {
        return SupplierCommunication::query()->where('organization_id', $organization->getKey())
            ->where('document_type', $type)->where('document_id', $id)
            ->with(['sentBy:id,name', 'supplier:id,name'])->orderByDesc('occurred_at')->orderByDesc('id')->get()
            ->map(fn (SupplierCommunication $row) => $this->row($row))->all();
    }

    /** @return array<string, mixed> */
    public function row(SupplierCommunication $row): array
    {
        return [
            'id' => $row->id,
            'channel' => $row->channel->value,
            'status' => $row->status,
            'revision_number' => $row->revision_number,
            'recipients' => $row->recipients,
            'subject' => $row->subject,
            'failure_message' => $row->failure_message,
            'sent_by' => $row->sentBy?->name,
            'occurred_at' => $row->occurred_at?->toIso8601String(),
            'supplier' => $row->supplier?->name,
        ];
    }
}
