<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderLineInvoicing;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancel a supplier purchase order that was placed by mistake or refused by the
 * supplier. Its ordered requirements become orderable again (PARTIALLY_RECEIVED
 * when goods arrived through another purchase order, otherwise SUPPLIER_CONFIRMED).
 * Refused once anything was received on THIS purchase order or a non-void supplier
 * invoice references it (PUR-02 P-05, P-06). Idempotent.
 */
class CancelPurchaseOrderAction
{
    use MatchesActorTenant;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PurchaseOrderLineInvoicing $invoicing,
    ) {}

    public function execute(User $actor, PurchaseOrder $purchaseOrder, string $reason): PurchaseOrder
    {
        // Phase 6: a purchase order of the other environment is never acted upon.
        abort_unless($purchaseOrder->isSandboxInventory() === app(SandboxContext::class)->isSandbox(), 404);
        $purchaseOrder->loadMissing(['organization', 'store']);
        abort_unless(
            $this->actorTenantMatches($actor, $purchaseOrder->organization, $purchaseOrder->store)
            && $actor->organizationMemberships()->where('organization_id', $purchaseOrder->organization_id)->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
            && $actor->hasPermission($purchaseOrder->organization, 'procurement.manage'),
            403
        );

        return DB::transaction(function () use ($actor, $purchaseOrder, $reason) {
            // Canonical lock order (PUR-02 P-07): sales orders -> requirements -> purchase order -> its lines -> supplier
            // invoices. The ids are read plainly first and everything is re-verified under lock.
            $organizationId = $purchaseOrder->organization_id;
            $plainLines = PurchaseOrderLine::query()->where('organization_id', $organizationId)
                ->where('purchase_order_id', $purchaseOrder->getKey())->get(['sales_order_id', 'sales_order_procurement_id']);
            SalesOrder::query()->where('organization_id', $organizationId)
                ->whereKey($plainLines->pluck('sales_order_id')->filter()->unique()->sort()->values()->all())->orderBy('id')->lockForUpdate()->get(['id']);
            $requirements = SalesOrderProcurement::query()->where('organization_id', $organizationId)
                ->whereKey($plainLines->pluck('sales_order_procurement_id')->filter()->unique()->sort()->values()->all())
                ->orderBy('id')->lockForUpdate()->get();

            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $organizationId)
                ->whereKey($purchaseOrder->getKey())->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            if ($purchaseOrder->status === PurchaseOrderStatus::Cancelled) {
                return $purchaseOrder;
            }
            $lines = PurchaseOrderLine::query()->where('organization_id', $organizationId)
                ->where('purchase_order_id', $purchaseOrder->getKey())->orderBy('id')->lockForUpdate()->get();
            // Stock / new-product lines (PUR-03) carry no requirement.
            if ($lines->pluck('sales_order_procurement_id')->filter()->diff($requirements->modelKeys())->isNotEmpty()) {
                throw ValidationException::withMessages(['purchase_order' => 'Cette commande fournisseur a été modifiée entre-temps : rechargez la page.']);
            }
            $purchaseOrder->setRelation('lines', $lines);

            // P-05: only receipts on THIS purchase order block it; a requirement received through another one does not.
            if ($lines->contains(fn ($line) => Decimal::compare((string) $line->received_quantity, '0') > 0)) {
                throw ValidationException::withMessages([
                    'purchase_order' => 'Des marchandises ont déjà été réceptionnées sur cette commande fournisseur : elle ne peut plus être annulée.',
                ]);
            }
            // P-06: a supplier invoice (draft or approved) already references it.
            if (! $purchaseOrder->isSandboxInventory()) {
                $invoiced = $this->invoicing->quantities((int) $organizationId, $lines->modelKeys(), lock: true);
                if (collect($invoiced)->contains(fn (array $row) => Decimal::compare($row['non_void'], '0') > 0)) {
                    throw ValidationException::withMessages([
                        'purchase_order' => 'Une facture fournisseur porte sur cette commande : annulez ou corrigez d’abord la facture.',
                    ]);
                }
            }

            $old = $purchaseOrder->status;
            $purchaseOrder->status = PurchaseOrderStatus::Cancelled;
            $purchaseOrder->cancelled_at = now();
            $purchaseOrder->cancelled_by_user_id = $actor->getKey();
            $purchaseOrder->cancellation_reason = $reason;
            $purchaseOrder->save();

            foreach ($requirements as $requirement) {
                if ($requirement->status !== SupplierProcurementStatus::Ordered) {
                    continue;
                }
                // Back to orderable: partly received through another purchase order, otherwise supplier-confirmed.
                $back = Decimal::compare((string) $requirement->received_quantity, '0') > 0
                    ? SupplierProcurementStatus::PartiallyReceived : SupplierProcurementStatus::SupplierConfirmed;
                $requirement->status = $back;
                $requirement->ordered_at = null;
                $requirement->ordered_by_user_id = null;
                $requirement->save();
                $this->audit->record('procurement.order_reverted', $actor, $purchaseOrder->organization, $purchaseOrder->store, $requirement,
                    oldValues: ['status' => SupplierProcurementStatus::Ordered->value],
                    newValues: ['procurement_number' => $requirement->procurement_number, 'status' => $back->value,
                        'purchase_order_number' => $purchaseOrder->purchase_order_number]);
            }

            $this->audit->record('purchase_order.cancelled', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
                oldValues: ['status' => $old->value],
                newValues: ['purchase_order_number' => $purchaseOrder->purchase_order_number, 'status' => PurchaseOrderStatus::Cancelled->value, 'reason' => $reason]);

            return $purchaseOrder;
        });
    }
}
