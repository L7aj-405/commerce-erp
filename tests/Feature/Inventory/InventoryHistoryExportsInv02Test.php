<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Actions\Inventory\TransferInventoryAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryCountSession;
use App\Models\InventoryPeriodClosure;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Inventory\InventoryHistoryViews;
use App\Services\Sandbox\SandboxContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventoryExportTestCase;

/**
 * INV-01 / INV-02: the five Export Studio inventory reports. History scenario: day 0 (2026-12-27) cable 10 @ 10, stand 5
 * without cost, plug 3 @ 2, gift 4 @ genuine zero, legacy 2 without valuation history; day 28 cable 4 moved to the annex
 * and 2 adjusted out; today is day 29.
 */
class InventoryHistoryExportsInv02Test extends InventoryExportTestCase
{
    private const REPORTS = [
        'inventory_as_of', 'inventory_period_reconciliation', 'inventory_annual_comparison',
        'inventory_period_snapshot', 'inventory_count_variances',
    ];

    private const UNVALUED = 'Non valorisé (coût inconnu)';

    private const UNTRACKED = 'Non suivi (sans historique)';

    private const AS_OF = ['sku', 'warehouse', 'quantity', 'valued_quantity', 'unvalued_quantity', 'untracked_quantity', 'average', 'value', 'valuation_status'];

    private const VARIANCES = ['sku', 'session', 'count_date', 'warehouse', 'expected', 'counted', 'variance', 'approvers', 'movement', 'variance_value'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->owner);
    }

    public function test_the_as_of_export_applies_the_date_and_keeps_unknown_apart_from_zero(): void
    {
        $this->historyScenario();

        $rows = collect($this->exportRecords('inventory_as_of', self::AS_OF, ['date' => '2026-12-28']))->keyBy('sku');

        $this->assertCount(5, $rows);
        $this->assertCount(count($this->views()->asOf($this->organization, '2026-12-28', 'variant', [], true)), $rows);
        $this->assertNumberCell(8, $rows['CAB-HP']['quantity']);
        $this->assertNumberCell(10, $rows['CAB-HP']['average']);
        $this->assertNumberCell(80, $rows['CAB-HP']['value']);
        $this->assertNumberCell(5, $rows['STD-MIC']['unvalued_quantity']);
        $this->assertEmptyCell($rows['STD-MIC']['value'], 'unknown value');
        $this->assertEmptyCell($rows['STD-MIC']['average'], 'unknown average');
        $this->assertSame(self::UNVALUED, $rows['STD-MIC']['valuation_status']);
        $this->assertNumberCell(0, $rows['GIF-ZERO']['value'], 'a genuine zero cost is a number');
        $this->assertNumberCell(0, $rows['GIF-ZERO']['average']);
        $this->assertNumberCell(2, $rows['LEG-OLD']['untracked_quantity']);
        $this->assertEmptyCell($rows['LEG-OLD']['value'], 'untracked value');
        $this->assertSame(self::UNTRACKED, $rows['LEG-OLD']['valuation_status']);

        $dayZero = collect($this->exportRecords('inventory_as_of', self::AS_OF, ['date' => self::DAY0]))->keyBy('sku');
        $this->assertNumberCell(10, $dayZero['CAB-HP']['quantity']);
        $this->assertNumberCell(100, $dayZero['CAB-HP']['value']);
    }

    public function test_the_as_of_totals_and_report_date_are_printed(): void
    {
        $this->historyScenario();

        $rows = $this->workbook($this->postJson('/exports/inventory_as_of/download', [
            'config' => $this->exportConfig(['sku', 'quantity', 'value'], mode: 'professional'), 'filters' => ['date' => '2026-12-28'],
        ])->assertOk());

        $this->assertContains('À la date : 2026-12-28', array_column($rows, 0));
        $total = $this->totalRow($rows);
        $this->assertNumberCell(22, $total[1]); // 8 + 5 + 3 + 4 + 2
        $this->assertNumberCell(86, $total[2]); // 80 + 6 + 0
    }

    public function test_the_as_of_export_by_warehouse_gives_quantities_without_values(): void
    {
        $this->historyScenario();

        $rows = collect($this->exportRecords('inventory_as_of', self::AS_OF, ['group' => 'variant_warehouse']));

        $this->assertCount(6, $rows);
        $cable = $rows->where('sku', 'CAB-HP')->keyBy('warehouse');
        $this->assertNumberCell(4, $cable['Dépôt A']['quantity']);
        $this->assertNumberCell(4, $cable['Dépôt B']['quantity']);
        foreach ($rows as $row) {
            foreach (['valued_quantity', 'unvalued_quantity', 'untracked_quantity', 'average', 'value', 'valuation_status'] as $key) {
                $this->assertEmptyCell($row[$key], "{$row['sku']} {$key}");
            }
        }

        $annex = $this->exportRecords('inventory_as_of', self::AS_OF, ['warehouse' => (string) $this->annex->id]);
        $this->assertCount(1, $annex);
        $this->assertSame('Dépôt B', $annex[0]['warehouse']);
        $this->assertNumberCell(4, $annex[0]['quantity']);
        $this->assertEmptyCell($annex[0]['value']);
    }

    public function test_the_search_filter_restricts_the_rows(): void
    {
        $this->historyScenario();

        $rows = $this->exportRecords('inventory_as_of', ['sku', 'quantity'], ['search' => 'CAB-HP']);

        $this->assertSame(['CAB-HP'], array_column($rows, 'sku'));
    }

    public function test_the_reconciliation_export_follows_the_requested_period(): void
    {
        $this->historyScenario();
        $columns = ['sku', 'opening_quantity', 'adjustments', 'transfers_in', 'transfers_out', 'closing_quantity', 'identity_gap',
            'opening_value', 'closing_value', 'valuation_status'];
        $filters = ['from' => '2026-12-28', 'to' => '2026-12-28'];

        $rows = collect($this->exportRecords('inventory_period_reconciliation', $columns, $filters))->keyBy('sku');

        $expected = $this->views()->reconciliation($this->organization, '2026-12-28', '2026-12-28', 'variant', [], true);
        $this->assertCount(count($expected['rows']), $rows);
        foreach ($expected['rows'] as $row) {
            $this->assertNumberCell($row['closing_quantity'], $rows[$row['sku']]['closing_quantity'], $row['sku']);
            $this->assertNumberCell(0, $rows[$row['sku']]['identity_gap'], $row['sku']);
        }
        $this->assertNumberCell(10, $rows['CAB-HP']['opening_quantity']);
        $this->assertNumberCell(-2, $rows['CAB-HP']['adjustments']);
        $this->assertNumberCell(4, $rows['CAB-HP']['transfers_in']);
        $this->assertNumberCell(-4, $rows['CAB-HP']['transfers_out']);
        $this->assertNumberCell(100, $rows['CAB-HP']['opening_value']);
        $this->assertNumberCell(80, $rows['CAB-HP']['closing_value']);
        $this->assertEmptyCell($rows['STD-MIC']['closing_value']);
        $this->assertSame(self::UNVALUED, $rows['STD-MIC']['valuation_status']);
        $this->assertSame(self::UNTRACKED, $rows['LEG-OLD']['valuation_status']);
        $this->assertNumberCell(0, $rows['GIF-ZERO']['closing_value']);

        $sheet = $this->workbook($this->postJson('/exports/inventory_period_reconciliation/download', [
            'config' => $this->exportConfig(['sku', 'opening_quantity', 'closing_quantity', 'opening_value', 'closing_value'], mode: 'professional'),
            'filters' => $filters,
        ])->assertOk());
        $this->assertContains('Période : 2026-12-28 — 2026-12-28', array_column($sheet, 0));
        $total = $this->totalRow($sheet);
        foreach ([1 => 'opening_quantity', 2 => 'closing_quantity', 3 => 'opening_value', 4 => 'closing_value'] as $index => $key) {
            $this->assertNumberCell($expected['totals'][$key], $total[$index], $key);
        }
    }

    public function test_the_reconciliation_by_warehouse_has_no_values(): void
    {
        $this->historyScenario();

        $rows = collect($this->exportRecords('inventory_period_reconciliation', ['sku', 'warehouse', 'closing_quantity', 'opening_value', 'closing_value'],
            ['from' => '2026-12-28', 'to' => '2026-12-28', 'group' => 'variant_warehouse']));

        $cable = $rows->where('sku', 'CAB-HP')->keyBy('warehouse');
        $this->assertNumberCell(4, $cable['Dépôt A']['closing_quantity']);
        $this->assertNumberCell(4, $cable['Dépôt B']['closing_quantity']);
        foreach ($rows as $row) {
            $this->assertEmptyCell($row['opening_value']);
            $this->assertEmptyCell($row['closing_value']);
        }
    }

    public function test_the_annual_comparison_applies_the_year_and_the_class_filter(): void
    {
        $this->historyScenario();
        $this->at('2027-01-04');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1');
        $this->at('2027-01-05');
        $columns = ['sku', 'previous_closing_quantity', 'current_closing_quantity', 'quantity_change', 'previous_closing_value',
            'current_closing_value', 'value_change', 'valuation_status'];

        $rows = collect($this->exportRecords('inventory_annual_comparison', $columns, ['year' => '2027']))->keyBy('sku');

        $this->assertCount(count($this->views()->comparison($this->organization, 2027, 'variant', [], true)['rows']), $rows);
        $this->assertCount(5, $rows);
        $this->assertNumberCell(8, $rows['CAB-HP']['previous_closing_quantity']);
        $this->assertNumberCell(7, $rows['CAB-HP']['current_closing_quantity']);
        $this->assertNumberCell(-1, $rows['CAB-HP']['quantity_change']);
        $this->assertNumberCell(80, $rows['CAB-HP']['previous_closing_value']);
        $this->assertNumberCell(70, $rows['CAB-HP']['current_closing_value']);
        $this->assertNumberCell(-10, $rows['CAB-HP']['value_change']);
        foreach (['previous_closing_value', 'current_closing_value', 'value_change'] as $key) {
            $this->assertEmptyCell($rows['STD-MIC'][$key], $key);
        }
        $this->assertSame(self::UNVALUED, $rows['STD-MIC']['valuation_status']);
        $this->assertNumberCell(0, $rows['GIF-ZERO']['current_closing_value']);

        $adjusted = $this->exportRecords('inventory_annual_comparison', ['sku'], ['year' => '2027', 'class' => 'adjusted']);
        $this->assertSame(['CAB-HP'], array_column($adjusted, 'sku'));

        $sheet = $this->workbook($this->postJson('/exports/inventory_annual_comparison/download', [
            'config' => $this->exportConfig(['sku', 'previous_closing_quantity', 'current_closing_quantity'], mode: 'professional'),
            'filters' => ['year' => '2027'],
        ])->assertOk());
        $this->assertContains('Années : 2026 / 2027', array_column($sheet, 0));
        $total = $this->totalRow($sheet);
        $this->assertNumberCell(22, $total[1]);
        $this->assertNumberCell(21, $total[2]);
    }

    public function test_the_snapshot_export_lists_the_frozen_rows_of_the_chosen_closing_and_level(): void
    {
        $this->historyScenario();
        $first = $this->closePeriod(self::DAY0);
        $this->closePeriod('2026-12-28');
        $columns = ['sku', 'warehouse', 'quantity', 'value', 'untracked_quantity', 'valuation_status'];

        // Default: the latest closing in force, organisation level.
        $rows = collect($this->exportRecords('inventory_period_snapshot', $columns))->keyBy('sku');
        $latest = InventoryPeriodClosure::query()->where('organization_id', $this->organization->id)->orderByDesc('period_end')->first();
        $this->assertCount($this->views()->snapshotQuery($latest, 'organisation')->count(), $rows);
        $this->assertNumberCell(8, $rows['CAB-HP']['quantity']);
        $this->assertNumberCell(80, $rows['CAB-HP']['value']);
        $this->assertEmptyCell($rows['STD-MIC']['value']);
        $this->assertSame(self::UNVALUED, $rows['STD-MIC']['valuation_status']);
        $this->assertNumberCell(0, $rows['GIF-ZERO']['value']);
        $this->assertNumberCell(2, $rows['LEG-OLD']['untracked_quantity']);
        $this->assertEmptyCell($rows['LEG-OLD']['value']);
        $this->assertSame(self::UNTRACKED, $rows['LEG-OLD']['valuation_status']);

        $older = collect($this->exportRecords('inventory_period_snapshot', $columns, ['closure' => (string) $first->id]))->keyBy('sku');
        $this->assertNumberCell(10, $older['CAB-HP']['quantity']);
        $this->assertNumberCell(100, $older['CAB-HP']['value']);

        $warehouses = collect($this->exportRecords('inventory_period_snapshot', $columns, ['level' => 'warehouse']));
        $this->assertCount($this->views()->snapshotQuery($latest, 'warehouse')->count(), $warehouses);
        $this->assertNumberCell(4, $warehouses->where('sku', 'CAB-HP')->keyBy('warehouse')['Dépôt B']['quantity']);
        foreach ($warehouses as $row) {
            $this->assertEmptyCell($row['value'], 'no value per warehouse');
            $this->assertEmptyCell($row['valuation_status']);
        }

        $sheet = $this->workbook($this->postJson('/exports/inventory_period_snapshot/download', [
            'config' => $this->exportConfig(['sku', 'quantity', 'value'], mode: 'professional'),
        ])->assertOk());
        $this->assertContains('Clôture au : 2026-12-28', array_column($sheet, 0));
        $total = $this->totalRow($sheet);
        $this->assertNumberCell(22, $total[1]);
        $this->assertNumberCell(86, $total[2]);
    }

    public function test_the_count_variance_export_lists_lines_with_their_source_documents(): void
    {
        [$main, $annex, $approver] = $this->countScenario();
        $filters = ['from' => self::DAY0, 'to' => self::DAY0];

        $rows = $this->exportRecords('inventory_count_variances', self::VARIANCES, $filters);

        $this->assertSame(['CAB-HP', 'GIF-ZERO', 'STD-MIC', 'PLG-XLR'], array_column($rows, 'sku'));
        $bySku = array_column($rows, null, 'sku');
        $this->assertSame($main->session_number, $bySku['CAB-HP']['session']);
        $this->assertSame($annex->session_number, $bySku['PLG-XLR']['session']);
        $this->assertSame('#'.$this->line($main, $this->cable)->posted_movement_id, $bySku['CAB-HP']['movement']);
        $this->assertSame('#'.$this->line($annex, $this->plug)->posted_movement_id, $bySku['PLG-XLR']['movement']);
        $this->assertSame($approver->name, $bySku['CAB-HP']['approvers']);
        $this->assertInstanceOf(DateTimeInterface::class, $bySku['CAB-HP']['count_date']);
        $this->assertSame(self::DAY0, $bySku['CAB-HP']['count_date']->format('Y-m-d'));
        $this->assertNumberCell(10, $bySku['CAB-HP']['expected']);
        $this->assertNumberCell(8, $bySku['CAB-HP']['counted']);
        $this->assertNumberCell(-2, $bySku['CAB-HP']['variance']);
        $this->assertNumberCell(-20, $bySku['CAB-HP']['variance_value']);
        $this->assertEmptyCell($bySku['STD-MIC']['variance_value'], 'unknown value');
        $this->assertNumberCell(0, $bySku['GIF-ZERO']['variance_value'], 'zero cost is a number');
        $this->assertNumberCell(-2, $bySku['PLG-XLR']['variance_value']);

        $this->assertCount(5, $this->exportRecords('inventory_count_variances', ['sku'], $filters + ['lines' => 'all']));
        $annexOnly = $this->exportRecords('inventory_count_variances', ['sku'], $filters + ['warehouse' => (string) $this->annex->id]);
        $this->assertSame(['PLG-XLR'], array_column($annexOnly, 'sku'));

        $sheet = $this->workbook($this->postJson('/exports/inventory_count_variances/download', [
            'config' => $this->exportConfig(['sku', 'expected', 'counted', 'variance'], mode: 'professional'), 'filters' => $filters,
        ])->assertOk());
        $total = $this->totalRow($sheet);
        $this->assertNumberCell(21, $total[1]);
        $this->assertNumberCell(18, $total[2]);
        $this->assertNumberCell(-3, $total[3]);

        $reconciliation = array_column($this->exportRecords('inventory_period_reconciliation', ['sku', 'count_sessions'], $filters), 'count_sessions', 'sku');
        $this->assertSame($main->session_number, $reconciliation['CAB-HP']);
    }

    public function test_blind_sessions_and_values_are_hidden_from_a_plain_viewer(): void
    {
        $this->countScenario();
        $filters = ['from' => self::DAY0, 'to' => self::DAY0];
        $this->actAsMember(['inventory.counts.view']);

        $this->assertNotContains('variance_value', $this->columnKeys('inventory_count_variances'));
        $rows = $this->exportRecords('inventory_count_variances', ['sku'], $filters);
        $this->assertSame(['CAB-HP', 'GIF-ZERO', 'STD-MIC'], array_column($rows, 'sku'));
        $this->postJson('/exports/inventory_count_variances/download', ['config' => $this->exportConfig(['variance_value']), 'filters' => $filters])
            ->assertStatus(422)->assertJsonValidationErrors('columns');

        foreach (['inventory.counts.manage', 'inventory.counts.approve'] as $permission) {
            $this->actAsMember(['inventory.counts.view', $permission]);
            $this->assertCount(4, $this->exportRecords('inventory_count_variances', ['sku'], $filters), $permission);
        }
    }

    public function test_value_columns_need_both_the_valuation_and_the_cost_permission(): void
    {
        $this->historyScenario();
        $this->closePeriod('2026-12-28');
        $hidden = ['value', 'average', 'opening_value', 'closing_value', 'opening_average', 'closing_average',
            'previous_closing_value', 'current_closing_value', 'value_change', 'valuation_status'];
        $reports = array_diff(self::REPORTS, ['inventory_count_variances']);

        foreach ([[], ['inventory.valuation.view'], ['product_cost.view']] as $extra) {
            $this->actAsMember(['inventory.periods.view', ...$extra]);
            foreach ($reports as $report) {
                $this->assertSame([], array_values(array_intersect($hidden, $this->columnKeys($report))), $report);
                $value = $report === 'inventory_annual_comparison' ? 'current_closing_value' : ($report === 'inventory_period_reconciliation' ? 'closing_value' : 'value');
                $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig(['sku', $value]), 'filters' => ['year' => '2026']])
                    ->assertStatus(422)->assertJsonValidationErrors('columns');
                $this->assertNotEmpty($this->exportRecords($report, ['sku'], ['year' => '2026']), $report);
            }
        }

        $this->actAsMember(['inventory.periods.view', 'inventory.valuation.view', 'product_cost.view']);
        $this->assertContains('value', $this->columnKeys('inventory_as_of'));
    }

    public function test_each_report_needs_its_own_view_permission(): void
    {
        $this->actAsMember(['inventory.view', 'inventory.valuation.view', 'product_cost.view']);

        foreach (self::REPORTS as $report) {
            $this->getJson("/exports/{$report}/options")->assertForbidden();
            $this->postJson("/exports/{$report}/preview", ['config' => $this->exportConfig(['sku'])])->assertForbidden();
            $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig(['sku'])])->assertForbidden();
        }
    }

    public function test_the_reports_are_refused_in_test_mode(): void
    {
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $this->get(route('inventory.stock.index'))->assertOk();
        $this->assertTrue(app(SandboxContext::class)->isSandbox(), 'Fixture: the request context is Test Mode.');

        foreach (self::REPORTS as $report) {
            $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig(['sku'])])->assertForbidden();
        }
    }

    public function test_invalid_filters_are_refused_with_a_validation_error(): void
    {
        $this->historyScenario();
        $cases = [
            ['inventory_as_of', ['date' => '28/12/2026'], 'date'],
            ['inventory_as_of', ['date' => '2026-12-30'], 'date'],
            ['inventory_as_of', ['warehouse' => '999999'], 'warehouse'],
            ['inventory_as_of', ['group' => 'store'], 'group'],
            ['inventory_period_reconciliation', ['from' => '2026-12-29', 'to' => '2026-12-28'], 'to'],
            ['inventory_period_reconciliation', ['from' => '2023-01-01', 'to' => '2026-12-28'], 'to'],
            ['inventory_annual_comparison', ['year' => '1999'], 'year'],
            ['inventory_annual_comparison', ['year' => '2027'], 'year'],
            ['inventory_annual_comparison', ['class' => 'other'], 'class'],
            ['inventory_period_snapshot', ['closure' => '999999'], 'closure'],
            ['inventory_period_snapshot', ['level' => 'store'], 'level'],
            ['inventory_count_variances', ['from' => '2026-12-29', 'to' => '2026-12-28'], 'to'],
            ['inventory_count_variances', ['warehouse' => 'abc'], 'warehouse'],
            ['inventory_count_variances', ['lines' => 'some'], 'lines'],
        ];

        foreach ($cases as [$report, $filters, $error]) {
            $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig(['sku']), 'filters' => $filters])
                ->assertStatus(422)->assertJsonValidationErrors($error);
        }
    }

    public function test_identifiers_of_another_organisation_are_refused(): void
    {
        $this->historyScenario();
        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner);
        $warehouse = $this->createWarehouse($other, 'Dépôt tiers');
        $this->activate($otherOwner, $other, $this->createStore($other, $otherOwner));
        $closure = app(ManageInventoryPeriodAction::class)->close($otherOwner, $other->fresh(), self::DAY0);
        $this->actAs($this->owner);

        $this->postJson('/exports/inventory_period_snapshot/download', ['config' => $this->exportConfig(['sku']), 'filters' => ['closure' => (string) $closure->id]])
            ->assertStatus(422)->assertJsonValidationErrors('closure');
        foreach (['inventory_as_of', 'inventory_count_variances'] as $report) {
            $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig(['sku']), 'filters' => ['warehouse' => (string) $warehouse->id]])
                ->assertStatus(422)->assertJsonValidationErrors('warehouse');
        }
    }

    public function test_every_history_report_renders_a_pdf(): void
    {
        $this->historyScenario();
        $this->closePeriod('2026-12-28');

        foreach ([
            'inventory_as_of' => [['sku', 'quantity', 'value'], []],
            'inventory_period_reconciliation' => [['sku', 'closing_quantity', 'closing_value'], []],
            'inventory_annual_comparison' => [['sku', 'current_closing_quantity', 'current_closing_value'], ['year' => '2026']],
            'inventory_period_snapshot' => [['sku', 'quantity', 'value'], []],
        ] as $report => [$columns, $filters]) {
            $this->assertPdf($report, $columns, $filters);
        }
    }

    public function test_the_count_variance_report_renders_a_pdf(): void
    {
        $this->countScenario();

        $this->assertPdf('inventory_count_variances', ['sku', 'session', 'variance', 'movement'], ['from' => self::DAY0, 'to' => self::DAY0]);
    }

    /** 5 scenario articles + 501: over the 500-record PDF ceiling, well under the Excel one. */
    public function test_a_pdf_over_the_limit_is_refused_and_excel_keeps_every_row(): void
    {
        $this->historyScenario();
        $this->bulkMovements($this->bulkVariants(501));

        foreach ([
            'inventory_as_of' => [],
            'inventory_period_reconciliation' => [],
            'inventory_annual_comparison' => ['year' => '2026'],
        ] as $report => $filters) {
            $this->assertTooLong($report, 'pdf', 500, $filters);
            $this->assertCount(506, $this->exportRecords($report, ['sku'], $filters), "{$report} must not be shortened");
        }
    }

    /** 20 001 snapshot rows are raw copies of one row: only the size check is under test. */
    public function test_a_snapshot_over_the_excel_limit_is_refused_never_truncated(): void
    {
        $this->historyScenario();
        $closure = $this->closePeriod('2026-12-28');
        $row = (array) DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->whereNull('warehouse_id')->first();
        unset($row['id']);
        $missing = 20001 - DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->whereNull('warehouse_id')->count();
        foreach (array_chunk(array_fill(0, $missing, $row), 500) as $chunk) {
            DB::table('inventory_period_snapshots')->insert($chunk);
        }

        $this->assertTooLong('inventory_period_snapshot', 'xlsx', 20000);
        $this->assertTooLong('inventory_period_snapshot', 'pdf', 500);
    }

    public function test_a_count_variance_pdf_over_the_limit_is_refused_and_excel_keeps_every_line(): void
    {
        $session = $this->started([$this->plug]);
        $this->bulkCountLines($session, $this->bulkVariants(500), ['variance_quantity' => '1', 'expected_quantity' => '0', 'counted_quantity' => '1']);
        DB::table('inventory_count_lines')->where('inventory_count_session_id', $session->id)->update(['variance_quantity' => '1']);
        DB::table('inventory_count_sessions')->where('id', $session->id)->update(['status' => 'posted']);

        $this->assertTooLong('inventory_count_variances', 'pdf', 500);
        $this->assertCount(501, $this->exportRecords('inventory_count_variances', ['sku']));
    }

    private function historyScenario(): void
    {
        $this->gift();
        $legacy = $this->createProduct($this->organization, 'Ancien', 'LEG-OLD')->variants->firstOrFail();
        $this->rawMovement($this->organization, $this->warehouse, $legacy, '2', self::DAY0);
        $this->at('2026-12-28');
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '4', 'Réassort');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '2');
        $this->at('2026-12-29');
    }

    private function gift(): void
    {
        $gift = $this->createProduct($this->organization, 'Cadeau', 'GIF-ZERO')->variants->firstOrFail();
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->warehouse, $gift, '4', 'Ouverture', null, '0', true);
    }

    /** @return array{InventoryCountSession, InventoryCountSession, User} visible session of warehouse A, blind session of the annex */
    private function countScenario(): array
    {
        $this->gift();
        $gift = ProductVariant::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('sku', 'GIF-ZERO')->firstOrFail();
        $this->opening($this->plug, '2', '2', $this->annex);
        $approver = $this->approver();
        $this->actAs($this->owner);

        $main = $this->started([], ['blind' => false]);
        foreach ([[$this->cable, '8'], [$this->stand, '6'], [$this->plug, '3'], [$gift, '3']] as [$variant, $quantity]) {
            $this->record($main, $variant, $quantity);
        }
        $main = $this->submit($main);
        $this->approve($main, $approver);
        $main = $this->postCount($main);

        $annex = $this->started([], ['warehouse_id' => $this->annex->id, 'blind' => true]);
        $this->record($annex, $this->plug, '1');
        $annex = $this->submit($annex);
        $this->approve($annex, $approver);
        $annex = $this->postCount($annex);
        $this->actAs($this->owner);

        return [$main, $annex, $approver];
    }

    private function views(): InventoryHistoryViews
    {
        return app(InventoryHistoryViews::class);
    }

    /** @return list<string> */
    private function columnKeys(string $report): array
    {
        return array_column($this->getJson("/exports/{$report}/options")->assertOk()->json('columns'), 'key');
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return list<mixed>
     */
    private function totalRow(array $rows): array
    {
        foreach ($rows as $row) {
            if (str_starts_with((string) (is_string($row[0] ?? null) ? $row[0] : ''), 'Total')) {
                return $row;
            }
        }
        $this->fail('No total row in the workbook.');
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $filters
     */
    private function assertPdf(string $report, array $columns, array $filters): void
    {
        $response = $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig($columns, 'pdf', 'professional'), 'filters' => $filters])->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('content-type'), $report);
        $this->assertStringStartsWith('%PDF', (string) $response->getContent(), $report);
    }

    /** @param  array<string, mixed>  $filters */
    private function assertTooLong(string $report, string $format, int $limit, array $filters = []): void
    {
        $response = $this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig(['sku'], $format), 'filters' => $filters])
            ->assertStatus(422)->assertJsonValidationErrors('rows');

        $this->assertStringContainsString("La sélection dépasse {$limit} lignes", $response->json('errors.rows.0'), "{$report} {$format}");
    }
}
