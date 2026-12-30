<?php

namespace Tests\Feature\Finance;

use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\CreateQuotationSupplierRequestAction;
use App\Actions\Quotations\RecordQuotationSupplierAvailabilityAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\SupplierInvoices\SupplierInvoiceDuplicateGuard;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\QuotationTestCase;

/**
 * PUR-02 T07/T22 (A-02, A-06, P-37): supplier-invoice approval against its purchase order — never on a cancelled one or one
 * of another supplier/currency; the validated paper total is stored; duplicate-amount warnings ignore other currencies.
 * RT-09, RT-11, RT-38. Lock order (P-09) is covered by the MySQL lock-order tests of T14.
 */
class SupplierInvoiceApprovalPur02Test extends QuotationTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Supplier $supplier;

    private TaxRate $tva;

    private ProductVariant $xlr;

    private ProductVariant $other;

    private PurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true]);
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $warehouse = $this->createWarehouse($this->org, 'Showroom', 'SHW');
        $this->tva = $this->createTaxRate($this->org, 'TVA 20', '20.0000');
        $this->xlr = $this->createProduct($this->org, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '1000.0000', 'tax_rate_id' => $this->tva->id])->variants->firstOrFail();
        $this->other = $this->createProduct($this->org, 'Autre', 'OTH-1')->variants->firstOrFail();
        $this->activate($this->owner, $this->org, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->organization_id = $this->org->id;
        $this->supplier->name = 'MIFA';
        $this->supplier->default_payment_term_days = 30; // approval needs a due date: drafts here give no installments
        $this->supplier->active = true;
        $this->supplier->save();

        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->xlr, ['quantity' => '2']);
        $request = app(CreateQuotationSupplierRequestAction::class)->execute($this->owner, $quotation->fresh(), $line, ['supplier_id' => $this->supplier->id]);
        app(RecordQuotationSupplierAvailabilityAction::class)->execute($this->owner, $quotation->fresh(), $request, ['outcome' => 'available', 'confirmed_quantity' => '2']);
        $issued = $this->issueQuotation($this->owner, $quotation->fresh(), false);
        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $issued), ['warehouse_id' => $warehouse->id])['order'];
        $requirement = SalesOrderProcurement::query()->where('sales_order_id', $order->id)->sole();
        $this->po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->execute($this->owner, $this->org, $this->supplier, [$requirement->id])->fresh();
    }

    /** @param array<string,mixed> $line @return array<string,mixed> */
    private function data(array $line): array
    {
        return [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'purchase_order_id' => $this->po->id,
            'invoice_number' => 'PO-1', 'invoice_date' => '2026-11-20', 'currency_code' => $this->po->currency_code,
            'lines' => [array_replace(['cost_nature' => 'inventory', 'description' => 'XLR', 'quantity' => '2', 'unit_price_ht' => '10.00', 'tax_rate_id' => $this->tva->id], $line)],
        ];
    }

    public function test_approval_stores_the_validated_control_total(): void
    {
        $invoice = $this->draft();

        $this->approve($invoice, '24.00');

        $invoice->refresh();
        $this->assertSame('approved', $invoice->status->value);
        $this->assertSame('24.0000', (string) $invoice->control_total_ttc);
    }

    public function test_approval_is_refused_on_a_cancelled_purchase_order(): void
    {
        $invoice = $this->draft();
        DB::table('purchase_orders')->where('id', $this->po->id)->update(['status' => 'cancelled']);

        $this->assertApprovalRefused($invoice);
    }

    public function test_approval_is_refused_when_the_purchase_order_supplier_differs(): void
    {
        $invoice = $this->draft();
        $other = new Supplier;
        $other->organization_id = $this->org->id;
        $other->name = 'Autre';
        $other->active = true;
        $other->save();
        DB::table('purchase_orders')->where('id', $this->po->id)->update(['supplier_id' => $other->id]);

        $this->assertApprovalRefused($invoice);
    }

    public function test_approval_is_refused_when_the_purchase_order_currency_differs(): void
    {
        $invoice = $this->draft();
        DB::table('purchase_orders')->where('id', $this->po->id)->update(['currency_code' => $this->po->currency_code === 'EUR' ? 'USD' : 'EUR']);

        $this->assertApprovalRefused($invoice);
    }

    public function test_the_same_total_in_another_currency_is_not_a_duplicate_warning(): void
    {
        $first = $this->draft();
        DB::table('supplier_invoices')->where('id', $first->id)->update(['currency_code' => $this->po->currency_code === 'EUR' ? 'USD' : 'EUR']);
        $warnings = app(SupplierInvoiceWarnings::class);

        $codes = array_column($warnings->forValues($this->org, $this->supplier->id, 'PO-2', '2026-11-21', (string) $first->total_ttc, [], null, $this->po->currency_code), 'code');
        $this->assertNotContains(SupplierInvoiceDuplicateGuard::SAME_TOTAL, $codes);

        // Same currency: the warning stays.
        $same = array_column($warnings->forValues($this->org, $this->supplier->id, 'PO-2', '2026-11-21', (string) $first->total_ttc, [], null, $first->fresh()->currency_code), 'code');
        $this->assertContains(SupplierInvoiceDuplicateGuard::SAME_TOTAL, $same);
    }

    private function draft(): SupplierInvoice
    {
        return app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->org, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'purchase_order_id' => $this->po->id,
            'invoice_number' => 'PO-1', 'invoice_date' => '2026-11-20', 'currency_code' => $this->po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'description' => 'XLR', 'quantity' => '2', 'unit_price_ht' => '10.00', 'tax_rate_id' => $this->tva->id, 'purchase_order_line_id' => $this->po->lines->sole()->id]],
        ])['invoice'];
    }

    private function approve(SupplierInvoice $invoice, string $control): void
    {
        $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));
        app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => $control, 'acknowledge_unmatched' => true, 'match_note' => 'Prix à confirmer', 'acknowledged_warnings' => $codes,
        ]);
    }

    private function assertApprovalRefused(SupplierInvoice $invoice): void
    {
        try {
            $this->approve($invoice, '24.00');
            $this->fail('The approval must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }
        $this->assertSame('draft', $invoice->fresh()->status->value);
        $this->assertNull($invoice->fresh()->control_total_ttc);
    }
}
