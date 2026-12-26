<?php

namespace Tests\Support;

use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Models\InventoryCountEntry;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * INV-01 fixtures. Cable: 10 on hand at 10.00; stand: 5 on hand without cost (unknown average); plug: 3 on hand at 2.00.
 */
abstract class InventoryCountTestCase extends QuotationTestCase
{
    protected const ALL_COUNT_PERMISSIONS = [
        'inventory.counts.view', 'inventory.counts.manage', 'inventory.counts.count', 'inventory.counts.approve', 'inventory.counts.post',
    ];

    protected User $owner;

    protected Organization $organization;

    protected Store $store;

    protected Warehouse $warehouse;

    protected Warehouse $annex;

    protected ProductVariant $cable;

    protected ProductVariant $stand;

    protected ProductVariant $plug;

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization, 'Dépôt A');
        $this->annex = $this->createWarehouse($this->organization, 'Dépôt B');
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->stand = $this->createProduct($this->organization, 'Pied micro', 'STD-MIC')->variants->firstOrFail();
        $this->plug = $this->createProduct($this->organization, 'Fiche XLR', 'PLG-XLR')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);

        $this->opening($this->cable, '10', '10');
        $this->opening($this->stand, '5');
        $this->opening($this->plug, '3', '2');
    }

    protected function opening(ProductVariant $variant, string $quantity, ?string $unitCost = null, ?Warehouse $warehouse = null): void
    {
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $warehouse ?? $this->warehouse, $variant, $quantity, 'Ouverture', null, $unitCost);
    }

    /** @param list<string> $permissions */
    protected function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Inventaire '.Str::random(6));
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }

    protected function counter(): User
    {
        return $this->member(['inventory.counts.view', 'inventory.counts.count']);
    }

    protected function approver(): User
    {
        return $this->member(['inventory.counts.view', 'inventory.counts.approve']);
    }

    protected function thresholds(?string $quantity = null, ?string $value = null): void
    {
        DB::table('organizations')->where('id', $this->organization->id)->update([
            'inventory_count_quantity_threshold' => $quantity, 'inventory_count_value_threshold' => $value,
        ]);
        $this->organization->refresh();
    }

    /**
     * @param  list<ProductVariant>  $variants  empty = the whole warehouse
     * @param  array<string, mixed>  $input
     */
    protected function draft(array $variants = [], array $input = []): InventoryCountSession
    {
        return app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organization->fresh(), $input + [
            'warehouse_id' => $this->warehouse->id,
            'scope' => ['product_ids' => array_map(fn (ProductVariant $variant) => $variant->product_id, $variants)],
        ]);
    }

    /**
     * @param  list<ProductVariant>  $variants
     * @param  array<string, mixed>  $input
     */
    protected function started(array $variants = [], array $input = []): InventoryCountSession
    {
        return app(StartInventoryCountAction::class)->execute($this->owner, $this->draft($variants, $input)->fresh())->fresh();
    }

    protected function line(InventoryCountSession $session, ProductVariant $variant): InventoryCountLine
    {
        return InventoryCountLine::query()->withoutGlobalScopes()
            ->where('inventory_count_session_id', $session->id)->where('product_variant_id', $variant->id)->firstOrFail();
    }

    protected function record(InventoryCountSession $session, ProductVariant $variant, string $quantity, ?User $by = null): InventoryCountEntry
    {
        return app(RecordInventoryCountEntryAction::class)->record($by ?? $this->owner, $this->line($session, $variant), $quantity);
    }

    protected function submit(InventoryCountSession $session): InventoryCountSession
    {
        return app(SubmitInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();
    }

    /** @return array{session: InventoryCountSession, approved: list<int>, refused: array<int, string>} */
    protected function approve(InventoryCountSession $session, User $by, ?array $lineIds = null): array
    {
        return app(ReviewInventoryCountAction::class)->approve($by, $session->fresh(), $lineIds);
    }

    protected function recount(InventoryCountSession $session, ProductVariant ...$variants): InventoryCountSession
    {
        return app(ReviewInventoryCountAction::class)->requestRecount($this->owner, $session->fresh(), array_map(
            fn (ProductVariant $variant) => (int) $this->line($session, $variant)->id, $variants,
        ), 'Recompter la zone')->fresh();
    }

    protected function postCount(InventoryCountSession $session): InventoryCountSession
    {
        return app(PostInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();
    }

    protected function onHand(ProductVariant $variant, ?Warehouse $warehouse = null): string
    {
        return $this->quantity(DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', ($warehouse ?? $this->warehouse)->id)->where('product_variant_id', $variant->id)->value('on_hand') ?? 0);
    }

    protected function quantity(mixed $value): string
    {
        return bcadd((string) $value, '0', 4);
    }

    protected function countMovements(): Collection
    {
        return DB::table('inventory_movements')->where('organization_id', $this->organization->id)
            ->where('reference_type', 'inventory_count_line')->orderBy('id')->get();
    }

    protected function assertRefused(callable $attempt, ?string $key = null): ValidationException
    {
        try {
            $attempt();
        } catch (ValidationException $exception) {
            if ($key !== null) {
                $this->assertArrayHasKey($key, $exception->errors());
            }

            return $exception;
        }
        $this->fail('Expected a validation error'.($key === null ? '.' : " on {$key}."));
    }

    protected function assertHttpStatus(int $status, callable $attempt, string $label = ''): void
    {
        try {
            $attempt();
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode(), $label);

            return;
        }
        $this->fail("Expected HTTP {$status}. {$label}");
    }
}
