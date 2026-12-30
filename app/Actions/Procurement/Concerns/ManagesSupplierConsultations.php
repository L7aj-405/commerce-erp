<?php

namespace App\Actions\Procurement\Concerns;

use App\Enums\PurchaseOrderStatus;
use App\Models\Organization;
use App\Models\PurchaseOrderLine;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationLine;
use App\Models\SupplierQuotation;
use App\Models\SupplierQuotationLine;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Collection;

/**
 * PUR-04 T02/T03: supplier consultations are live-only, need `procurement.consultations.manage` and act in the
 * consultation's store (the actor's active store, D-A2).
 *
 * Lock order (canonical position 3, with requirements and purchase requests): consultation → its lines → its supplier
 * quotations → their lines. Purchase orders (position 4) are only created afterwards.
 */
trait ManagesSupplierConsultations
{
    private function authorizeConsultations(User $actor, Organization $organization): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless((int) $actor->active_organization_id === (int) $organization->getKey()
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->hasPermission($organization, 'procurement.consultations.manage'), 403);
    }

    private function assertConsultationStore(User $actor, int $storeId): void
    {
        abort_unless((int) $actor->active_store_id === $storeId
            && $actor->storeMemberships()->where('store_id', $storeId)->exists(), 403);
    }

    /** @return array{SupplierConsultation, Collection<int, SupplierConsultationLine>, Collection<int, SupplierQuotation>, Collection<int, SupplierQuotationLine>} */
    private function lockConsultation(Organization $organization, int $consultationId): array
    {
        $organizationId = $organization->getKey();
        $consultation = SupplierConsultation::query()->where('organization_id', $organizationId)->whereKey($consultationId)
            ->lockForUpdate()->firstOrFail();
        $lines = SupplierConsultationLine::query()->where('organization_id', $organizationId)
            ->where('supplier_consultation_id', $consultation->getKey())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $quotations = SupplierQuotation::query()->where('organization_id', $organizationId)
            ->where('supplier_consultation_id', $consultation->getKey())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $quotationLines = $quotations->isEmpty() ? new Collection : SupplierQuotationLine::query()->where('organization_id', $organizationId)
            ->whereIn('supplier_quotation_id', $quotations->keys()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$consultation, $lines, $quotations, $quotationLines];
    }

    /**
     * Quotation lines already turned into a line of a purchase order that is not cancelled.
     *
     * @param  list<int>  $quotationLineIds
     * @return Collection<int, int> quotation line id => purchase order line id
     */
    private function convertedQuotationLines(Organization $organization, array $quotationLineIds): Collection
    {
        if ($quotationLineIds === []) {
            return new Collection;
        }

        return PurchaseOrderLine::query()->where('organization_id', $organization->getKey())
            ->whereIn('supplier_quotation_line_id', $quotationLineIds)
            ->whereHas('purchaseOrder', fn ($query) => $query->where('status', '!=', PurchaseOrderStatus::Cancelled->value))
            ->pluck('id', 'supplier_quotation_line_id');
    }
}
