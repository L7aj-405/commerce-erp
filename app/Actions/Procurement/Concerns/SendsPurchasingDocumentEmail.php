<?php

namespace App\Actions\Procurement\Concerns;

use App\Enums\SupplierCommunicationChannel;
use App\Models\DocumentEmailDelivery;
use App\Models\Organization;
use App\Models\Store;
use App\Models\SupplierCommunication;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Throwable;

/**
 * PUR-04 T05: the bookkeeping shared by purchasing-document e-mails, as for quotations: one `document_email_deliveries`
 * row (failed, then sent), one `supplier_communications` row and an audit entry. Needs $mail, $audit and $recipients.
 */
trait SendsPurchasingDocumentEmail
{
    /**
     * @param  array<string, mixed>  $envelope  DocumentEmailRecipientService::envelope()
     * @param  Closure(): array{0: Mailable, 1: string}  $build  the mailable and its attachment filename
     */
    private function deliverPurchasingEmail(
        User $actor,
        Organization $organization,
        ?Store $store,
        Model $document,
        string $documentType,
        int $supplierId,
        ?int $revisionNumber,
        array $envelope,
        string $subject,
        string $sentEvent,
        string $failedEvent,
        Closure $build,
    ): SupplierCommunication {
        $delivery = new DocumentEmailDelivery;
        $delivery->organization_id = $organization->getKey();
        $delivery->sender_user_id = $actor->getKey();
        $delivery->document_type = $document::class;
        $delivery->document_id = $document->getKey();
        $delivery->to_recipients = $envelope['to'];
        $delivery->cc_recipients = $envelope['cc'];
        $delivery->bcc_recipients = $envelope['bcc'];
        $delivery->subject = $subject;
        $delivery->status = DocumentEmailDelivery::STATUS_FAILED;
        $delivery->save();

        $communication = (new SupplierCommunication)->forceFill([
            'organization_id' => $organization->getKey(),
            'supplier_id' => $supplierId,
            'channel' => SupplierCommunicationChannel::Email,
            'document_type' => $documentType,
            'document_id' => $document->getKey(),
            'revision_number' => $revisionNumber,
            'recipients' => ['to' => $envelope['mail_to'], 'cc' => $envelope['mail_cc'], 'bcc' => $envelope['mail_bcc']],
            'subject' => $subject,
            'sent_by_user_id' => $actor->getKey(),
        ]);
        $audited = ['to' => $envelope['to'], 'cc' => $envelope['cc'], 'bcc' => $envelope['bcc'], 'revision_number' => $revisionNumber, 'channel' => 'email'];

        try {
            [$mailable, $filename] = $build();
            $this->mail->send($organization, $mailable, $envelope['mail_to'], $envelope['mail_cc'], $envelope['mail_bcc']);
        } catch (Throwable $exception) {
            $failure = mb_substr($this->recipients->sanitizeFailure($exception), 0, 1000);
            $delivery->failure_message = $failure;
            $delivery->save();
            $communication->forceFill(['status' => 'failed', 'failure_message' => $failure, 'occurred_at' => now()])->save();
            $this->audit->record($failedEvent, $actor, $organization, $store, $document, newValues: [...$audited, 'exception' => $exception::class]);
            throw $exception;
        }

        $delivery->status = DocumentEmailDelivery::STATUS_SENT;
        $delivery->sent_at = now();
        $delivery->save();
        $communication->forceFill(['status' => 'sent', 'occurred_at' => now()])->save();
        $this->audit->record($sentEvent, $actor, $organization, $store, $document, newValues: [...$audited, 'filename' => $filename]);

        return $communication;
    }
}
