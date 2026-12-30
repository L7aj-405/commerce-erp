<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\ManagesSupplierConsultations;
use App\Actions\Procurement\Concerns\SendsPurchasingDocumentEmail;
use App\Enums\SupplierConsultationStatus;
use App\Mail\SupplierConsultationDocumentMail;
use App\Models\Supplier;
use App\Models\SupplierCommunication;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationSupplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentPdfService;
use App\Services\Documents\DocumentEmailRecipientService;
use App\Services\OrganizationOutboundMailService;
use App\Services\SupplierConsultationDocumentRenderer;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T05 (R-08): e-mail the request for quotation to one invited supplier. Live-only. The consultation's status is
 * not changed (the buyer marks it sent separately); the invitation records its first successful sending.
 */
class SendSupplierConsultationEmailAction
{
    use ManagesSupplierConsultations;
    use SendsPurchasingDocumentEmail;

    public function __construct(
        private readonly DocumentPdfService $pdf,
        private readonly SupplierConsultationDocumentRenderer $renderer,
        private readonly OrganizationOutboundMailService $mail,
        private readonly AuditLogger $audit,
        private readonly DocumentEmailRecipientService $recipients,
    ) {}

    /** @param array<string, mixed> $recipients to/cc/bcc */
    public function execute(User $actor, SupplierConsultation $consultation, int $supplierId, array $recipients, ?string $subject = null, ?string $message = null): SupplierCommunication
    {
        $consultation->loadMissing(['organization', 'store']);
        $organization = $consultation->organization;
        $this->authorizeConsultations($actor, $organization);
        $this->assertConsultationStore($actor, (int) $consultation->store_id);
        abort_unless($actor->hasPermission($organization, 'procurement.documents.send'), 403);

        if (! in_array($consultation->status, [SupplierConsultationStatus::Draft, SupplierConsultationStatus::Sent], true)) {
            throw ValidationException::withMessages(['consultation' => 'Seule une consultation en brouillon ou envoyée peut être transmise.']);
        }
        $invitation = SupplierConsultationSupplier::query()->where('organization_id', $organization->getKey())
            ->where('supplier_consultation_id', $consultation->getKey())->where('supplier_id', $supplierId)->first();
        if ($invitation === null) {
            throw ValidationException::withMessages(['supplier_id' => 'Ce fournisseur n’est pas invité à cette consultation.']);
        }
        if (! $consultation->lines()->exists()) {
            throw ValidationException::withMessages(['consultation' => 'Ajoutez au moins un article avant d’envoyer.']);
        }
        $supplier = Supplier::query()->where('organization_id', $organization->getKey())->findOrFail($supplierId);
        $envelope = $this->recipients->envelope($actor, $organization, $recipients);
        $subject = trim((string) $subject) !== '' ? trim((string) $subject) : 'Demande de prix '.$consultation->consultation_number;

        $communication = $this->deliverPurchasingEmail(
            $actor, $organization, $consultation->store, $consultation, 'supplier_consultation', $supplierId, null,
            $envelope, $subject, 'supplier_consultation.email_sent', 'supplier_consultation.email_failed',
            function () use ($consultation, $supplier, $subject, $message) {
                $document = $this->pdf->supplierConsultation($consultation, $supplier);

                return [new SupplierConsultationDocumentMail($this->renderer->payload($consultation, $supplier), $document['bytes'], $document['filename'], $subject, $message), $document['filename']];
            },
        );
        SupplierConsultationSupplier::query()->where('organization_id', $consultation->organization_id)->whereKey($invitation->getKey())->whereNull('sent_at')->update(['sent_at' => now()]);

        return $communication;
    }
}
