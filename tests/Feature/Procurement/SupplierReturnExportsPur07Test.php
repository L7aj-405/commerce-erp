<?php

namespace Tests\Feature\Procurement;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\Procurement\Returns\DecideSupplierCreditNoteAction;
use App\Actions\Procurement\Returns\SaveSupplierCreditNoteDraftAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\SupplierReturn;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\QuotationTestCase;

/** PUR-07 T07: the supplier return and supplier credit note exports. */
class SupplierReturnExportsPur07Test extends QuotationTestCase
{
    private const REPORTS = ['supplier_returns', 'supplier_credit_notes'];

    private User $owner;

    private Organization $organization;

    private Store $store;

    private SupplierReturn $return;

    private SupplierCreditNote $note;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true, 'supplier_invoices.require_distinct_approver' => false, 'platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->actingAs($this->owner);
        $this->scenario();
    }

    public function test_the_return_export_lists_quantities_and_credited_quantity(): void
    {
        $rows = $this->export('supplier_returns', ['number', 'status', 'supplier', 'order', 'lines', 'quantity', 'credited']);

        $this->assertSame($this->return->return_number, $rows[1][0]);
        $this->assertSame(['Expédié', 'MIFA'], [$rows[1][1], $rows[1][2]]);
        $this->assertSame($this->return->purchaseOrder->purchase_order_number, $rows[1][3]);
        $this->assertEquals([1, 2, 2], array_slice($rows[1], 4));
    }

    public function test_the_credit_note_export_lists_totals_allocated_and_available(): void
    {
        $rows = $this->export('supplier_credit_notes', ['number', 'supplier_number', 'status', 'currency', 'ht', 'tva', 'ttc', 'allocated', 'available']);

        $this->assertSame([$this->note->internal_number, 'AV-1', 'Approuvé', 'MAD'], array_slice($rows[1], 0, 4));
        $this->assertEquals([20, 4, 24, 10, 14], array_slice($rows[1], 4));
    }

    public function test_both_reports_need_their_view_permission(): void
    {
        $member = User::factory()->create();
        $this->addOrganizationMember($this->organization, $member, ['inventory.view'], roleName: 'Magasinier');
        $this->addStoreMember($this->store, $member);
        $this->activate($member, $this->organization, $this->store);
        $this->actingAs($member);

        foreach (self::REPORTS as $report) {
            $this->getJson("/exports/{$report}/options")->assertForbidden();
            $this->postJson("/exports/{$report}/download", ['config' => ['format' => 'xlsx', 'columns' => []]])->assertForbidden();
        }
    }

    public function test_both_reports_are_refused_in_test_mode(): void
    {
        $this->post('/test-mode/policy', ['enabled' => true]);
        $this->post('/test-mode/enter');

        foreach (self::REPORTS as $report) {
            $this->getJson("/exports/{$report}/options")->assertForbidden();
            $this->postJson("/exports/{$report}/download", ['config' => ['format' => 'xlsx', 'columns' => []]])->assertForbidden();
        }
    }

    /** 5 bought @ 10 and received, 2 returned from stock, credited at 10 + 20 % TVA, 10 of the 24 allocated. */
    private function scenario(): void
    {
        $warehouse = $this->createWarehouse($this->organization);
        $variant = $this->createProduct($this->organization, 'Beta', 'RET-B')->variants->firstOrFail();
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();

        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id,
            'lines' => [['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '5', 'unit_price' => '10', 'tax_rate' => '0']],
        ]);
        $order = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
        $lineId = $order->lines->sole()->id;
        app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $order->refresh(), $lineId, $warehouse, []);

        $return = app(SaveSupplierReturnDraftAction::class)->execute($this->owner, $this->organization, [
            'purchase_order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'return_date' => '2026-12-27', 'reason' => 'Défaut',
            'lines' => [['purchase_order_line_id' => $lineId, 'source' => 'stock', 'quantity' => '2', 'resolution' => 'credit']],
        ]);
        $this->return = app(ShipSupplierReturnAction::class)->execute($this->owner, $return);

        $note = app(SaveSupplierCreditNoteDraftAction::class)->execute($this->owner, $this->organization, [
            'supplier_id' => $supplier->id, 'supplier_return_id' => $this->return->id, 'currency_code' => $order->currency_code,
            'credit_note_date' => '2026-12-27', 'credit_note_number' => 'AV-1',
            'lines' => [['kind' => 'return', 'supplier_return_line_id' => $this->return->lines()->sole()->id, 'quantity' => '2',
                'unit_price_ht' => '10', 'tax_rate_percent' => '20']],
        ]);
        $this->note = app(DecideSupplierCreditNoteAction::class)->approve($this->owner, $note);

        $obligation = app(ManageFinanceObligationAction::class)->create($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'category' => 'supplier', 'label' => 'Dette', 'supplier_id' => $supplier->id, 'beneficiary_name' => null,
            'reference' => null, 'due_date' => '2026-12-30', 'planned_amount' => '50.0000', 'currency_code' => $order->currency_code,
            'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null,
        ]);
        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $this->note, [['obligation_id' => $obligation->id, 'amount' => '10']]);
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
