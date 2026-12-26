<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Contracts\PdfGenerator;
use App\Models\GoodsReceipt;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\GoodsReceiptDocumentRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\QuotationTestCase;

/** PUR-05 T07: the "Bon de réception" PDF. */
class GoodsReceiptDocumentPur05Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private ProductVariant $cable;

    private ProductVariant $stand;

    private GoodsReceipt $receipt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(PdfGenerator::class, fn () => new class implements PdfGenerator
        {
            public function generate(string $html, array $options = []): string
            {
                return '%PDF-1.4 '.hash('sha256', $html);
            }
        });
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $warehouse = $this->createWarehouse($this->organization);
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->stand = $this->createProduct($this->organization, 'Pied de micro', 'PDM-01')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();

        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id,
            'lines' => [['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '3', 'unit_price' => '10', 'tax_rate' => '0']],
        ]);
        $order = app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.goods-receipts.store', $order), [
            'warehouse_id' => $warehouse->id,
            'lines' => [['purchase_order_line_id' => $order->lines->sole()->id, 'accepted_quantity' => '2', 'rejected_quantity' => '1', 'rejection_reason' => 'Emballage abîmé']],
        ])->assertSessionHasNoErrors();
        $this->receipt = GoodsReceipt::query()->sole();
    }

    public function test_the_document_shows_the_number_and_lines_and_is_served_as_pdf(): void
    {
        $html = $this->html();

        $this->assertStringContainsString($this->receipt->receipt_number, $html);
        $this->assertStringContainsString('CAB-HP', $html);
        $this->assertStringContainsString('Emballage abîmé', $html);
        $this->assertStringNotContainsString('Substitution', $html);
        $this->assertStringNotContainsString('ANNULÉE', $html);
        $this->actingAs($this->owner)->get(route('procurement.goods-receipts.pdf', $this->receipt->id))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_substituted_article_is_marked(): void
    {
        DB::table('goods_receipt_lines')->where('goods_receipt_id', $this->receipt->id)->update(['received_variant_id' => $this->stand->id]);

        $html = $this->html();

        $this->assertStringContainsString('Substitution', $html);
        $this->assertStringContainsString('PDM-01', $html);
    }

    public function test_a_reversed_receipt_shows_the_cancellation_banner(): void
    {
        $this->actingAs($this->owner)->post(route('procurement.goods-receipts.reverse', $this->receipt->id), ['reason' => 'Erreur de saisie'])
            ->assertSessionHasNoErrors();

        $this->assertStringContainsString('ANNULÉE — Erreur de saisie', $this->html());
    }

    public function test_another_organization_cannot_download_the_document(): void
    {
        $other = User::factory()->create();
        $organization = $this->createOrganization($other);
        $this->activate($other, $organization, $this->createStore($organization, $other));

        $this->actingAs($other)->get(route('procurement.goods-receipts.pdf', $this->receipt->id))->assertNotFound();
    }

    private function html(): string
    {
        return app(GoodsReceiptDocumentRenderer::class)->html($this->receipt->fresh());
    }
}
