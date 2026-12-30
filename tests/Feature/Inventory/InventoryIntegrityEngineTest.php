<?php

namespace Tests\Feature\Inventory;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\InventoryReservationStatus;
use App\Models\AuditLog;
use App\Models\InventoryReservation;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AuditLogger;
use App\Services\Inventory\Integrity\InventoryIntegrityMonitor;
use App\Services\Inventory\Integrity\InventoryIntegrityRecords;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use App\Services\Inventory\Integrity\InventoryReconciliationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\InventoryIntegrityTestCase;

class InventoryIntegrityEngineTest extends InventoryIntegrityTestCase
{
    private function scan(): Collection
    {
        return app(InventoryIntegrityScanner::class)->scan($this->org->id);
    }

    private function service(): InventoryReconciliationService
    {
        return app(InventoryReconciliationService::class);
    }

    private function selection(Collection $anomalies): array
    {
        return $anomalies->map(fn (array $a) => ['key' => $a['key'], 'fingerprint' => (string) $a['fingerprint']])->values()->all();
    }

    private function snapshot(): array
    {
        return array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['inventory_balances', 'inventory_reservations', 'inventory_movements', 'sales_order_inventory_allocations', 'audit_logs']);
    }

    public function test_healthy_stock_orders_and_manual_holds_are_not_anomalies(): void
    {
        $variant = $this->stocked('HEALTHY', '5.0000');
        $this->hold($variant);
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->showroom);
        $this->addCatalogLine($this->owner, $draft, $variant, $this->showroom, ['quantity' => '1.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh());

        $this->assertSame([], $this->scan()->all());
    }

    public function test_scan_classifies_repairable_and_manual_anomalies_without_writing(): void
    {
        $stranded = $this->stocked('STRANDED', '1.0000');
        $this->strand($stranded);
        $orphaned = $this->stocked('ORPHAN', '1.0000');
        $orphan = $this->hold($orphaned, '1.0000', SalesOrderProcurement::class, 999999);

        $unheld = $this->stocked('UNHELD', '1.0000');
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->showroom);
        $this->addCatalogLine($this->owner, $draft, $unheld, $this->showroom, ['quantity' => '1.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh());
        $held = InventoryReservation::query()->where('product_variant_id', $unheld->id)->firstOrFail();
        $held->status = InventoryReservationStatus::Released;
        $held->save();
        DB::table('inventory_balances')->where('product_variant_id', $unheld->id)->update(['reserved' => '0.0000']);

        $ledger = $this->stocked('LEDGER', '2.0000');
        DB::table('inventory_balances')->where('product_variant_id', $ledger->id)->update(['on_hand' => '3.0000']);
        $duplicate = $this->stocked('DUPLICATE', '2.0000');
        $movement = (array) DB::table('inventory_movements')->where('product_variant_id', $duplicate->id)->first();
        unset($movement['id']);
        DB::table('inventory_movements')->where('product_variant_id', $duplicate->id)->update(['reference_type' => 'test', 'reference_id' => 5]);
        DB::table('inventory_movements')->insert(array_replace($movement, ['reference_type' => 'test', 'reference_id' => 5]));
        $impossible = $this->stocked('IMPOSSIBLE', '1.0000');
        $this->hold($impossible);
        DB::table('inventory_balances')->where('product_variant_id', $impossible->id)->update(['on_hand' => '0.0000']);

        $before = $this->snapshot();
        $anomalies = $this->scan();
        $this->assertSame($before, $this->snapshot());

        $types = $anomalies->groupBy('sku')->map(fn ($group) => $group->pluck('type')->sort()->values()->all())->all();
        $this->assertSame(['reserved_without_holds'], $types['STRANDED']);
        $this->assertSame(['orphan_reservation'], $types['ORPHAN']);
        $this->assertSame(['open_order_missing_hold'], $types['UNHELD']);
        $this->assertSame(['ledger_mismatch'], $types['LEDGER']);
        $this->assertSame(['duplicate_movement', 'movement_chain_break'], $types['DUPLICATE']);
        $this->assertSame(['impossible_quantity', 'ledger_mismatch'], $types['IMPOSSIBLE']);
        $this->assertSame(['orphan_reservation:'.$orphan->id], $anomalies->where('repair', 'release_orphan')->pluck('key')->all());
        $this->assertSame(['STRANDED'], $anomalies->where('repair', 'reconcile_reserved')->pluck('sku')->all());
        $this->assertSame(2, $anomalies->whereNotNull('repair')->count());
    }

    public function test_scan_is_scoped_to_the_organization_warehouse_and_variant(): void
    {
        $variant = $this->stocked('HERE', '1.0000');
        $this->strand($variant);
        $other = $this->createOrganization(User::factory()->create(), 'Other');
        $second = $this->createWarehouse($this->org, 'Depot');
        $scanner = app(InventoryIntegrityScanner::class);

        $this->assertCount(0, $scanner->scan($other->id));
        $this->assertCount(0, $scanner->scan($this->org->id, $second->id));
        $this->assertCount(0, $scanner->scan($this->org->id, null, [999999]));
        $this->assertCount(1, $scanner->scan($this->org->id, $this->showroom->id, [$variant->id]));
    }

    public function test_apply_reports_every_selected_record_and_changes_only_the_safe_ones(): void
    {
        $stranded = $this->stocked('STRANDED', '1.0000');
        $this->strand($stranded);
        $orphaned = $this->stocked('ORPHAN', '1.0000');
        $this->hold($orphaned, '1.0000', SalesOrderProcurement::class, 999999);
        $ledger = $this->stocked('LEDGER', '2.0000');
        DB::table('inventory_balances')->where('product_variant_id', $ledger->id)->update(['on_hand' => '3.0000']);
        $anomalies = $this->scan();
        $before = $this->snapshot();

        $preview = $this->service()->preview($this->owner, $this->org, $anomalies->pluck('key')->all());
        $this->assertCount(3, $preview);
        $this->assertSame($before, $this->snapshot());

        $selection = [...$this->selection($anomalies), ['key' => 'reserved:999999', 'fingerprint' => 'x']];
        $results = collect($this->service()->apply($this->owner, $this->org, $selection, 'Counted'))->keyBy('key');

        $this->assertCount(4, $results);
        $this->assertSame(['applied' => 2, 'refused' => 1, 'resolved' => 1], $results->countBy('status')->sortKeys()->all());
        $this->assertStock($stranded, '1.0000', '0.0000');
        $this->assertStock($orphaned, '1.0000', '0.0000');
        $this->assertStock($ledger, '3.0000', '0.0000');
        foreach ($results->where('status', 'applied') as $result) {
            $this->assertSame(['1.0000', '0.0000'], [$result['before']['reserved'], $result['after']['reserved']]);
            $this->assertNotNull(AuditLog::query()->find($result['audit_id']));
        }
        $released = AuditLog::query()->where('event', 'inventory.reservation.orphan_released')->sole();
        $this->assertSame('orphan_reservation', $released->new_values['anomaly_type']);
        $this->assertSame('Counted', $released->new_values['reason']);

        $again = collect($this->service()->apply($this->owner, $this->org, $this->selection($anomalies->whereNotNull('repair')), 'Counted'));
        $this->assertSame(['resolved' => 2], $again->countBy('status')->all());
    }

    public function test_an_orphan_and_a_stranded_quantity_on_one_balance_are_both_corrected(): void
    {
        $variant = $this->stocked('BOTH', '3.0000');
        $this->hold($variant, '1.0000', SalesOrderProcurement::class, 999999);
        $this->strand($variant);
        $anomalies = $this->scan();

        $results = $this->service()->apply($this->owner, $this->org, array_reverse($this->selection($anomalies)), 'Counted');

        $this->assertSame(['applied', 'applied'], array_column($results, 'status'));
        $this->assertStock($variant, '3.0000', '0.0000');
    }

    public function test_figures_changed_since_the_preview_are_refused(): void
    {
        $variant = $this->stocked('MOVED', '3.0000');
        $this->strand($variant);
        $reviewed = $this->selection($this->scan());
        $this->hold($variant);

        $results = $this->service()->apply($this->owner, $this->org, $reviewed, 'Counted');

        $this->assertSame(['refused'], array_column($results, 'status'));
        $this->assertSame(__('inventory_integrity.changed_since_preview'), $results[0]['message']);
        $this->assertStock($variant, '3.0000', '2.0000');
    }

    public function test_preview_and_apply_have_separate_permissions(): void
    {
        $variant = $this->stocked('PERM', '1.0000');
        $this->strand($variant);
        $anomalies = $this->scan();
        $previewer = $this->member(['inventory.integrity.view', 'inventory.integrity.preview']);

        $this->assertCount(1, $this->service()->preview($previewer, $this->org, $anomalies->pluck('key')->all()));
        foreach ([
            fn () => $this->service()->apply($previewer, $this->org, $this->selection($anomalies), 'x'),
            fn () => $this->service()->preview($this->member(['inventory.integrity.view']), $this->org, []),
        ] as $call) {
            try {
                $call();
                $this->fail('Must be forbidden.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertStock($variant, '1.0000', '1.0000');
    }

    public function test_only_the_owner_role_receives_the_new_permissions(): void
    {
        $grants = DB::table('role_permission as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('roles as r', 'r.id', '=', 'rp.role_id')->where('p.key', 'like', 'inventory.integrity.%')
            ->where('rp.organization_id', $this->org->id)->distinct()->pluck('r.slug')->all();

        $this->assertSame(['owner'], $grants);
    }

    public function test_records_show_vanished_reservations_and_the_defective_reset_signature(): void
    {
        $variant = $this->stocked('TRACE', '1.0000');
        $this->strand($variant);
        app(AuditLogger::class)->record('organization.data_reset.completed', $this->owner, $this->org, newValues: [
            'scope' => 'sales_and_documents',
            'affected' => ['sales_and_documents.inventory_reservations' => 3, 'sales_and_documents.sales_order_inventory_allocations' => 3],
        ]);

        $records = app(InventoryIntegrityRecords::class)->for($this->org, $this->showroom->id, $variant->id);

        $this->assertSame([['1.0000', 'created']], $records['vanished_reservations']->map(fn ($r) => [$r['quantity'], $r['last_event']])->all());
        $this->assertTrue($records['data_resets']->first()['defective_version']);
    }

    public function test_scheduled_scan_is_read_only_and_notifies_authorized_members_once(): void
    {
        $variant = $this->stocked('SCHED', '1.0000');
        $this->strand($variant);
        $viewer = $this->member(['inventory.integrity.view']);
        $operator = $this->member(['inventory.view', 'inventory.adjust']);
        $stock = array_slice($this->snapshot(), 0, 4);

        $this->artisan('inventory:integrity-scan')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('inventory:integrity-scan')->assertSuccessful();

        $this->assertSame($stock, array_slice($this->snapshot(), 0, 4));
        $this->assertSame(1, UserNotification::query()->where('user_id', $viewer->id)->where('source_type', 'inventory_integrity')->count());
        $this->assertSame(1, UserNotification::query()->where('user_id', $this->owner->id)->where('source_type', 'inventory_integrity')->count());
        $this->assertSame(0, UserNotification::query()->where('user_id', $operator->id)->count());

        $this->strand($this->stocked('SECOND', '1.0000'));
        $this->travel(2)->days();
        $this->artisan('inventory:integrity-scan')->assertSuccessful();
        $this->assertSame(2, UserNotification::query()->where('user_id', $viewer->id)->count());
    }

    public function test_each_organization_chooses_the_scan_frequency(): void
    {
        $monitor = app(InventoryIntegrityMonitor::class);
        $this->assertTrue($monitor->isDue($this->org));
        $monitor->run($this->org, scheduled: true);
        $this->assertFalse($monitor->isDue($this->org));
        $this->travel(1)->days();
        $this->assertTrue($monitor->isDue($this->org));

        $this->org->settings = array_replace($this->org->settings ?? [], ['inventory_integrity' => ['enabled' => true, 'frequency' => 'weekly']]);
        $this->org->save();
        $this->assertFalse($monitor->isDue($this->org->fresh()));
        $this->travel(6)->days();
        $this->assertTrue($monitor->isDue($this->org->fresh()));

        $this->org->settings = array_replace($this->org->settings, ['inventory_integrity' => ['enabled' => false]]);
        $this->org->save();
        $this->assertFalse($monitor->isDue($this->org->fresh()));
    }

    public function test_scan_query_count_does_not_grow_with_the_number_of_healthy_products(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->scan();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->hold($this->stocked('P0', '2.0000'));
        $one = $count();
        for ($i = 1; $i <= 15; $i++) {
            $this->hold($this->stocked("P{$i}", '2.0000'));
        }

        $this->assertSame($one, $count());
        $this->assertLessThan(15, $one);
    }
}
