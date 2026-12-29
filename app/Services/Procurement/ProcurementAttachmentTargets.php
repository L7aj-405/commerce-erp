<?php

namespace App\Services\Procurement;

use App\Models\Organization;
use App\Models\ProcurementAttachment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\SupplierConsultation;
use App\Models\SupplierQuotation;
use Illuminate\Database\Eloquent\Model;

/** PUR-04 T06: the purchasing documents a file may be attached to, always resolved inside one organisation. */
class ProcurementAttachmentTargets
{
    private const MODELS = [
        ProcurementAttachment::ATTACHABLE_PURCHASE_ORDER => PurchaseOrder::class,
        ProcurementAttachment::ATTACHABLE_SUPPLIER_CONSULTATION => SupplierConsultation::class,
        ProcurementAttachment::ATTACHABLE_SUPPLIER_QUOTATION => SupplierQuotation::class,
        ProcurementAttachment::ATTACHABLE_PURCHASE_REQUEST => PurchaseRequest::class,
    ];

    /** 404 for an unknown type or a record that is not the organisation's. */
    public function resolve(Organization $organization, string $type, int $id, bool $lock = false): Model
    {
        $class = self::MODELS[$type] ?? abort(404);

        return $class::query()->where('organization_id', $organization->getKey())->whereKey($id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first() ?? abort(404);
    }

    /** A supplier quotation belongs to its consultation's store. */
    public function storeId(Model $target): int
    {
        if ($target instanceof SupplierQuotation) {
            return (int) SupplierConsultation::query()->where('organization_id', $target->organization_id)
                ->whereKey($target->supplier_consultation_id)->valueOrFail('store_id');
        }

        return (int) $target->getAttribute('store_id');
    }
}
