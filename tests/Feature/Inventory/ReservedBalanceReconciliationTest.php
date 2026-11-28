<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\InventoryReservationStatus;
use App\Models\AuditLog;
use App\Models\InventoryReservation;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\InventoryIntegrityTestCase;

class ReservedBalanceReconciliationTest extends InventoryIntegrityTestCase
{
    private function apply(int $balanceId, string $reason = 'Count #1'): ?array
    {
        return app(ReconcileReservedBalanceAction::class)->execute($this->owner, $this->org, $balanceId, $reason);
    }

    private function assertRefused(int $balanceId, string $code): void
    {
        $before = DB::table('inventory_balances')->where('id', $balanceId)->value('reserved');
        try {
            $this->apply($balanceId);
            $this->fail('Must be refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(Str::before(__('inventory_integrity.blockers.'.$code), ':orders'), collect($exception->errors())->flatten()->implode(' '));
        }
        $this->assertEquals($before, DB::table('inventory_balances')->where('id', $balanceId)->value('reserved'));
        $this->assertDatabaseMissing('audit_logs', ['event' => 'inventory.balance.reserved_reconciled']);
    }

    private function confirmedHold(ProductVariant $variant): InventoryReservation
    {
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->showroom);
        $this->addCatalogLine($this->owner, $draft, $variant, $this->showroom, ['quantity' => '1.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh());

        return InventoryReservation::query()->where('status', 'active')->latest('id')->firstOrFail();
    }

    public function test_the_three_production_mismatches_are_previewed_then_corrected_once(): void
    {
        $variants = ['VXS8W' => $this->stocked('VXS8W', '2.0000'), 'NSAW392BL' => $this->stocked('NSAW392BL', '1.0000'), 'AG01B' => $this->stocked('AG01B', '1.0000')];
        $ids = array_map(fn (ProductVariant $variant) => $this->strand($variant), $variants);
        $movements = DB::table('inventory_movements')->count();
        $arguments = ['--organization' => $this->org->id, '--warehouse' => $this->showroom->id, '--balance' => array_values($ids)];

        $this->artisan('inventory:reconcile-reserved-balances', $arguments)
            ->expectsOutputToContain('3 discrepancy(ies)')->expectsOutputToContain('PREVIEW')->assertSuccessful();
        foreach ($variants as $variant) {
            $this->assertSame('1.0000', $this->balance($this->org, $this->showroom, $variant)->reserved);
        }
        $this->assertDatabaseMissing('audit_logs', ['event' => 'inventory.balance.reserved_reconciled']);

        $apply = [...$arguments, '--apply' => true, '--actor' => $this->owner->email, '--reason' => 'Physical count 2026-11-28'];
        $this->artisan('inventory:reconcile-reserved-balances', $apply)->expectsOutputToContain('Corrected: 3. Refused: 0.')->assertSuccessful();
        $this->assertStock($variants['VXS8W'], '2.0000', '0.0000');
        $this->assertStock($variants['NSAW392BL'], '1.0000', '0.0000');
        $this->assertStock($variants['AG01B'], '1.0000', '0.0000');
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertSame(0, DB::table('inventory_reservations')->count());

        $logs = AuditLog::query()->where('event', 'inventory.balance.reserved_reconciled')->get();
        $this->assertCount(3, $logs);
        $this->assertSame($this->owner->id, $logs->first()->actor_id);
        $this->assertSame($this->org->id, $logs->first()->organization_id);
        $this->assertSame('1.0000', $logs->first()->old_values['reserved']);
        $this->assertSame('0.0000', $logs->first()->new_values['reserved']);
        $this->assertSame('reserved_without_holds', $logs->first()->new_values['anomaly_type']);
        $this->assertSame('Physical count 2026-11-28', $logs->first()->new_values['reason']);

        $this->artisan('inventory:reconcile-reserved-balances', $apply)->expectsOutputToContain('0 discrepancy(ies)')->assertSuccessful();
        $this->assertSame(3, AuditLog::query()->where('event', 'inventory.balance.reserved_reconciled')->count());
    }

    public function test_only_the_stranded_part_is_removed_and_legitimate_holds_stay(): void
    {
        $variant = $this->stocked('MIXED', '5.0000');
        $order = $this->confirmedHold($variant);
        $manual = $this->hold($variant, '1.0000');
        $balanceId = $this->strand($variant, '2.0000');
        $this->assertStock($variant, '5.0000', '4.0000');

        $result = $this->apply($balanceId);

        $this->assertSame(['4.0000', '2.0000'], [$result['before'], $result['after']]);
        $this->assertStock($variant, '5.0000', '2.0000');
        $this->assertSame(InventoryReservationStatus::Active, $order->fresh()->status);
        $this->assertSame(InventoryReservationStatus::Active, $manual->fresh()->status);
        $this->assertNull($this->apply($balanceId));
    }

    public function test_a_consistent_balance_is_left_alone(): void
    {
        $variant = $this->stocked('OK', '2.0000');
        $this->hold($variant);

        $this->assertNull($this->apply((int) $this->balance($this->org, $this->showroom, $variant)->id));
        $this->assertStock($variant, '2.0000', '1.0000');
    }

    public function test_under_reserved_is_refused(): void
    {
        $variant = $this->stocked('UNDER', '3.0000');
        $this->hold($variant, '2.0000');
        DB::table('inventory_balances')->update(['reserved' => '1.0000']);

        $this->assertRefused((int) $this->balance($this->org, $this->showroom, $variant)->id, 'under_reserved');
    }

    public function test_holds_larger_than_the_stock_are_refused(): void
    {
        $variant = $this->stocked('OVER', '2.0000');
        $this->hold($variant, '2.0000');
        DB::table('inventory_balances')->update(['on_hand' => '1.0000', 'reserved' => '3.0000']);

        $this->assertRefused((int) $this->balance($this->org, $this->showroom, $variant)->id, 'exceeds_on_hand');
    }

    public function test_a_confirmed_order_without_its_hold_blocks_the_correction(): void
    {
        $variant = $this->stocked('OPEN', '1.0000');
        $reservation = $this->confirmedHold($variant);
        $reservation->status = InventoryReservationStatus::Released;
        $reservation->save();

        $this->assertRefused((int) $this->balance($this->org, $this->showroom, $variant)->id, 'open_orders_without_hold');
    }

    public function test_a_reason_the_permission_and_the_tenant_are_required(): void
    {
        $variant = $this->stocked('SEC', '1.0000');
        $balanceId = $this->strand($variant);
        try {
            $this->apply($balanceId, '   ');
            $this->fail('A reason is required.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
        // Operational stock permissions are not enough.
        $operator = $this->member(['inventory.view', 'inventory.adjust', 'inventory.release']);
        $foreigner = User::factory()->create();
        $other = $this->createOrganization($foreigner, 'Other');
        $this->activate($foreigner, $other);
        foreach ([$operator, $foreigner] as $actor) {
            try {
                app(ReconcileReservedBalanceAction::class)->execute($actor, $this->org, $balanceId, 'x');
                $this->fail('Must be forbidden.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->artisan('inventory:reconcile-reserved-balances', ['--organization' => $this->org->id, '--apply' => true, '--actor' => $operator->email, '--reason' => 'x'])->assertFailed();
        // The foreign organization cannot reach this balance through its own scope.
        $this->artisan('inventory:reconcile-reserved-balances', ['--organization' => $other->id, '--balance' => [$balanceId], '--apply' => true, '--actor' => $foreigner->email, '--reason' => 'x'])
            ->expectsOutputToContain('not found')->assertExitCode(2);
        $this->assertStock($variant, '1.0000', '1.0000');
    }

    public function test_command_requires_organization_actor_and_reason(): void
    {
        $variant = $this->stocked('CLI', '1.0000');
        $this->strand($variant);

        $this->artisan('inventory:reconcile-reserved-balances')->assertExitCode(2);
        $this->artisan('inventory:reconcile-reserved-balances', ['--organization' => $this->org->id, '--apply' => true])->assertExitCode(2);
        $this->artisan('inventory:reconcile-reserved-balances', ['--organization' => $this->org->id, '--apply' => true, '--actor' => $this->owner->email])->assertExitCode(2);
        $this->artisan('inventory:reconcile-reserved-balances', ['--organization' => $this->org->id, '--warehouse' => 999999])->assertExitCode(2);
        $this->assertStock($variant, '1.0000', '1.0000');
    }
}
