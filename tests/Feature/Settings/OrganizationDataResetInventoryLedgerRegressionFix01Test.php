<?php

namespace Tests\Feature\Settings;

use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrganizationDataReset\OrganizationDataResetBlockedException;
use App\Services\OrganizationDataReset\OrganizationDataResetDependencyGraph;
use App\Services\OrganizationDataReset\OrganizationDataResetException;
use App\Services\OrganizationDataReset\OrganizationDataResetExecutor;
use App\Services\OrganizationDataReset\OrganizationDataResetOperation;
use App\Services\OrganizationDataReset\OrganizationDataResetPreviewService;
use App\Services\OrganizationDataReset\OrganizationDataResetScope;
use App\Services\OrganizationDataReset\OrganizationDataResetSequenceGuard;
use App\Services\OrganizationDataReset\Selective\SelectiveResetCategoryRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Support\DocumentTestCase;

/**
 * REGRESSION-FIX-01: a Sales & Documents reset keeps the inventory ledger (valuation, counts, periods), refuses to remove
 * movements of a closed inventory period, and count numbering is a protected sequence.
 */
class OrganizationDataResetInventoryLedgerRegressionFix01Test extends DocumentTestCase
{
    public function test_sales_reset_keeps_the_inventory_ledger_and_unlinks_only_removed_movements(): void
    {
        [$owner, $organization, $store, $warehouse, $variant] = $this->ledgerFixture('Ledger reset');
        $this->openStock($owner, $organization, $warehouse, $variant, '10.0000');
        $openingMovementId = (int) DB::table('inventory_movements')
            ->where('organization_id', $organization->id)
            ->where('movement_type', 'opening')
            ->value('id');
        $openingEntryId = (int) DB::table('inventory_valuation_entries')
            ->where('organization_id', $organization->id)
            ->where('inventory_movement_id', $openingMovementId)
            ->value('id');
        $this->assertGreaterThan(0, $openingEntryId);
        $salesMovementId = $this->salesProcurementMovement($owner, $organization, $store, $warehouse, $variant, now()->toDateString());
        $salesEntryId = DB::table('inventory_valuation_entries')->insertGetId([
            'organization_id' => $organization->id,
            'product_variant_id' => $variant->id,
            'warehouse_id' => $warehouse->id,
            'entry_type' => 'movement',
            'inventory_movement_id' => $salesMovementId,
            'effective_date' => now()->toDateString(),
            'cost_source' => 'unvalued',
            'quantity' => '1.0000',
            'unvalued_quantity_delta' => '1.0000',
            'value_delta' => '0.0000',
            'base_currency_code' => 'MAD',
            'unvalued_reason' => 'missing_price',
            'valued_quantity_after' => '0.0000',
            'unvalued_quantity_after' => '11.0000',
            'value_after' => '0.0000',
            'created_by_user_id' => $owner->id,
            'created_at' => now(),
        ]);

        DB::table('inventory_count_sequences')->insert([
            'organization_id' => $organization->id,
            'year' => 2026,
            'next_number' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sessionId = DB::table('inventory_count_sessions')->insertGetId([
            'organization_id' => $organization->id,
            'warehouse_id' => $warehouse->id,
            'session_number' => 'INV-2026-0006',
            'mode' => 'cut_off',
            'status' => 'posted',
            'count_date' => now()->toDateString(),
            'line_count' => 1,
            'created_by_user_id' => $owner->id,
            'posted_at' => now(),
            'posted_by_user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_count_lines')->insert([
            'organization_id' => $organization->id,
            'inventory_count_session_id' => $sessionId,
            'product_variant_id' => $variant->id,
            'status' => 'posted',
            'snapshot_on_hand' => '10.0000',
            'expected_quantity' => '10.0000',
            'counted_quantity' => '10.0000',
            'variance_quantity' => '0.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // Closed before every movement of this scenario, so the closed-period blocker does not apply.
        $closureId = DB::table('inventory_period_closures')->insertGetId([
            'organization_id' => $organization->id,
            'period_end' => '2026-01-31',
            'status' => 'closed',
            'total_quantity' => '0.0000',
            'snapshot_rows' => 1,
            'closed_by_user_id' => $owner->id,
            'closed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_period_snapshots')->insert([
            'organization_id' => $organization->id,
            'inventory_period_closure_id' => $closureId,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => $variant->id,
            'quantity' => '0.0000',
            'created_at' => now(),
        ]);
        DB::table('inventory_period_locks')->updateOrInsert(
            ['organization_id' => $organization->id],
            ['closed_through' => '2026-01-31', 'created_at' => now(), 'updated_at' => now()],
        );

        $unchangedTables = [
            'inventory_cost_states', 'inventory_count_sequences', 'inventory_count_sessions', 'inventory_count_lines',
            'inventory_period_closures', 'inventory_period_snapshots', 'inventory_period_locks',
        ];
        $before = [];
        foreach ($unchangedTables as $table) {
            $before[$table] = $this->rows($table, $organization);
            $this->assertNotEmpty($before[$table], $table.' fixture is missing.');
        }

        $plan = app(OrganizationDataResetPreviewService::class)->preview($organization, OrganizationDataResetScope::SalesAndDocuments);
        $this->assertTrue($plan->isExecutable(), json_encode($plan->blockers));
        $keys = array_column($plan->operations, 'key');
        $this->assertContains('sales_and_documents.unlink_valuation_movements', $keys);
        $this->assertContains('inventory_valuation_entries.unlink_purchase_order_line', $keys);
        $this->assertSame(1, $plan->counts['sales_and_documents.unlink_valuation_movements']);
        $this->assertNotContains('inventory_count_sequences', array_column($plan->operations, 'table'));
        $deletedTables = array_column(array_filter(
            $plan->operations,
            fn (array $operation) => $operation['action'] === OrganizationDataResetOperation::DELETE,
        ), 'table');
        foreach (['inventory_count_sessions', 'inventory_period_closures', 'inventory_valuation_entries'] as $table) {
            $this->assertNotContains($table, $deletedTables);
        }

        app(OrganizationDataResetExecutor::class)->execute($organization, $owner, $plan);

        $this->assertDatabaseMissing('inventory_movements', ['id' => $salesMovementId]);
        $this->assertDatabaseHas('inventory_movements', ['id' => $openingMovementId]);
        $this->assertDatabaseHas('inventory_valuation_entries', ['id' => $salesEntryId, 'inventory_movement_id' => null]);
        $this->assertDatabaseHas('inventory_valuation_entries', ['id' => $openingEntryId, 'inventory_movement_id' => $openingMovementId]);
        foreach ($unchangedTables as $table) {
            $this->assertSame($before[$table], $this->rows($table, $organization), $table.' changed during the sales reset.');
        }
        $this->assertSame(7, (int) DB::table('inventory_count_sequences')
            ->where('organization_id', $organization->id)->where('year', 2026)->value('next_number'));
    }

    public function test_sales_reset_is_blocked_when_it_would_remove_a_movement_of_a_closed_inventory_period(): void
    {
        [$owner, $organization, $store, $warehouse, $variant] = $this->ledgerFixture('Closed period reset');
        $movementId = $this->salesProcurementMovement($owner, $organization, $store, $warehouse, $variant, '2026-03-10');
        DB::table('inventory_period_locks')->updateOrInsert(
            ['organization_id' => $organization->id],
            ['closed_through' => '2026-03-31', 'created_at' => now(), 'updated_at' => now()],
        );

        $plan = app(OrganizationDataResetPreviewService::class)->preview($organization, OrganizationDataResetScope::SalesAndDocuments);

        $this->assertFalse($plan->isExecutable());
        $blockers = array_column($plan->blockers, null, 'code');
        $this->assertArrayHasKey('sales.closed_inventory_period', $blockers, json_encode($plan->blockers));
        $this->assertSame(1, $blockers['sales.closed_inventory_period']['count']);
        $this->assertSame(['catalog_and_stock'], $blockers['sales.closed_inventory_period']['required_scopes']);

        try {
            app(OrganizationDataResetExecutor::class)->execute($organization, $owner, $plan);
            $this->fail('A reset removing movements of a closed inventory period must be refused.');
        } catch (OrganizationDataResetBlockedException $exception) {
            $this->assertContains('sales.closed_inventory_period', array_column($exception->blockers, 'code'));
        }
        $this->assertDatabaseHas('inventory_movements', ['id' => $movementId, 'organization_id' => $organization->id]);
    }

    /**
     * REGRESSION-FIX-R02: supplier_return_lines (restrict FK to inventory_movements, late in the preferred order) held the
     * movement delete back; meanwhile the reservation graph and customer returns ran, so the movement selection, which
     * recognises sales movements through those rows, affected fewer rows than previewed ("Affected count drifted").
     */
    public function test_the_sales_movement_selection_runs_before_the_rows_it_selects_through(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'Selection order reset');

        $keys = array_column(app(OrganizationDataResetPreviewService::class)
            ->preview($organization, OrganizationDataResetScope::SalesAndDocuments)->operations, 'key');
        $at = fn (string $key) => array_search($key, $keys, true);

        $movements = $at('sales_and_documents.inventory_movements');
        $this->assertIsInt($movements);
        $this->assertLessThan($movements, $at('sales_and_documents.supplier_return_lines'), 'FK child first');
        $this->assertLessThan($movements, $at('sales_and_documents.stock_transfer_lines'), 'FK child first');
        foreach ([
            'sales_and_documents.inventory_reservations', 'sales_and_documents.customer_returns',
            'sales_and_documents.sales_order_procurements', 'sales_and_documents.transfer_graph',
        ] as $source) {
            $this->assertIsInt($at($source), $source);
            $this->assertGreaterThan($movements, $at($source), $source.' ran before the movement selection.');
        }
        $this->assertLessThan($movements, $at('sales_and_documents.woocommerce_stock_tasks'));
    }

    public function test_no_reset_scope_deletes_a_table_before_an_operation_that_selects_through_it(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'Selection order all scopes');

        foreach (OrganizationDataResetScope::cases() as $scope) {
            $operations = array_map(fn (array $row) => new OrganizationDataResetOperation(
                $row['key'], OrganizationDataResetScope::from($row['scope']), $row['table'], $row['action'], $row['column'],
            ), app(OrganizationDataResetPreviewService::class)->preview($organization, $scope)->operations);

            foreach ($operations as $selectorIndex => $selector) {
                $through = OrganizationDataResetDependencyGraph::tablesSelectedThrough($selector);
                foreach ($operations as $index => $operation) {
                    if ($index < $selectorIndex && array_intersect($through, OrganizationDataResetDependencyGraph::tablesDeletedBy($operation)) !== []) {
                        $this->fail("[{$scope->value}] {$operation->key} deletes rows {$selector->key} selects through, before it runs.");
                    }
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    public function test_count_numbering_is_a_protected_sequence(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'Count numbering reset');

        foreach (OrganizationDataResetScope::cases() as $scope) {
            $plan = app(OrganizationDataResetPreviewService::class)->preview($organization, $scope);
            $this->assertNotEmpty($plan->operations, $scope->value);
            $this->assertNotContains('inventory_count_sequences', array_column($plan->operations, 'table'), $scope->value);
        }

        $guard = app(OrganizationDataResetSequenceGuard::class);
        $this->assertContains('inventory_count_sequences', $guard->protectedTables());

        $this->expectException(OrganizationDataResetException::class);
        $guard->assertOperationsSafe([
            new OrganizationDataResetOperation('x', OrganizationDataResetScope::CatalogAndStock, 'inventory_count_sequences'),
        ]);
    }

    public function test_selective_reset_preserves_the_inventory_ledger_tables(): void
    {
        $protected = app(SelectiveResetCategoryRegistry::class)->protectedTables();

        foreach ([
            'inventory_valuation_entries', 'inventory_cost_states', 'inventory_opening_valuations', 'inventory_opening_valuation_lines',
            'inventory_count_sessions', 'inventory_count_lines', 'inventory_count_entries', 'inventory_count_approvals',
            'inventory_period_closures', 'inventory_period_snapshots', 'inventory_period_locks',
        ] as $table) {
            $this->assertContains($table, $protected);
        }
    }

    /** @return array{User, Organization, Store, Warehouse, ProductVariant} */
    private function ledgerFixture(string $name): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, $name);
        // Declared test data: fiscal protection is not the subject of these scenarios.
        $organization->forceFill(['fiscal_data_mode' => 'test'])->save();
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Ledger product')->variants->firstOrFail();
        $this->activate($owner, $organization, $store);

        return [$owner, $organization, $store, $warehouse, $variant];
    }

    /** A received sales-order procurement and its stock movement, both removed by the Sales & Documents reset. */
    private function salesProcurementMovement(User $owner, Organization $organization, Store $store, Warehouse $warehouse, ProductVariant $variant, string $occurredAt): int
    {
        $order = $this->createDraftOrder($owner, $organization, $store);
        $line = $this->addCatalogLine($owner, $order, $variant, $warehouse);
        $supplierId = DB::table('suppliers')->insertGetId([
            'organization_id' => $organization->id,
            'name' => 'Preserved supplier',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $procurementId = DB::table('sales_order_procurements')->insertGetId([
            'organization_id' => $organization->id,
            'store_id' => $store->id,
            'procurement_number' => 'APV-LEDGER-001',
            'supplier_id' => $supplierId,
            'sales_order_id' => $order->id,
            'sales_order_line_id' => $line->id,
            'product_variant_id' => $variant->id,
            'quantity' => '1.0000',
            'status' => 'received',
            'supplier_availability_status' => 'confirmed_available',
            'received_at' => now(),
            'receiving_warehouse_id' => $warehouse->id,
            'created_by_user_id' => $owner->id,
            'received_by_user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('inventory_movements')->insertGetId([
            'organization_id' => $organization->id,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => $variant->id,
            'movement_type' => 'supplier_receipt',
            'quantity' => '1.0000',
            'quantity_before' => '10.0000',
            'quantity_after' => '11.0000',
            'reference_type' => SalesOrderProcurement::class,
            'reference_id' => $procurementId,
            'reference' => $order->order_number,
            'reason' => 'Sales procurement fixture',
            'performed_by_user_id' => $owner->id,
            'occurred_at' => $occurredAt,
            'created_at' => now(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $table, Organization $organization): array
    {
        $orderBy = in_array($table, ['inventory_count_sequences', 'inventory_period_locks'], true) ? 'organization_id' : 'id';

        return DB::table($table)->where('organization_id', $organization->id)->orderBy($orderBy)
            ->get()->map(fn (object $row) => (array) $row)->all();
    }
}
