<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\RequiresIssuedPurchaseOrder;
use App\Actions\Procurement\Concerns\SendsPurchasingDocumentEmail;
use App\Actions\Procurement\Concerns\TransitionsPurchaseOrders;
use App\Enums\SupplierCommunicationChannel;
use App\Mail\PurchaseOrderDocumentMail;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\SupplierCommunication;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentPdfService;
use App\Services\Documents\DocumentEmailRecipientService;
use App\Services\OrganizationOutboundMailService;
use App\Services\PurchaseOrderDocumentRenderer;
use App\Services\Sandbox\SandboxContext;

/**
 * PUR-04 T05 (R-08): e-mail the current issued revision of a placed purchase order. In Test Mode nothing leaves the
 * application: the simulation is audited and an unsaved communication (status `simulated`) is returned.
 */
class SendPurchaseOrderEmailAction
{
    use MatchesActorTenant;
    use RequiresIssuedPurchaseOrder;
    use SendsPurchasingDocumentEmail;
    use TransitionsPurchaseOrders;

    public function __construct(
        private readonly DocumentPdfService $pdf,
        private readonly PurchaseOrderDocumentRenderer $renderer,
        private readonly OrganizationOutboundMailService $mail,
        private readonly AuditLogger $audit,
        private readonly DocumentEmailRecipientService $recipients,
    ) {}

    /** @param array<string, mixed> $recipients to/cc/bcc */
    public function execute(User $actor, PurchaseOrder $po, array $recipients, ?string $subject = null, ?string $message = null): SupplierCommunication
    {
        $po->loadMissing(['organization', 'store']);
        $this->assertStoreAccess($actor, $po);
        abort_unless($actor->hasPermission($po->organization, 'procurement.documents.send'), 403);
        $this->assertPlaced($po);

        $sandbox = app(SandboxContext::class)->isSandbox();
        // Revisions are live-only: Test Mode simulates with the order's current content.
        $revision = $sandbox ? null : $this->currentRevisionOrFail($po);
        $envelope = $this->recipients->envelope($actor, $po->organization, $recipients);
        $subject = trim((string) $subject) !== '' ? trim((string) $subject)
            : 'Bon de commande '.$po->purchase_order_number.($revision ? ' — révision '.$revision->revision_number : '');

        if ($sandbox) {
            $document = $this->pdf->purchaseOrder($po);
            $this->audit->record('purchase_order.email_simulated', $actor, $po->organization, $po->store, $po, newValues: [
                'to' => $envelope['to'], 'cc' => $envelope['cc'], 'bcc' => $envelope['bcc'], 'filename' => $document['filename'],
                'channel' => 'email', 'simulated' => true, 'label' => 'EMAIL TEST — NON ENVOYÉ',
            ]);

            return (new SupplierCommunication)->forceFill(['channel' => SupplierCommunicationChannel::Email, 'status' => 'simulated', 'subject' => $subject]);
        }

        return $this->deliverPurchasingEmail(
            $actor, $po->organization, $po->store, $po, 'purchase_order', (int) $po->supplier_id, $revision->revision_number,
            $envelope, $subject, 'purchase_order.sent', 'purchase_order.send_failed',
            function () use ($po, $revision, $subject, $message) {
                $document = $this->pdf->purchaseOrder($po, $revision);
                // Write-once, as for the download of a revision issued automatically at placement.
                if ($revision->pdf_sha256 === null) {
                    PurchaseOrderRevision::query()->where('organization_id', $po->organization_id)->whereKey($revision->getKey())->whereNull('pdf_sha256')->update(['pdf_sha256' => hash('sha256', $document['bytes'])]);
                }

                return [new PurchaseOrderDocumentMail($this->renderer->payload($po, $revision), $document['bytes'], $document['filename'], $subject, $message), $document['filename']];
            },
        );
    }
}
