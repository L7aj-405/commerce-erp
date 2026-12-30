<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\ManagesSupplierConsultations;
use App\Actions\Procurement\Concerns\RequiresIssuedPurchaseOrder;
use App\Actions\Procurement\Concerns\TransitionsPurchaseOrders;
use App\Enums\SupplierCommunicationChannel;
use App\Enums\SupplierConsultationStatus;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierCommunication;
use App\Models\SupplierConsultation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Sandbox\SandboxContext;
use App\Services\WhatsAppContactLinkResolver;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T05 (Q-04-5): a temporary signed PDF link and its WhatsApp click-to-chat message. Live-only. Without a usable
 * phone number `available` is false and `link` null; the signed URL is still returned to be copied.
 */
class SharePurchasingDocumentLinkAction
{
    use ManagesSupplierConsultations;
    use MatchesActorTenant;
    use RequiresIssuedPurchaseOrder;
    use TransitionsPurchaseOrders;

    public function __construct(
        private readonly WhatsAppContactLinkResolver $whatsapp,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{available:bool, link:?string, url:string, expires_at:string} */
    public function purchaseOrder(User $actor, PurchaseOrder $po): array
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $po->loadMissing(['organization', 'store']);
        $this->assertStoreAccess($actor, $po);
        abort_unless($actor->hasPermission($po->organization, 'procurement.documents.send'), 403);
        $this->assertPlaced($po);
        $revision = $this->currentRevisionOrFail($po);
        $supplier = Supplier::query()->where('organization_id', $po->organization_id)->findOrFail($po->supplier_id);

        $expires = now()->addDays((int) config('documents.share_link_ttl_days', 14));
        $url = URL::temporarySignedRoute('procurement.purchase-orders.shared-pdf', $expires, ['purchaseOrder' => $po->getKey(), 'revision' => $revision->revision_number]);
        $message = "Bonjour, veuillez trouver notre bon de commande {$po->purchase_order_number} (révision {$revision->revision_number}) : {$url}";

        $result = $this->share($actor, $supplier, $message, 'purchase_order', (int) $po->getKey(), $revision->revision_number, $url, $expires->toIso8601String());
        $this->audit->record('purchase_order.link_generated', $actor, $po->organization, $po->store, $po, newValues: ['revision_number' => $revision->revision_number, 'channel' => 'whatsapp_link']);

        return $result;
    }

    /** @return array{available:bool, link:?string, url:string, expires_at:string} */
    public function consultation(User $actor, SupplierConsultation $consultation, int $supplierId): array
    {
        $consultation->loadMissing(['organization', 'store']);
        $organization = $consultation->organization;
        $this->authorizeConsultations($actor, $organization);
        $this->assertConsultationStore($actor, (int) $consultation->store_id);
        abort_unless($actor->hasPermission($organization, 'procurement.documents.send'), 403);
        if (! in_array($consultation->status, [SupplierConsultationStatus::Draft, SupplierConsultationStatus::Sent], true)) {
            throw ValidationException::withMessages(['consultation' => 'Seule une consultation en brouillon ou envoyée peut être transmise.']);
        }
        if (! $consultation->suppliers()->where('supplier_id', $supplierId)->exists()) {
            throw ValidationException::withMessages(['supplier_id' => 'Ce fournisseur n’est pas invité à cette consultation.']);
        }
        $supplier = Supplier::query()->where('organization_id', $organization->getKey())->findOrFail($supplierId);

        $expires = now()->addDays((int) config('documents.share_link_ttl_days', 14));
        $url = URL::temporarySignedRoute('procurement.consultations.shared-pdf', $expires, ['consultation' => $consultation->getKey(), 'supplier' => $supplierId]);
        $message = "Bonjour, veuillez trouver notre demande de prix {$consultation->consultation_number} : {$url}";

        $result = $this->share($actor, $supplier, $message, 'supplier_consultation', (int) $consultation->getKey(), null, $url, $expires->toIso8601String());
        $this->audit->record('supplier_consultation.link_generated', $actor, $organization, $consultation->store, $consultation, newValues: ['supplier_id' => $supplierId, 'channel' => 'whatsapp_link']);

        return $result;
    }

    /** @return array{available:bool, link:?string, url:string, expires_at:string} */
    private function share(User $actor, Supplier $supplier, string $message, string $documentType, int $documentId, ?int $revisionNumber, string $url, string $expiresAt): array
    {
        $whatsapp = $this->whatsapp->resolve(null, $supplier->phone, $message);

        (new SupplierCommunication)->forceFill([
            'organization_id' => $supplier->organization_id,
            'supplier_id' => $supplier->getKey(),
            'channel' => SupplierCommunicationChannel::WhatsAppLink,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'revision_number' => $revisionNumber,
            'recipients' => $whatsapp['available'] ? ['to' => [$whatsapp['destination']], 'cc' => [], 'bcc' => []] : null,
            'status' => 'generated',
            'sent_by_user_id' => $actor->getKey(),
            'occurred_at' => now(),
        ])->save();

        return ['available' => $whatsapp['available'], 'link' => $whatsapp['link'], 'url' => $url, 'expires_at' => $expiresAt];
    }
}
