<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\IssuePurchaseOrderRevisionAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Procurement\UpdatePurchaseOrderLinePriceAction;
use App\Contracts\PdfGenerator;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCommunication;
use App\Models\User;
use App\Services\Procurement\PurchaseOrderSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\Support\QuotationTestCase;

/** PUR-04 T04 (R-08): purchase-order revisions and PDF. */
class PurchaseOrderRevisionPur04Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Supplier $supplier;

    private ProductVariant $variant;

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
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->variant = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();
    }

    public function test_a_draft_cannot_be_issued(): void
    {
        $this->expectException(ValidationException::class);

        $this->issue($this->draft());
    }

    public function test_revisions_are_issued_only_when_the_content_changes(): void
    {
        $order = $this->placed();
        $snapshots = app(PurchaseOrderSnapshot::class);

        // Placing the order issued revision 1 (Q-04-2), without rendering its PDF inside the placement.
        $first = PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->sole();
        $this->assertSame(1, $first->revision_number);
        $this->assertNull($first->pdf_sha256);
        $this->assertSame(1, (int) $order->fresh()->current_revision);
        $this->assertSame($first->content_sha256, $snapshots->contentHash($snapshots->build($order->fresh())));
        $this->assertSame($first->content_sha256, $snapshots->contentHash($first->fresh()->snapshot));

        try {
            $this->issue($order->fresh());
            $this->fail('An unchanged order must not be re-issued.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('révision 1', $exception->getMessage());
        }

        $line = $order->lines()->get()->sole();
        app(UpdatePurchaseOrderLinePriceAction::class)->execute($this->owner, $order->fresh(), $line->id, ['unit_price' => '12', 'expected_unit_price' => '10']);
        $second = $this->issue($order->fresh());

        $this->assertSame(2, $second->revision_number);
        $this->assertNotNull($second->pdf_sha256, 'an explicit issue renders and hashes its PDF');
        $this->assertNotSame($first->content_sha256, $second->content_sha256);
        $this->assertSame('10.0000', PurchaseOrderRevision::query()->findOrFail($first->id)->snapshot['lines'][0]['unit_price']);
    }

    public function test_the_revision_pdf_is_served_and_logged(): void
    {
        $order = $this->placed();

        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.revisions.pdf', [$order->id, 1]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $hash = PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->sole()->pdf_sha256;
        $this->assertNotNull($hash, 'the first generation records the PDF hash');
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.revisions.pdf', [$order->id, 1]))->assertOk();
        $this->assertSame($hash, PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->sole()->pdf_sha256, 'write-once');

        $log = SupplierCommunication::query()->where('document_type', 'purchase_order')->where('document_id', $order->id)->orderBy('id')->firstOrFail();
        $this->assertSame('download', $log->channel->value);
        $this->assertSame(1, $log->revision_number);
    }

    public function test_issuing_requires_the_sending_permission(): void
    {
        $order = $this->placed();
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, ['procurement.view', 'procurement.manage'], roleName: 'Acheteur');
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        $this->actingAs($user)->post(route('procurement.purchase-orders.revisions.store', $order->id), ['reason' => 'test'])->assertForbidden();
        $this->assertSame(1, (int) $order->fresh()->current_revision, 'only the placement revision exists');
    }

    private function issue(PurchaseOrder $order): ?PurchaseOrderRevision
    {
        return app(IssuePurchaseOrderRevisionAction::class)->execute($this->owner, $order);
    }

    private function placed(): PurchaseOrder
    {
        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $this->draft())->fresh();
    }

    private function draft(): PurchaseOrder
    {
        return app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id,
            'lines' => [['product_variant_id' => $this->variant->id, 'demand_type' => 'stock', 'quantity' => '5', 'unit_price' => '10', 'tax_rate' => '20']],
        ]);
    }
}
