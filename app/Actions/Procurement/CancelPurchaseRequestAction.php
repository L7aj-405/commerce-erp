<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\AuthorizesReplenishment;
use App\Enums\PurchaseRequestStatus;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** PUR-03 T05: cancel an open purchase request (nothing converted yet), with a reason. */
class CancelPurchaseRequestAction
{
    use AuthorizesReplenishment;

    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(User $actor, PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $organization = $request->organization()->firstOrFail();
        $this->authorizeReplenishment($actor, $organization, ['procurement.replenishment.manage', 'procurement.orders.create']);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de l’annulation (1 000 caractères au plus).']);
        }

        return DB::transaction(function () use ($actor, $organization, $request, $reason) {
            $request = PurchaseRequest::query()->where('organization_id', $organization->getKey())->whereKey($request->getKey())
                ->with('store')->lockForUpdate()->firstOrFail();
            abort_unless($actor->storeMemberships()->where('store_id', $request->store_id)->exists(), 403);
            if ($request->status === PurchaseRequestStatus::Cancelled) {
                return $request;
            }
            if ($request->status !== PurchaseRequestStatus::Open || $request->lines()->whereNotNull('purchase_order_line_id')->exists()) {
                throw ValidationException::withMessages(['status' => 'Une demande déjà convertie en commande fournisseur ne s’annule pas : annulez la commande.']);
            }
            $request->status = PurchaseRequestStatus::Cancelled;
            $request->cancelled_at = now();
            $request->cancelled_by_user_id = $actor->getKey();
            $request->cancellation_reason = $reason;
            $request->save();
            $this->audit->record('purchase_request.cancelled', $actor, $organization, $request->store, $request,
                oldValues: ['status' => PurchaseRequestStatus::Open->value], newValues: ['request_number' => $request->request_number, 'reason' => $reason]);

            return $request;
        });
    }
}
