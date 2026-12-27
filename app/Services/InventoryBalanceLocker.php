<?php

namespace App\Services;

use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\Inventory\Counts\InventoryCountFreeze;
use App\Services\Sandbox\SandboxContext;
use App\Support\LockedRow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Single owner of `inventory_balances` row locks.
 *
 * CANONICAL LOCK ORDER (master roadmap §2.2, level 9): ascending (warehouse_id, product_variant_id). A transaction
 * that needs more than one balance MUST take them all up front through lockMany(), before mutating any of them and
 * before locking reservations; taking them one by one in business order can deadlock against another transaction.
 */
class InventoryBalanceLocker
{
    /**
     * Lock several balances in the canonical order, creating missing rows like lock() does. Duplicates (same
     * warehouse and variant) are locked once.
     *
     * @param  iterable<array{0: Warehouse, 1: ProductVariant}>  $pairs  [warehouse, variant] tuples, in any order
     * @return array<string, InventoryBalance> keyed "{warehouseId}:{variantId}", in lock order
     */
    public function lockMany(Organization $organization, iterable $pairs): array
    {
        $unique = [];
        foreach ($pairs as [$warehouse, $variant]) {
            $unique[$warehouse->getKey().':'.$variant->getKey()] = [$warehouse, $variant];
        }
        uasort($unique, fn (array $a, array $b) => [(int) $a[0]->getKey(), (int) $a[1]->getKey()]
            <=> [(int) $b[0]->getKey(), (int) $b[1]->getKey()]);

        $balances = [];
        foreach ($unique as $key => [$warehouse, $variant]) {
            $balances[$key] = $this->lock($organization, $warehouse, $variant);
        }

        return $balances;
    }

    /**
     * Lock the EXISTING balances of some variants in some warehouses, in the canonical order, without creating
     * missing rows. For read-side checks taken under lock before a write that will itself go through lock() /
     * lockMany() (e.g. POS checkout coverage). One ordered locking read on the identity index
     * (organization_id, warehouse_id, product_variant_id), so rows are locked ascending (warehouse, variant).
     * No freeze check here: the write that follows locks its balances through lock(), which refuses frozen rows.
     *
     * @param  list<int>  $variantIds
     * @param  iterable<int>  $warehouseIds
     * @return Collection<int, InventoryBalance> in lock order
     */
    public function lockExisting(Organization $organization, array $variantIds, iterable $warehouseIds): Collection
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Inventory balances may only be locked inside a database transaction.');
        }
        $warehouseIds = collect($warehouseIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($variantIds === [] || $warehouseIds === []) {
            return new Collection;
        }

        return InventoryBalance::query()
            ->where('organization_id', $organization->getKey())
            ->whereIn('product_variant_id', $variantIds)
            ->whereIn('warehouse_id', $warehouseIds)
            ->orderBy('warehouse_id')->orderBy('product_variant_id')
            ->lockForUpdate()
            ->get();
    }

    public function lock(Organization $organization, Warehouse $warehouse, ProductVariant $variant): InventoryBalance
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Inventory balances may only be locked inside a database transaction.');
        }

        abort_unless(
            $warehouse->organization_id === $organization->getKey()
            && $variant->organization_id === $organization->getKey(),
            404
        );

        $identity = [
            'organization_id' => $organization->getKey(),
            'warehouse_id' => $warehouse->getKey(),
            'product_variant_id' => $variant->getKey(),
        ];
        // Phase 4: in Test Mode the same lock protocol runs on the sandbox
        // ledger (routed model table, sandbox-qualified unique identity).
        $table = InventoryBalance::environmentTable();
        $claimIdentity = $table === 'inventory_balances'
            ? $identity
            : ['sandbox_id' => app(SandboxContext::class)->id(), ...$identity];

        // Existing row (the usual case): lock it directly — an exclusive record
        // lock, no gap lock. Missing row: create-and-lock exclusively in one
        // step. INSERT IGNORE + FOR UPDATE deadlocked on MySQL (see LockedRow).
        if (! InventoryBalance::query()->where($identity)->exists()) {
            LockedRow::claim($table, $claimIdentity, [
                'on_hand' => '0.0000',
                'reserved' => '0.0000',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $balance = InventoryBalance::query()->where($identity)->lockForUpdate()->firstOrFail();
        // INV-01: frozen count sessions refuse every write on their balances except their own (current read under the lock).
        app(InventoryCountFreeze::class)->assertWritable($balance);

        return $balance;
    }
}
