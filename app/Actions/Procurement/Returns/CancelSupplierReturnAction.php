<?php

namespace App\Actions\Procurement\Returns;

use App\Actions\Procurement\Returns\Concerns\AuthorizesSupplierReturn;
use App\Enums\SupplierReturnStatus;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** PUR-07 T02: abandon a supplier-return draft (nothing moved). A shipped return is never cancelled (P7-6). */
class CancelSupplierReturnAction
{
    use AuthorizesSupplierReturn;

    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(User $actor, SupplierReturn $return, ?string $reason = null): SupplierReturn
    {
        $return->loadMissing(['organization', 'store']);
        $organization = $return->organization;
        $this->authorizeSupplierDocument($actor, $organization, $return->store, 'procurement.returns.manage');

        return DB::transaction(function () use ($actor, $organization, $return, $reason) {
            $return = SupplierReturn::query()->where('organization_id', $organization->getKey())->whereKey($return->getKey())->lockForUpdate()->firstOrFail();
            if ($return->status !== SupplierReturnStatus::Draft) {
                throw ValidationException::withMessages(['supplier_return' => 'Seul un brouillon peut être abandonné ; un retour expédié se corrige par une nouvelle réception.']);
            }
            $return->status = SupplierReturnStatus::Cancelled;
            $return->cancelled_at = now();
            $return->cancelled_by_user_id = $actor->getKey();
            $return->row_version = (int) $return->row_version + 1;
            $return->save();

            $this->audit->record('supplier_return.cancelled', $actor, $organization, $return->store, $return,
                oldValues: ['status' => SupplierReturnStatus::Draft->value],
                newValues: ['return_number' => $return->return_number, 'reason' => $reason === null ? null : mb_substr(trim($reason), 0, 1000)]);

            return $return;
        });
    }
}
