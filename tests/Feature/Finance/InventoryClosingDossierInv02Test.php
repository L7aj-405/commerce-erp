<?php

namespace Tests\Feature\Finance;

use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryPeriodClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\InventoryExportTestCase;
use ZipArchive;

/** INV-02: the inventory closing part of the accountant dossier and its agreement with the ledger. */
class InventoryClosingDossierInv02Test extends InventoryExportTestCase
{
    private const PERMISSIONS = ['finance.export', 'inventory.periods.view', 'inventory.valuation.view', 'product_cost.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->owner);
    }

    public function test_the_month_of_a_closing_carries_the_snapshot_and_the_reconciliation(): void
    {
        $this->twoClosings();

        $files = $this->dossier('2026-12');

        $this->assertArrayHasKey('Cloture_inventaire_2026-12-29.xlsx', $files);
        $this->assertArrayHasKey('Rapprochement_stock_2026-12-29.xlsx', $files);
        $this->assertArrayNotHasKey('Cloture_inventaire_2026-12_VIDE.txt', $files);
    }

    public function test_the_snapshot_file_agrees_with_the_frozen_rows_and_the_history(): void
    {
        $closure = $this->twoClosings();

        $rows = $this->table($this->dossier('2026-12')['Cloture_inventaire_2026-12-29.xlsx']);

        $snapshots = DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->whereNull('warehouse_id');
        $this->assertCount((clone $snapshots)->count(), $rows['records']);
        $this->assertNumberCell((clone $snapshots)->sum('quantity'), $rows['total']['Quantité']);
        $this->assertNumberCell((clone $snapshots)->sum('value'), $rows['total']['Valeur']);

        $history = $this->history()->quantitiesAsOf($this->organization->id, '2026-12-29');
        $valuation = $this->history()->valuationAsOf($this->organization->id, '2026-12-29');
        foreach (['CAB-HP' => $this->cable, 'STD-MIC' => $this->stand, 'PLG-XLR' => $this->plug] as $sku => $variant) {
            $this->assertNumberCell($history[$this->warehouse->id.':'.$variant->id], $rows['records'][$sku]['Quantité'], $sku);
        }
        $this->assertNumberCell($valuation[$this->cable->id]['value'], $rows['records']['CAB-HP']['Valeur']);
        $this->assertNumberCell($valuation[$this->plug->id]['value'], $rows['records']['PLG-XLR']['Valeur']);
        $this->assertEmptyCell($rows['records']['STD-MIC']['Valeur'], 'unknown value');
        $this->assertSame('Non valorisé (coût inconnu)', $rows['records']['STD-MIC']['Valorisation']);
    }

    public function test_the_reconciliation_file_agrees_with_the_movements_and_valuation_ledgers(): void
    {
        $this->twoClosings();

        $rows = $this->table($this->dossier('2026-12')['Rapprochement_stock_2026-12-29.xlsx']);

        foreach (['CAB-HP' => $this->cable, 'STD-MIC' => $this->stand, 'PLG-XLR' => $this->plug] as $sku => $variant) {
            $record = $rows['records'][$sku];
            $movements = fn () => DB::table('inventory_movements')->where('organization_id', $this->organization->id)->where('product_variant_id', $variant->id);
            // Period of the second closing: the day after the first one (2026-12-28) to 2026-12-29.
            $this->assertNumberCell($movements()->whereDate(DB::raw('COALESCE(occurred_at, created_at)'), '<', '2026-12-28')->sum('quantity'), $record['Ouverture'], "{$sku} opening");
            $this->assertNumberCell($movements()->whereDate(DB::raw('COALESCE(occurred_at, created_at)'), '<=', '2026-12-29')->sum('quantity'), $record['Clôture'], "{$sku} closing");
            $this->assertNumberCell(0, $record['Écart d’identité'], $sku);
        }
        $value = fn (string $until) => DB::table('inventory_valuation_entries')->where('organization_id', $this->organization->id)
            ->where('product_variant_id', $this->cable->id)->where('affects_state', true)->whereDate('effective_date', '<=', $until)->sum('value_delta');
        $this->assertNumberCell($value(self::DAY0), $rows['records']['CAB-HP']['Valeur ouverture']);
        $this->assertNumberCell($value('2026-12-29'), $rows['records']['CAB-HP']['Valeur clôture']);
        $this->assertNumberCell(-3, $rows['records']['CAB-HP']['Ajustements']);
    }

    public function test_a_month_without_a_closing_in_force_gets_an_explicit_empty_file(): void
    {
        $closure = $this->twoClosings();

        $november = $this->dossier('2026-11');
        $this->assertArrayHasKey('Cloture_inventaire_2026-11_VIDE.txt', $november);
        $this->assertStringContainsString('2026-11', $november['Cloture_inventaire_2026-11_VIDE.txt']);
        $this->assertCount(0, preg_grep('/^(Cloture|Rapprochement).*\.xlsx$/', array_keys($november)));

        // A reopened closing is no longer in force.
        app(ManageInventoryPeriodAction::class)->reopen($this->owner, $closure->fresh(), 'Saisie oubliée');
        app(ManageInventoryPeriodAction::class)->reopen($this->owner, InventoryPeriodClosure::query()
            ->where('organization_id', $this->organization->id)->where('status', 'closed')->firstOrFail(), 'Saisie oubliée');
        $this->assertArrayHasKey('Cloture_inventaire_2026-12_VIDE.txt', $this->dossier('2026-12'));
    }

    public function test_the_part_is_refused_without_each_of_its_permissions(): void
    {
        $this->twoClosings();

        foreach (self::PERMISSIONS as $missing) {
            $this->actAsMember(array_values(array_diff(self::PERMISSIONS, [$missing])));
            $this->request('2026-12')->assertForbidden();
        }

        $this->actAsMember(self::PERMISSIONS);
        $this->assertArrayHasKey('Cloture_inventaire_2026-12-29.xlsx', $this->dossier('2026-12'));
    }

    public function test_the_page_offers_the_part_only_to_a_member_who_may_export_it(): void
    {
        $this->actAsMember(['finance.export', 'inventory.periods.view', 'inventory.valuation.view']);
        $this->get(route('finance.accounting-package', ['month' => '2026-12']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.inventoryClosing', false));

        $this->actAsMember(self::PERMISSIONS);
        $this->get(route('finance.accounting-package', ['month' => '2026-12']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.inventoryClosing', true));
    }

    /** Day 0 closed on day 28; then cable -2 (day 28) and -1 (day 29), closed up to day 29. */
    private function twoClosings(): InventoryPeriodClosure
    {
        $this->at('2026-12-28');
        $this->closePeriod(self::DAY0);
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '2');
        $this->at('2026-12-29');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1');
        $this->at('2026-12-30');

        return $this->closePeriod('2026-12-29');
    }

    private function request(string $month): TestResponse
    {
        return $this->get(route('finance.accounting-package.export', ['month' => $month, 'parts' => ['inventory_closing']]));
    }

    /** @return array<string, string> entry name without the package folder => bytes */
    private function dossier(string $month): array
    {
        $response = $this->request($month)->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $files[basename($name)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $files;
    }

    /**
     * The workbook table: records keyed by SKU then by column label, and the total row.
     *
     * @return array{records: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    private function table(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'dossier_test_');
        file_put_contents($path, $bytes);
        $rows = $this->workbookRows($path);
        @unlink($path);

        $header = null;
        $records = [];
        $total = [];
        foreach ($rows as $row) {
            if ($header === null) {
                $header = ($row[0] ?? null) === 'SKU' ? $row : null;

                continue;
            }
            $record = array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), ''));
            if (str_starts_with((string) $record['SKU'], 'Total')) {
                $total = $record;
            } elseif (preg_match('/^[A-Z]{3}-[A-Z]+$/', (string) $record['SKU']) === 1) {
                $records[$record['SKU']] = $record;
            }
        }
        $this->assertNotNull($header, 'Header row not found.');

        return ['records' => $records, 'total' => $total];
    }
}
