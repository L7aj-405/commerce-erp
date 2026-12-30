<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\TransitionsPurchaseOrders;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T03 (R-03, D-A4): approve or reject a purchase order waiting for approval (`procurement.approve`).
 *
 * The approver is never the user who created or submitted it (segregation of duties). Approving places the order with the
 * supplier (ordered, requirements fully on purchase orders → ORDERED). Rejecting sends it back to draft with a mandatory
 * reason, for the buyer to correct and submit again. `expected_updated_at` refuses a decision taken on a stale page; a
 * second identical decision is a no-op, an opposite one after the first is refused.
 */
class DecidePurchaseOrderApprovalAction
{
    use MatchesActorTenant;
    use TransitionsPurchaseOrders;

    public function __construct(private readonly AuditLogger $audit) {}

    public function approve(User $actor, PurchaseOrder $purchaseOrder, ?string $expectedUpdatedAt = null): PurchaseOrder
    {
        return $this->decide($actor, $purchaseOrder, true, null, $expectedUpdatedAt);
    }

    public function reject(User $actor, PurchaseOrder $purchaseOrder, string $reason, ?string $expectedUpdatedAt = null): PurchaseOrder
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif du refus (1 000 caractères au plus).']);
        }

        return $this->decide($actor, $purchaseOrder, false, $reason, $expectedUpdatedAt);
    }

    private function decide(User $actor, PurchaseOrder $purchaseOrder, bool $approve, ?string $reason, ?string $expectedUpdatedAt): PurchaseOrder
    {
        abort_unless($purchaseOrder->isSandboxInventory() === app(SandboxContext::class)->isSandbox(), 404);
        $purchaseOrder->loadMissing(['organization', 'store']);
        $this->assertStoreAccess($actor, $purchaseOrder);
        abort_unless($actor->hasPermission($purchaseOrder->organization, 'procurement.approve'), 403);

        return DB::transaction(function () use ($actor, $purchaseOrder, $approve, $reason, $expectedUpdatedAt) {
            [$purchaseOrder, $lines, $requirements] = $this->lockForTransition($purchaseOrder);
            if ($approve && $purchaseOrder->approved_at !== null && $purchaseOrder->status !== PurchaseOrderStatus::PendingApproval
                && (int) $purchaseOrder->approved_by_user_id === (int) $actor->getKey()) {
                return $purchaseOrder; // the same approval, retried
            }
            if ($purchaseOrder->status !== PurchaseOrderStatus::PendingApproval) {
                throw ValidationException::withMessages(['status' => 'Cette commande fournisseur n’est pas en attente d’approbation.']);
            }
            if ($expectedUpdatedAt !== null && $purchaseOrder->updated_at?->toIso8601String() !== $expectedUpdatedAt) {
                throw ValidationException::withMessages(['status' => 'Cette commande fournisseur a été modifiée entre-temps : rechargez la page.']);
            }
            if (in_array((int) $actor->getKey(), array_filter([(int) $purchaseOrder->created_by_user_id, (int) $purchaseOrder->submitted_by_user_id]), true)) {
                throw ValidationException::withMessages(['status' => 'Une commande fournisseur est approuvée ou refusée par un autre utilisateur que celui qui l’a créée ou soumise.']);
            }
            $snapshot = ['purchase_order_number' => $purchaseOrder->purchase_order_number,
                'total_ttc' => $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc, 'currency_code' => $purchaseOrder->currency_code];

            if (! $approve) {
                $purchaseOrder->status = PurchaseOrderStatus::Draft;
                $purchaseOrder->rejected_at = now();
                $purchaseOrder->rejected_by_user_id = $actor->getKey();
                $purchaseOrder->rejection_reason = $reason;
                $purchaseOrder->save();
                $this->audit->record('purchase_order.rejected', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
                    oldValues: ['status' => PurchaseOrderStatus::PendingApproval->value],
                    newValues: [...$snapshot, 'status' => PurchaseOrderStatus::Draft->value, 'reason' => $reason]);

                return $purchaseOrder;
            }

            $purchaseOrder->approved_at = now();
            $purchaseOrder->approved_by_user_id = $actor->getKey();
            $purchaseOrder->save();
            $this->audit->record('purchase_order.approved', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
                oldValues: ['status' => PurchaseOrderStatus::PendingApproval->value], newValues: [...$snapshot, 'status' => PurchaseOrderStatus::Ordered->value]);
            $this->place($actor, $purchaseOrder, $lines, $requirements);

            return $purchaseOrder;
        });
    }
}
