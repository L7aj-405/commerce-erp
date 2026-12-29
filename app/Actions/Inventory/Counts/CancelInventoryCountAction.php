<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountFreeze;
use App\Services\InventoryBalanceLocker;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** INV-01 (INV-C3): cancel a session that is not posted. Stock never changes; frozen balances are released. */
class CancelInventoryCountAction
{
    use ManagesInventoryCount;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly InventoryCountFreeze $freeze,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $actor, InventoryCountSession $session, string $reason): InventoryCountSession
    {
        $session->loadMissing(['organization', 'warehouse']);
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.manage');
        $reason = mb_substr(trim($reason), 0, 1000);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de l’annulation.']);
        }
        $sessionId = (int) $session->getKey();

        return $this->freeze->within($sessionId, fn () => DB::transaction(function () use ($actor, $organization, $session, $reason, $sessionId) {
            if ($session->mode === InventoryCountMode::Frozen) {
                $variantIds = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('inventory_count_session_id', $sessionId)->pluck('product_variant_id')->all();
                $variants = ProductVariant::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereIn('id', $variantIds)->get();
                $this->balances->lockMany($organization, $variants->map(fn (ProductVariant $variant) => [$session->warehouse, $variant])->all());
            }
            $session = $this->lockSession($organization, $sessionId);
            $this->assertStatus($session, [InventoryCountStatus::Draft, InventoryCountStatus::Counting, InventoryCountStatus::Review, InventoryCountStatus::Approved], 'Un inventaire comptabilisé, clôturé ou annulé ne peut plus être annulé.');
            DB::table('inventory_balances')->where('organization_id', $organization->getKey())->where('count_freeze_session_id', $sessionId)->update(['count_freeze_session_id' => null]);
            $session->status = InventoryCountStatus::Cancelled;
            $session->cancelled_at = now();
            $session->cancelled_by_user_id = $actor->getKey();
            $session->cancel_reason = $reason;
            $session->row_version = (int) $session->row_version + 1;
            $session->save();
            $this->audit->record('inventory_count.cancelled', $actor, $organization, auditable: $session, newValues: ['reason' => $reason]);

            return $session;
        }));
    }
}
