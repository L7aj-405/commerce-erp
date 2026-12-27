<?php

namespace App\Actions\Finance;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\SendsPurchasingDocumentEmail;
use App\Mail\SupplierCreditNoteDocumentMail;
use App\Models\SupplierCommunication;
use App\Models\SupplierCreditNote;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentPdfService;
use App\Services\Documents\DocumentEmailRecipientService;
use App\Services\OrganizationOutboundMailService;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierCreditNoteDocumentRenderer;
use Illuminate\Validation\ValidationException;

/** E-mails the internal fiche of an approved (or since voided, watermarked) credit note. A historical document: available even when supplier invoices are disabled. Never a draft. Live only. */
class SendSupplierCreditNoteDocumentAction
{
    use MatchesActorTenant;
    use SendsPurchasingDocumentEmail;

    public function __construct(
        private readonly DocumentPdfService $pdf,
        private readonly SupplierCreditNoteDocumentRenderer $renderer,
        private readonly OrganizationOutboundMailService $mail,
        private readonly AuditLogger $audit,
        private readonly DocumentEmailRecipientService $recipients,
    ) {}

    /** @param array<string, mixed> $recipients to/cc/bcc */
    public function execute(User $actor, SupplierCreditNote $note, array $recipients, ?string $subject = null, ?string $message = null): SupplierCommunication
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $note->loadMissing(['organization', 'store']);
        abort_unless($this->actorTenantMatches($actor, $note->organization, $note->store)
    && $actor->organizationMemberships()
        ->where('organization_id', $note->organization_id)
        ->where('status', 'active')
        ->exists(), 403);
        abort_unless($actor->hasPermission($note->organization, 'supplier_credit_notes.manage'), 403);
        abort_unless($actor->storeMemberships()->where('store_id', $note->store_id)->exists(), 403);
        if ($note->approved_at === null) {
            throw ValidationException::withMessages(['email' => 'Seul un document approuvé peut être envoyé au fournisseur.']);
        }

        $envelope = $this->recipients->envelope($actor, $note->organization, $recipients);
        $subject = trim((string) $subject) !== '' ? trim((string) $subject) : 'Fiche avoir fournisseur '.$note->internal_number;

        return $this->deliverPurchasingEmail(
            $actor, $note->organization, $note->store, $note, 'supplier_credit_note', (int) $note->supplier_id, null,
            $envelope, $subject, 'supplier_credit_note.sent', 'supplier_credit_note.send_failed',
            function () use ($note, $subject, $message) {
                $document = $this->pdf->supplierCreditNote($note);

                return [new SupplierCreditNoteDocumentMail($this->renderer->payload($note), $document['bytes'], $document['filename'], $subject, $message), $document['filename']];
            },
        );
    }
}
