<?php

namespace Tests\Feature\Inventory;

use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryBalanceLocker;
use Illuminate\Support\Facades\DB;
use Tests\Support\PosTestCase;

/** PUR-02 P-04: lockMany() takes balances once each, ascending (warehouse_id, product_variant_id). */
class InventoryBalanceLockerLockManyTest extends PosTestCase
{
    public function test_lock_many_deduplicates_and_locks_in_canonical_order(): void
    {
        $owner = User::factory()->create();
        $org = $this->createOrganization($owner);
        $first = $this->createWarehouse($org, 'Premier');
        $second = $this->createWarehouse($org, 'Second');
        $alpha = $this->createProduct($org, 'Alpha', 'ALPHA')->variants->first();
        $beta = $this->createProduct($org, 'Beta', 'BETA')->variants->first();

        $locker = new class extends InventoryBalanceLocker
        {
            /** @var list<string> */
            public array $calls = [];

            public function lock(Organization $organization, Warehouse $warehouse, ProductVariant $variant): InventoryBalance
            {
                $this->calls[] = $warehouse->getKey().':'.$variant->getKey();

                return parent::lock($organization, $warehouse, $variant);
            }
        };

        $balances = DB::transaction(fn () => $locker->lockMany($org, [
            [$second, $beta],
            [$first, $beta],
            [$second, $alpha],
            [$first, $alpha],
            [$second, $beta],
        ]));

        $expected = [
            $first->id.':'.$alpha->id,
            $first->id.':'.$beta->id,
            $second->id.':'.$alpha->id,
            $second->id.':'.$beta->id,
        ];
        $this->assertSame($expected, $locker->calls);
        $this->assertSame($expected, array_keys($balances));
        foreach ($balances as $key => $balance) {
            $this->assertSame($key, $balance->warehouse_id.':'.$balance->product_variant_id);
        }
    }
}
