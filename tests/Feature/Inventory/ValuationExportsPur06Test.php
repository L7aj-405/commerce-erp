<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ManualStockAdjustmentAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\QuotationTestCase;

/** PUR-06 T07: valuation exports (export = screen) and the cost columns of the movement journal. */
class ValuationExportsPur06Test extends QuotationTestCase
{
    private const REPORTS = ['inventory_valuation', 'inventory_valuation_entries', 'purchase_price_differences'];

    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private TaxRate $tax;

    private ProductVariant $alpha;

    private ProductVariant $beta;

    private ProductVariant $gamma;

    private PurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true, 'platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->tax = $this->createTaxRate($this->organization, 'TVA 0', '0.0000');
        $this->alpha = $this->createProduct($this->organization, 'Alpha', 'VAL-A')->variants->firstOrFail();
        $this->beta = $this->createProduct($this->organization, 'Beta', 'VAL-B')->variants->firstOrFail();
        $this->gamma = $this->createProduct($this->organization, 'Gamma', 'VAL-C')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->actingAs($this->owner);
        $this->scenario();
    }

    public function test_the_valuation_export_leaves_the_value_of_unvalued_stock_empty(): void
    {
        $rows = $this->export('inventory_valuation', ['sku', 'valued_quantity', 'unvalued_quantity', 'average', 'value']);

        $this->assertCount(4, $rows);
        $this->assertEquals(['VAL-A', 6, 0, 12.5, 75], $rows[1]);
        $this->assertEquals(['VAL-B', 2, 0, 12, 24], $rows[2]);
        $this->assertSame('VAL-C', $rows[3][0]);
        $this->assertEquals(3, $rows[3][2]);
        $this->assertSame('', (string) ($rows[3][3] ?? ''));
        $this->assertSame('', (string) ($rows[3][4] ?? ''));
    }

    public function test_the_journal_export_lists_the_entries_of_each_article(): void
    {
        $rows = collect(array_slice($this->export('inventory_valuation_entries', ['sku', 'valued_delta', 'unvalued_delta', 'value_delta']), 1));

        $alpha = $rows->where(0, 'VAL-A')->values();
        $this->assertCount(2, $alpha);
        // Newest first: the adjustment out, then the declared opening.
        $this->assertEquals([-4, 0, -50], array_slice($alpha[0], 1));
        $this->assertEquals([10, 0, 125], array_slice($alpha[1], 1));
        $gamma = $rows->where(0, 'VAL-C')->values();
        $this->assertCount(1, $gamma);
        $this->assertEquals(3, $gamma[0][2]);
        $this->assertSame('', (string) ($gamma[0][3] ?? ''));
    }

    public function test_the_price_difference_export_splits_stock_and_expense(): void
    {
        $rows = $this->export('purchase_price_differences', ['product', 'order', 'quantity', 'received_cost', 'invoice_cost', 'stock_part', 'expense_part']);

        $this->assertCount(2, $rows);
        $this->assertStringStartsWith('Beta', $rows[1][0]);
        $this->assertSame($this->po->purchase_order_number, $rows[1][1]);
        $this->assertEquals([2, 10, 12, 4, 0], array_slice($rows[1], 2));
    }

    public function test_every_valuation_report_previews_and_downloads_with_every_template(): void
    {
        foreach (self::REPORTS as $report) {
            $this->travel(61)->seconds(); // downloads are limited to 10/minute: each report gets its own window
            $options = $this->getJson("/exports/{$report}/options")->assertOk();
            foreach (['xlsx', 'pdf'] as $format) {
                foreach ($options->json("formats.{$format}.templates") as $template) {
                    $this->postJson("/exports/{$report}/preview", ['config' => $template['config']])->assertOk();
                    $this->postJson("/exports/{$report}/download", ['config' => $template['config']])->assertOk();
                }
            }
        }
    }

    public function test_the_reports_need_the_valuation_and_the_cost_permissions(): void
    {
        foreach ([['inventory.view', 'inventory.valuation.view'], ['inventory.view', 'product_cost.view']] as $index => $permissions) {
            $this->actAsMember($permissions, "Partiel {$index}");
            foreach (self::REPORTS as $report) {
                $this->getJson("/exports/{$report}/options")->assertForbidden();
                $this->postJson("/exports/{$report}/download", ['config' => ['format' => 'xlsx', 'columns' => []]])->assertForbidden();
            }
        }
    }

    public function test_the_movement_journal_shows_costs_only_with_the_cost_permission(): void
    {
        $this->get('/inventory/movements?search=VAL-A')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_view_costs', true)
            ->where('movements.data.0.valuation.unit_cost', '12.5000')
            ->where('movements.data.0.valuation.value', '-50.0000')
            ->where('movements.data.1.valuation.value', '125.0000'));
        $this->get('/inventory/movements?search=VAL-C')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('movements.data.0.valuation.unit_cost', null)
            ->where('movements.data.0.valuation.value', null)
            ->where('movements.data.0.valuation.unvalued_quantity', '3.0000'));

        $this->actAsMember(['inventory.view'], 'Magasinier');
        $this->get('/inventory/movements')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_view_costs', false)
            ->where('movements.data', fn ($rows) => collect($rows)->isNotEmpty() && collect($rows)->every(fn ($row) => $row['valuation'] === null)));
    }

    /** Alpha: declared 10 @ 12.5, then 4 out. Beta: 2 bought @ 10, invoiced @ 12. Gamma: 3 opened without a cost. */
    private function scenario(): void
    {
        $open = app(OpeningStockAction::class);
        $open->execute($this->owner, $this->organization, $this->warehouse, $this->alpha, '10', unitCost: '12.5');
        app(ManualStockAdjustmentAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->alpha, 'decrease', '4', 'Casse', null, '10.0000');
        $open->execute($this->owner, $this->organization, $this->warehouse, $this->gamma, '3');

        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true, 'default_payment_term_days' => 30])->save();
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id,
            'lines' => [['product_variant_id' => $this->beta->id, 'demand_type' => 'stock', 'quantity' => '2', 'unit_price' => '10', 'tax_rate' => '0']],
        ]);
        $this->po = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
        $lineId = $this->po->lines->sole()->id;
        app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $this->po->refresh(), $lineId, $this->warehouse, []);

        $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id, 'purchase_order_id' => $this->po->id,
            'invoice_number' => 'VAL-1', 'invoice_date' => '2026-12-27', 'currency_code' => $this->po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'description' => 'Beta', 'quantity' => '2', 'unit_price_ht' => '12.00',
                'tax_rate_id' => $this->tax->id, 'purchase_order_line_id' => $lineId]],
        ])['invoice'];
        $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));
        app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => '24.00', 'acknowledge_unmatched' => true, 'match_note' => 'Contrôle', 'acknowledged_warnings' => $codes,
        ]);
    }

    /** @param list<string> $permissions */
    private function actAsMember(array $permissions, string $role): void
    {
        $member = User::factory()->create();
        $this->addOrganizationMember($this->organization, $member, $permissions, roleName: $role);
        $this->addStoreMember($this->store, $member);
        $this->activate($member, $this->organization, $this->store);
        $this->actingAs($member);
    }

    /**
     * The raw workbook (header row, then the records) with the given columns.
     *
     * @param  list<string>  $columns
     * @return list<list<mixed>>
     */
    private function export(string $report, array $columns): array
    {
        $config = ['format' => 'xlsx', 'mode' => 'raw', 'columns' => array_map(fn (string $key) => ['key' => $key, 'visible' => true], $columns)];

        return $this->sheet($this->postJson("/exports/{$report}/download", ['config' => $config])->assertOk());
    }

    /** @return list<list<mixed>> */
    private function sheet(TestResponse $response): array
    {
        $reader = new Reader;
        $reader->open($response->baseResponse->getFile()->getPathname());
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        return $rows;
    }
}
