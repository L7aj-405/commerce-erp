<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\Consultations\SaveSupplierConsultationAction;
use App\Actions\Procurement\Consultations\TransitionSupplierConsultationAction;
use App\Contracts\PdfGenerator;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationSupplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Exports\ExportReportRegistry;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * ARCH-FIX-01: tenant isolation of purchasing documents (signed links, authenticated PDFs, sending) and of the purchase
 * documents exports. Organisation A is the PUR-07 fixture; organisation B is built with the same real actions.
 */
class PurchasingDocumentTenantIsolationArchFix01Test extends Pur07TestCase
{
    private User $ownerB;

    private Organization $organizationB;

    private Store $storeB;

    private Warehouse $warehouseB;

    private Supplier $supplierB;

    private TaxRate $taxB;

    private ProductVariant $cableB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->app->bind(PdfGenerator::class, fn () => new class implements PdfGenerator
        {
            public function generate(string $html, array $options = []): string
            {
                return '%PDF-1.4 '.hash('sha256', $html);
            }
        });
        Mail::fake();
        $this->ownerB = User::factory()->create();
        $this->organizationB = $this->createOrganization($this->ownerB, 'Organisation B');
        $this->storeB = $this->createStore($this->organizationB, $this->ownerB);
        $this->warehouseB = $this->createWarehouse($this->organizationB, 'Dépôt étranger');
        $this->taxB = $this->createTaxRate($this->organizationB, 'TVA 20', '20.0000');
        $this->cableB = $this->createProduct($this->organizationB, 'Câble B', 'CAB-B', ['tax_rate_id' => $this->taxB->id])->variants->firstOrFail();
        $this->activate($this->ownerB, $this->organizationB, $this->storeB);
        $this->supplierB = $this->asB(fn () => $this->supplier('MAD'));
    }

    public function test_a_signed_order_link_cannot_be_retargeted_and_hashes_only_its_own_revision(): void
    {
        $order = $this->order('5', '10');
        $orderB = $this->asB(fn () => $this->order('5', '10'));
        $url = $this->orderLink($order->id);
        $this->assertNull($this->hashOf($orderB));

        $this->get(str_replace("/purchase-orders/{$order->id}/", "/purchase-orders/{$orderB->id}/", $url))->assertForbidden();
        $this->get(str_replace('/revisions/1?', '/revisions/2?', $url))->assertForbidden();
        $this->assertNull($this->hashOf($order));
        $this->assertNull($this->hashOf($orderB));

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertNotNull($this->hashOf($order));
        $this->assertNull($this->hashOf($orderB));
    }

    public function test_an_expired_link_or_a_cancelled_order_stops_serving(): void
    {
        $order = $this->order('5', '10');
        $url = $this->orderLink($order->id);
        $this->travel(2)->days();
        $this->get($url)->assertForbidden();

        app(CancelPurchaseOrderAction::class)->execute($this->owner, $order->fresh(), 'Commande abandonnée');
        $this->get($this->orderLink($order->id))->assertNotFound();
    }

    public function test_a_consultation_link_serves_only_invited_suppliers_of_that_consultation(): void
    {
        $consultation = $this->consultation();
        $consultationB = $this->asB(fn () => $this->consultation());
        $url = $this->consultationLink($consultation->id, $this->supplier->id);

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(str_replace("/consultations/{$consultation->id}/", "/consultations/{$consultationB->id}/", $url))->assertForbidden();
        $this->get(str_replace("/suppliers/{$this->supplier->id}?", "/suppliers/{$this->supplierB->id}?", $url))->assertForbidden();
        // Validly signed, but the supplier of another organisation is not invited.
        $this->get($this->consultationLink($consultation->id, $this->supplierB->id))->assertNotFound();
        $this->get($this->consultationLink($consultationB->id, $this->supplier->id))->assertNotFound();

        app(TransitionSupplierConsultationAction::class)->cancel($this->owner, $consultation->fresh(), 'Consultation abandonnée');
        $this->get($url)->assertNotFound();
    }

    public function test_a_member_cannot_download_or_send_the_order_of_another_organisation(): void
    {
        $orderB = $this->asB(fn () => $this->order('5', '10'));
        $consultationB = $this->asB(fn () => $this->consultation());
        $this->configureOrganizationMail($this->organization);
        $this->actingAs($this->owner);
        $communications = DB::table('supplier_communications')->where('organization_id', $this->organizationB->id)->count();
        $to = ['to' => [['email' => 'fournisseur@example.test']]];

        $this->assertContains($this->get(route('procurement.purchase-orders.revisions.pdf', [$orderB->id, 1]))->status(), [403, 404]);
        $this->assertContains($this->post(route('procurement.purchase-orders.email', $orderB->id), $to)->status(), [403, 404]);
        $this->assertContains($this->get(route('procurement.consultations.pdf', $consultationB->id))->status(), [403, 404]);
        $this->assertContains($this->post(route('procurement.consultations.email', $consultationB->id), $to + ['supplier_id' => $this->supplierB->id])->status(), [403, 404]);

        Mail::assertNothingSent();
        $this->assertNull($this->hashOf($orderB));
        $this->assertNull($this->invitationOf($consultationB)->sent_at);
        $this->assertSame($communications, DB::table('supplier_communications')->where('organization_id', $this->organizationB->id)->count());
    }

    public function test_sending_own_documents_never_updates_the_rows_of_another_organisation(): void
    {
        $order = $this->order('5', '10');
        $consultation = $this->consultation();
        $orderB = $this->asB(fn () => $this->order('5', '10'));
        $consultationB = $this->asB(fn () => $this->consultation());
        $this->configureOrganizationMail($this->organization);
        $before = $this->documentRowsOfB();
        $this->actingAs($this->owner);
        $to = ['to' => [['email' => 'fournisseur@example.test']]];

        $this->post(route('procurement.purchase-orders.email', $order->id), $to)->assertSessionHasNoErrors();
        $this->post(route('procurement.consultations.email', $consultation->id), $to + ['supplier_id' => $this->supplier->id])->assertSessionHasNoErrors();
        $this->post(route('procurement.consultations.email', $consultation->id), $to + ['supplier_id' => $this->supplierB->id])->assertSessionHasErrors('supplier_id');

        $this->assertNotNull($this->hashOf($order));
        $this->assertNotNull($this->invitationOf($consultation)->sent_at);
        $this->assertNull($this->hashOf($orderB));
        $this->assertNull($this->invitationOf($consultationB)->sent_at);
        $this->assertSame($before, $this->documentRowsOfB());
    }

    public function test_the_purchase_documents_reports_contain_only_the_own_organisations_invoices_and_credit_notes(): void
    {
        $invoice = $this->approvedInvoice($this->received('5'), '5');
        $note = $this->approveNote($this->draftNote([$this->otherLine('100')]));
        [$invoiceB, $noteB] = $this->asB(fn () => [
            $this->approvedInvoice($this->received('7'), '7'),
            $this->approveNote($this->draftNote([$this->otherLine('60')])),
        ]);
        $range = ['from' => '2026-12-01', 'to' => '2026-12-31'];

        $journal = $this->cells('purchase_journal', $range);

        $numbers = array_column($journal, 'supplier_number');
        $this->assertEqualsCanonicalizing([$invoice->invoice_number, $note->credit_note_number], $numbers);
        $this->assertNotContains($invoiceB->invoice_number, $numbers);
        $this->assertNotContains($noteB->credit_note_number, $numbers);
        // A: invoice 5 x 100 + 20 % = 600, credit note 100 without VAT.
        $this->assertDecimal('500.0000', $this->sum(array_column($journal, 'ttc')));
        $this->assertDecimal('400.0000', $this->sum(array_column($journal, 'ht')));
        $this->assertDecimal('100.0000', $this->sum(array_column($journal, 'tva')));

        $vat = $this->cells('purchase_vat', $range);
        $this->assertDecimal('400.0000', $this->sum(array_column($vat, 'base_ht')));
        $this->assertDecimal('100.0000', $this->sum(array_column($vat, 'tva')));
        $this->assertSame(2, array_sum(array_column($vat, 'documents')));
    }

    /**
     * Run the PUR-07 helpers as organisation B.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asB(callable $callback): mixed
    {
        $saved = [$this->owner, $this->organization, $this->store, $this->warehouse, $this->tax, $this->cable, $this->supplier];
        [$this->owner, $this->organization, $this->store, $this->warehouse, $this->tax, $this->cable] =
            [$this->ownerB, $this->organizationB, $this->storeB, $this->warehouseB, $this->taxB, $this->cableB];
        // Not yet set while B's own supplier is being created in setUp().
        $this->supplier = $this->supplierB ?? $this->supplier;
        try {
            return $callback();
        } finally {
            [$this->owner, $this->organization, $this->store, $this->warehouse, $this->tax, $this->cable, $this->supplier] = $saved;
        }
    }

    private function consultation(): SupplierConsultation
    {
        return app(SaveSupplierConsultationAction::class)->execute($this->owner, $this->organization, null, [
            'store_id' => $this->store->id, 'supplier_ids' => [$this->supplier->id],
            'lines' => [['product_variant_id' => $this->cable->id, 'quantity' => '5']],
        ]);
    }

    private function orderLink(int $orderId): string
    {
        return URL::temporarySignedRoute('procurement.purchase-orders.shared-pdf', now()->addDay(), ['purchaseOrder' => $orderId, 'revision' => 1]);
    }

    private function consultationLink(int $consultationId, int $supplierId): string
    {
        return URL::temporarySignedRoute('procurement.consultations.shared-pdf', now()->addDay(), ['consultation' => $consultationId, 'supplier' => $supplierId]);
    }

    private function hashOf(PurchaseOrder $order): ?string
    {
        return PurchaseOrderRevision::query()->withoutGlobalScopes()->where('purchase_order_id', $order->id)->where('revision_number', 1)->sole()->pdf_sha256;
    }

    private function invitationOf(SupplierConsultation $consultation): SupplierConsultationSupplier
    {
        return SupplierConsultationSupplier::query()->withoutGlobalScopes()->where('supplier_consultation_id', $consultation->id)->sole();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function documentRowsOfB(): array
    {
        $rows = [];
        foreach ([(new PurchaseOrderRevision)->getTable(), (new SupplierConsultationSupplier)->getTable(), 'supplier_communications'] as $table) {
            $rows[$table] = DB::table($table)->where('organization_id', $this->organizationB->id)->orderBy('id')->get()
                ->map(fn (object $row) => (array) $row)->all();
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    private function cells(string $key, array $filters): array
    {
        $report = app(ExportReportRegistry::class)->forMember($key, $this->owner, $this->organization);

        return array_column($report->dataset($this->owner, $this->organization, $filters, 1000)->records, 'cells');
    }
}
