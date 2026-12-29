<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\AuthorizesReplenishment;
use App\Models\InventoryReplenishmentRule;
use App\Models\PurchaseRequestLine;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/** PUR-03 T05: delete a rule; one already used by a purchase request is deactivated instead (history kept). Returns true when deleted. */
class DeleteReplenishmentRuleAction
{
    use AuthorizesReplenishment;

    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(User $actor, InventoryReplenishmentRule $rule): bool
    {
        $organization = $rule->organization()->firstOrFail();
        $this->authorizeReplenishment($actor, $organization, ['procurement.replenishment.manage']);

        return DB::transaction(function () use ($actor, $organization, $rule) {
            $rule = InventoryReplenishmentRule::query()->where('organization_id', $organization->getKey())->whereKey($rule->getKey())->lockForUpdate()->firstOrFail();
            $old = ['warehouse_id' => (int) $rule->warehouse_id, 'product_variant_id' => (int) $rule->product_variant_id, 'active' => (bool) $rule->active];
            if (PurchaseRequestLine::query()->where('organization_id', $organization->getKey())->where('replenishment_rule_id', $rule->getKey())->exists()) {
                $rule->active = false;
                $rule->updated_by_user_id = $actor->getKey();
                $rule->save();
                $this->audit->record('replenishment_rule.updated', $actor, $organization, auditable: $rule, oldValues: $old ?? [], newValues: [...$old, 'active' => false]);

                return false;
            }
            $this->audit->record('replenishment_rule.deleted', $actor, $organization, auditable: $rule, oldValues: $old ?? []);
            $rule->delete();

            return true;
        });
    }
}
