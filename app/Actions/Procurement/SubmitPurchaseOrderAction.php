<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\TransitionsPurchaseOrders;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderApproval;
use App\Services\Procurement\PurchaseOrderTotals;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T03: "Commander" on a draft. Below the threshold (or without one) the order is placed with the supplier at once
 * (ordered); above it, or with an unpriced line while a threshold is set, it waits for another user's approval.
 * Idempotent on an order already submitted or placed.
 */
class SubmitPurchaseOrderAction
{
    use MatchesActorTenant;
    use TransitionsPurchaseOrders;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PurchaseOrderTotals $totals,
        private readonly PurchaseOrderApproval $approval,
    ) {}

    public function execute(User $actor, PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        abort_unless($purchaseOrder->isSandboxInventory() === app(SandboxContext::class)->isSandbox(), 404);
        $purchaseOrder->loadMissing(['organization', 'store']);
        $this->assertStoreAccess($actor, $purchaseOrder);
        abort_unless($actor->hasPermission($purchaseOrder->organization, 'procurement.orders.create')
            || $actor->hasPermission($purchaseOrder->organization, 'procurement.manage'), 403);

        return DB::transaction(function () use ($actor, $purchaseOrder) {
            [$purchaseOrder, $lines, $requirements] = $this->lockForTransition($purchaseOrder);
            if (in_array($purchaseOrder->status, [PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Ordered], true)) {
                return $purchaseOrder; // already submitted (double click)
            }
            if ($purchaseOrder->status !== PurchaseOrderStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'Seule une commande fournisseur en brouillon peut être commandée.']);
            }
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Ajoutez au moins une ligne avant de commander.']);
            }
            $this->totals->apply($purchaseOrder, $lines);
            $purchaseOrder->refresh()->load(['organization', 'store']);

            $purchaseOrder->submitted_at = now();
            $purchaseOrder->submitted_by_user_id = $actor->getKey();
            $purchaseOrder->rejected_at = null;
            $purchaseOrder->rejected_by_user_id = null;
            $purchaseOrder->rejection_reason = null;
            $total = $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc;
            if ($this->approval->required($purchaseOrder)) {
                $purchaseOrder->status = PurchaseOrderStatus::PendingApproval;
                $purchaseOrder->save();
                $this->audit->record('purchase_order.submitted', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
                    oldValues: ['status' => PurchaseOrderStatus::Draft->value],
                    newValues: ['purchase_order_number' => $purchaseOrder->purchase_order_number, 'status' => PurchaseOrderStatus::PendingApproval->value, 'total_ttc' => $total]);

                return $purchaseOrder;
            }
            $purchaseOrder->save();
            $this->audit->record('purchase_order.submitted', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
                oldValues: ['status' => PurchaseOrderStatus::Draft->value],
                newValues: ['purchase_order_number' => $purchaseOrder->purchase_order_number, 'status' => PurchaseOrderStatus::Ordered->value, 'total_ttc' => $total]);
            $this->place($actor, $purchaseOrder, $lines, $requirements);

            return $purchaseOrder;
        });
    }
}
