<?php

namespace App\Actions\Finance;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\SendsPurchasingDocumentEmail;
use App\Mail\SupplierInvoiceDocumentMail;
use App\Models\SupplierCommunication;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentPdfService;
use App\Services\Documents\DocumentEmailRecipientService;
use App\Services\OrganizationOutboundMailService;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoiceDocumentRenderer;
use Illuminate\Validation\ValidationException;

/** E-mails the internal fiche of an approved (or since voided, watermarked) supplier invoice. The route stays behind the supplier-invoice kill switch. Never a draft. Live only. */
class SendSupplierInvoiceDocumentAction
{
    use MatchesActorTenant;
    use SendsPurchasingDocumentEmail;

    public function __construct(
        private readonly DocumentPdfService $pdf,
        private readonly SupplierInvoiceDocumentRenderer $renderer,
        private readonly OrganizationOutboundMailService $mail,
        private readonly AuditLogger $audit,
        private readonly DocumentEmailRecipientService $recipients,
    ) {}

    /** @param array<string, mixed> $recipients to/cc/bcc */
    public function execute(User $actor, SupplierInvoice $invoice, array $recipients, ?string $subject = null, ?string $message = null): SupplierCommunication
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $invoice->loadMissing(['organization', 'store']);
        abort_unless($this->actorTenantMatches($actor, $invoice->organization, $invoice->store)
    && $actor->organizationMemberships()
        ->where('organization_id', $invoice->organization_id)
        ->where('status', 'active')
        ->exists(), 403);
        abort_unless($actor->hasPermission($invoice->organization, 'supplier_invoices.manage'), 403);
        abort_unless($actor->storeMemberships()->where('store_id', $invoice->store_id)->exists(), 403);
        if ($invoice->approved_at === null) {
            throw ValidationException::withMessages(['email' => 'Seul un document approuvé peut être envoyé au fournisseur.']);
        }

        $envelope = $this->recipients->envelope($actor, $invoice->organization, $recipients);
        $subject = trim((string) $subject) !== '' ? trim((string) $subject) : 'Fiche facture fournisseur '.$invoice->internal_number;

        return $this->deliverPurchasingEmail(
            $actor, $invoice->organization, $invoice->store, $invoice, 'supplier_invoice', (int) $invoice->supplier_id, null,
            $envelope, $subject, 'supplier_invoice.sent', 'supplier_invoice.send_failed',
            function () use ($invoice, $subject, $message) {
                $document = $this->pdf->supplierInvoice($invoice);

                return [new SupplierInvoiceDocumentMail($this->renderer->payload($invoice), $document['bytes'], $document['filename'], $subject, $message), $document['filename']];
            },
        );
    }
}
