<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\AuthorizesReplenishment;
use App\Models\InventoryReplenishmentRule;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** PUR-03 T05 (R-04, Q-03-2): create or update the min / max rule of one (warehouse, variant). */
class SaveReplenishmentRuleAction
{
    use AuthorizesReplenishment;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array{warehouse_id: int, product_variant_id: int, min_quantity: mixed, max_quantity: mixed, preferred_supplier_id?: ?int, active?: bool} $data */
    public function execute(User $actor, Organization $organization, array $data, ?InventoryReplenishmentRule $rule = null): InventoryReplenishmentRule
    {
        $this->authorizeReplenishment($actor, $organization, ['procurement.replenishment.manage']);
        abort_if($rule !== null && (int) $rule->organization_id !== (int) $organization->getKey(), 404);

        $min = InventoryQuantity::normalize((string) ($data['min_quantity'] ?? ''), 'min_quantity');
        $max = InventoryQuantity::normalize((string) ($data['max_quantity'] ?? ''), 'max_quantity');
        if (Decimal::compare($min, '0') < 0) {
            throw ValidationException::withMessages(['min_quantity' => 'Le stock minimum ne peut pas être négatif.']);
        }
        if (Decimal::compare($max, $min) < 0 || Decimal::compare($max, '0') <= 0) {
            throw ValidationException::withMessages(['max_quantity' => 'Le stock maximum doit être positif et au moins égal au minimum.']);
        }
        $warehouse = Warehouse::query()->where('organization_id', $organization->getKey())->whereKey($data['warehouse_id'] ?? 0)->first();
        $variant = ProductVariant::query()->where('organization_id', $organization->getKey())->whereKey($data['product_variant_id'] ?? 0)->first();
        if ($warehouse === null) {
            throw ValidationException::withMessages(['warehouse_id' => 'Entrepôt introuvable.']);
        }
        if ($variant === null) {
            throw ValidationException::withMessages(['product_variant_id' => 'Article introuvable.']);
        }
        $supplierId = ($data['preferred_supplier_id'] ?? null) ?: null;
        if ($supplierId !== null && ! Supplier::query()->where('organization_id', $organization->getKey())->whereKey($supplierId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['preferred_supplier_id' => 'Fournisseur introuvable ou inactif.']);
        }

        return DB::transaction(function () use ($actor, $organization, $rule, $warehouse, $variant, $min, $max, $supplierId, $data) {
            $rule = $rule !== null
                ? InventoryReplenishmentRule::query()->where('organization_id', $organization->getKey())->whereKey($rule->getKey())->lockForUpdate()->firstOrFail()
                : new InventoryReplenishmentRule;
            $duplicate = InventoryReplenishmentRule::query()->where('organization_id', $organization->getKey())
                ->where('warehouse_id', $warehouse->getKey())->where('product_variant_id', $variant->getKey())
                ->when($rule->exists, fn ($query) => $query->whereKeyNot($rule->getKey()))->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['product_variant_id' => 'Une règle existe déjà pour cet article dans cet entrepôt.']);
            }
            $old = $rule->exists ? $this->snapshot($rule) : null;
            $rule->organization_id = $organization->getKey();
            $rule->warehouse_id = $warehouse->getKey();
            $rule->product_variant_id = $variant->getKey();
            $rule->min_quantity = $min;
            $rule->max_quantity = $max;
            $rule->preferred_supplier_id = $supplierId;
            $rule->active = (bool) ($data['active'] ?? true);
            $rule->updated_by_user_id = $actor->getKey();
            $rule->save();
            $new = $this->snapshot($rule);
            if ($old !== $new) {
                $this->audit->record($old === null ? 'replenishment_rule.created' : 'replenishment_rule.updated', $actor, $organization, auditable: $rule, oldValues: $old ?? [], newValues: $new);
            }

            return $rule;
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(InventoryReplenishmentRule $rule): array
    {
        return ['warehouse_id' => (int) $rule->warehouse_id, 'product_variant_id' => (int) $rule->product_variant_id,
            'min_quantity' => Decimal::normalize((string) $rule->min_quantity), 'max_quantity' => Decimal::normalize((string) $rule->max_quantity),
            'preferred_supplier_id' => $rule->preferred_supplier_id === null ? null : (int) $rule->preferred_supplier_id, 'active' => (bool) $rule->active];
    }
}
