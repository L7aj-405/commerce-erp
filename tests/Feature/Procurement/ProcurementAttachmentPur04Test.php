<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\AttachProcurementFileAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\RemoveProcurementAttachmentAction;
use App\Models\Organization;
use App\Models\ProcurementAttachment;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ActiveTenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-04 T06 (R-09): attachments of purchasing documents (content sniffing, limits, tenancy, store scope, removal). */
class ProcurementAttachmentPur04Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00'));
        config(['procurement.attachments.disk' => 'local']);
        Storage::fake('local');
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->order = $this->draftOrder($this->owner, $this->organization, $this->store);
    }

    public function test_a_pdf_is_attached_to_a_draft_order_under_a_random_private_key(): void
    {
        $attachment = $this->attach($this->pdf('../../devis fournisseur.pdf'));

        $this->assertSame('devis fournisseur.pdf', $attachment->original_name);
        $this->assertSame('application/pdf', $attachment->mime);
        $this->assertStringStartsWith("procurement/{$this->organization->id}/purchase_order/{$this->order->id}/", $attachment->storage_key);
        $this->assertStringEndsWith('.pdf', $attachment->storage_key);
        Storage::disk('local')->assertExists($attachment->storage_key);
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $this->organization->id)->where('event', 'procurement_attachment.added')->count());
    }

    public function test_spoofed_oversized_and_duplicate_files_are_refused_without_leaving_a_file(): void
    {
        $refused = fn (UploadedFile $file) => $this->assertThrows(fn () => $this->attach($file), ValidationException::class);

        $refused(UploadedFile::fake()->createWithContent('devis.pdf', 'just some text'));
        config(['procurement.attachments.max_kb' => 1]);
        $refused($this->pdf('gros.pdf', str_repeat('x', 4096)));
        config(['procurement.attachments.max_kb' => 10240]);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->attach($this->pdf());
        $refused($this->pdf('copie.pdf'));
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(1, ProcurementAttachment::query()->count());
    }

    public function test_tenancy_permission_and_store_are_enforced_on_upload(): void
    {
        $foreigner = User::factory()->create();
        $other = $this->createOrganization($foreigner);
        $otherStore = $this->createStore($other, $foreigner);
        $this->activate($foreigner, $other, $otherStore);
        $this->assertStatus(404, fn () => app(AttachProcurementFileAction::class)->execute(
            $foreigner, $other, ProcurementAttachment::ATTACHABLE_PURCHASE_ORDER, $this->order->id, $this->pdf()));

        $reader = $this->member(['procurement.view'], $this->store);
        $this->assertStatus(403, fn () => $this->attach($this->pdf(), $reader));

        $elsewhere = $this->member(['procurement.attachments.manage', 'procurement.all_stores'], $this->createStore($this->organization, $this->owner, 'Annexe'));
        $this->assertStatus(403, fn () => $this->attach($this->pdf(), $elsewhere));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_reading_follows_the_visibility_of_the_document(): void
    {
        $attachment = $this->attach($this->pdf());
        $annex = $this->createStore($this->organization, $this->owner, 'Annexe');

        $this->assertTrue($this->canView($this->member(['procurement.view'], $this->store), $attachment));
        $this->assertTrue($this->canView($this->member(['procurement.view', 'procurement.all_stores'], $annex), $attachment));
        $this->assertFalse($this->canView($this->member(['procurement.view'], $annex), $attachment));
        $this->assertFalse($this->canView($this->member(['procurement.attachments.manage'], $this->store), $attachment));
    }

    public function test_removal_deletes_the_row_and_the_file(): void
    {
        $attachment = $this->attach($this->pdf());

        app(RemoveProcurementAttachmentAction::class)->execute($this->owner, $this->organization, $attachment);

        $this->assertSame(0, ProcurementAttachment::query()->count());
        Storage::disk('local')->assertMissing($attachment->storage_key);
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $this->organization->id)->where('event', 'procurement_attachment.removed')->count());
    }

    private function pdf(string $name = 'devis.pdf', string $body = 'one'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% {$body}\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    private function attach(UploadedFile $file, ?User $as = null): ProcurementAttachment
    {
        return app(AttachProcurementFileAction::class)->execute(
            $as ?? $this->owner, $this->organization, ProcurementAttachment::ATTACHABLE_PURCHASE_ORDER, $this->order->id, $file);
    }

    private function canView(User $user, ProcurementAttachment $attachment): bool
    {
        app(ActiveTenantContext::class)->resolve($user);

        return $user->can('view', $attachment);
    }

    private function assertStatus(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function draftOrder(User $actor, Organization $organization, Store $store): PurchaseOrder
    {
        $variant = $this->createProduct($organization, 'Câble HP', 'CAB-HP')->variants->firstOrFail();
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $organization->id, 'name' => 'MIFA', 'active' => true])->save();

        return app(CreatePurchaseOrderAction::class)->execute($actor, $organization, [
            'store_id' => $store->id, 'supplier_id' => $supplier->id,
            'lines' => [['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '1']],
        ]);
    }

    /** @param list<string> $permissions */
    private function member(array $permissions, Store $store): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Role'.Str::random(6));
        $this->addStoreMember($store, $user);
        $this->activate($user, $this->organization, $store);

        return $user;
    }
}
