<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\Consultations\SaveSupplierConsultationAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\SharePurchasingDocumentLinkAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Procurement\UpdatePurchaseOrderLinePriceAction;
use App\Contracts\PdfGenerator;
use App\Mail\PurchaseOrderDocumentMail;
use App\Mail\SupplierConsultationDocumentMail;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCommunication;
use App\Models\SupplierConsultation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\QuotationTestCase;

/** PUR-04 T05 (R-08): sending purchasing documents, signed links, communication history and archive. */
class PurchasingDocumentSendingPur04Test extends QuotationTestCase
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
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->variant = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = $this->supplier('MIFA', '0612345678');
    }

    public function test_a_placed_order_is_emailed_with_its_pdf_and_logged(): void
    {
        $this->configureOrganizationMail($this->organization);
        $order = $this->placed();

        $this->emailOrder($this->owner, $order)->assertRedirect()->assertSessionHasNoErrors();

        Mail::assertSent(PurchaseOrderDocumentMail::class, fn (PurchaseOrderDocumentMail $mail) => $mail->hasTo('fournisseur@example.test')
            && $mail->attachments()[0]->mime === 'application/pdf');
        $log = SupplierCommunication::query()->where('document_type', 'purchase_order')->where('document_id', $order->id)->sole();
        $this->assertSame(['email', 'sent', 1], [$log->channel->value, $log->status, $log->revision_number]);
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $order->id))
            ->assertInertia(fn (Assert $page) => $page->where('can.send_email', true)->has('communications', 1)->where('communications.0.status', 'sent'));
    }

    public function test_drafts_and_unissued_changes_are_refused(): void
    {
        $this->configureOrganizationMail($this->organization);
        $this->emailOrder($this->owner, $this->draft())->assertSessionHasErrors('purchase_order');

        $order = $this->placed();
        $line = $order->lines()->get()->sole();
        app(UpdatePurchaseOrderLinePriceAction::class)->execute($this->owner, $order, $line->id, ['unit_price' => '12', 'expected_unit_price' => '10']);
        $this->emailOrder($this->owner, $order)->assertSessionHasErrors('purchase_order');

        Mail::assertNothingSent();
        $this->assertSame(0, SupplierCommunication::query()->count());
    }

    public function test_sending_requires_the_sending_permission(): void
    {
        $order = $this->placed();
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, ['procurement.view', 'procurement.manage'], 'active', 'Acheteur');
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        $this->emailOrder($user, $order)->assertForbidden();
        $this->actingAs($user)->postJson(route('procurement.purchase-orders.whatsapp', $order->id))->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_a_failed_sending_is_logged(): void
    {
        // No organisation mail configuration: the outbound service refuses.
        $order = $this->placed();

        $this->emailOrder($this->owner, $order)->assertSessionHasErrors('email')->assertSessionHas('mailNotConfigured', true);

        $log = SupplierCommunication::query()->sole();
        $this->assertSame('failed', $log->status);
        $this->assertNotEmpty($log->failure_message);
    }

    public function test_a_consultation_is_emailed_to_an_invited_supplier_only(): void
    {
        $this->configureOrganizationMail($this->organization);
        $consultation = $this->consultation();
        $payload = ['supplier_id' => $this->supplier->id, 'to' => [['email' => 'fournisseur@example.test']]];

        $this->actingAs($this->owner)->post(route('procurement.consultations.email', $consultation->id), $payload)->assertSessionHasNoErrors();

        Mail::assertSent(SupplierConsultationDocumentMail::class, 1);
        $this->assertNotNull($consultation->suppliers()->where('supplier_id', $this->supplier->id)->sole()->sent_at);
        $this->assertSame('draft', $consultation->fresh()->status->value);
        $this->assertSame('sent', SupplierCommunication::query()->where('document_type', 'supplier_consultation')->sole()->status);

        $other = $this->supplier('Autre', null);
        $this->actingAs($this->owner)->post(route('procurement.consultations.email', $consultation->id), [...$payload, 'supplier_id' => $other->id])
            ->assertSessionHasErrors('supplier_id');
        Mail::assertSent(SupplierConsultationDocumentMail::class, 1);
    }

    public function test_signed_links_serve_the_pdf_without_a_session(): void
    {
        $order = $this->placed();
        $consultation = $this->consultation();
        $other = $this->supplier('Autre', null);
        $url = URL::temporarySignedRoute('procurement.purchase-orders.shared-pdf', now()->addDay(), ['purchaseOrder' => $order->id, 'revision' => 1]);

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($url.'x')->assertForbidden();
        $this->get(route('procurement.purchase-orders.shared-pdf', [$order->id, 1]))->assertForbidden();
        $this->get(URL::temporarySignedRoute('procurement.consultations.shared-pdf', now()->addDay(), ['consultation' => $consultation->id, 'supplier' => $this->supplier->id]))->assertOk();
        $this->get(URL::temporarySignedRoute('procurement.consultations.shared-pdf', now()->addDay(), ['consultation' => $consultation->id, 'supplier' => $other->id]))->assertNotFound();
    }

    public function test_a_whatsapp_link_is_logged(): void
    {
        $result = app(SharePurchasingDocumentLinkAction::class)->purchaseOrder($this->owner, $this->placed());

        $this->assertTrue($result['available']);
        $this->assertStringStartsWith('https://wa.me/', $result['link']);
        $this->assertStringContainsString('/shared/purchase-orders/', $result['url']);
        $log = SupplierCommunication::query()->sole();
        $this->assertSame(['whatsapp_link', 'generated'], [$log->channel->value, $log->status]);
    }

    public function test_the_archive_follows_the_store_scope(): void
    {
        $this->placed();
        $this->actingAs($this->owner)->get(route('procurement.archive.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Procurement/Archive/Index', false)->has('rows.data', 1)->where('rows.data.0.revision_number', 1));

        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, ['procurement.view'], 'active', 'Lecteur');
        $other = $this->createStore($this->organization, $this->owner, 'Autre magasin');
        $this->addStoreMember($other, $user);
        $this->activate($user, $this->organization, $other);

        $this->actingAs($user)->get(route('procurement.archive.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Procurement/Archive/Index', false)->has('rows.data', 0));
    }

    private function emailOrder(User $user, PurchaseOrder $order)
    {
        return $this->actingAs($user)->post(route('procurement.purchase-orders.email', $order->id), ['to' => [['email' => 'fournisseur@example.test']]]);
    }

    private function supplier(string $name, ?string $phone): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => $name, 'phone' => $phone, 'active' => true])->save();

        return $supplier;
    }

    private function consultation(): SupplierConsultation
    {
        return app(SaveSupplierConsultationAction::class)->execute($this->owner, $this->organization, null, [
            'store_id' => $this->store->id, 'supplier_ids' => [$this->supplier->id],
            'lines' => [['product_variant_id' => $this->variant->id, 'quantity' => '5']],
        ]);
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
