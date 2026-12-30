<?php

namespace App\Actions\Procurement\Consultations;

use App\Actions\Procurement\Concerns\ManagesSupplierConsultations;
use App\Enums\SupplierConsultationStatus;
use App\Models\SupplierConsultation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T02: consultation states draft → sent → closed | cancelled.
 *
 * - send: needs at least one line and one invited supplier (the documents themselves go out through T05).
 * - close: answers are no longer recorded; award and conversion stay possible.
 * - cancel (draft or sent): refused once a line was converted into a purchase order that is not cancelled.
 * Each transition is idempotent (repeating it returns the consultation unchanged).
 */
class TransitionSupplierConsultationAction
{
    use ManagesSupplierConsultations;

    public function __construct(private readonly AuditLogger $audit) {}

    public function send(User $actor, SupplierConsultation $consultation): SupplierConsultation
    {
        return $this->transition($actor, $consultation, SupplierConsultationStatus::Sent, function (SupplierConsultation $locked, $lines) {
            if ($locked->status !== SupplierConsultationStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'Seule une consultation en brouillon peut être envoyée.']);
            }
            if ($lines->isEmpty() || ! $locked->suppliers()->exists()) {
                throw ValidationException::withMessages(['status' => 'Ajoutez au moins un article et un fournisseur avant d’envoyer.']);
            }
            $locked->sent_at = now();
        }, 'supplier_consultation.sent');
    }

    public function close(User $actor, SupplierConsultation $consultation): SupplierConsultation
    {
        return $this->transition($actor, $consultation, SupplierConsultationStatus::Closed, function (SupplierConsultation $locked) {
            if ($locked->status !== SupplierConsultationStatus::Sent) {
                throw ValidationException::withMessages(['status' => 'Seule une consultation envoyée peut être clôturée.']);
            }
            $locked->closed_at = now();
        }, 'supplier_consultation.closed');
    }

    public function cancel(User $actor, SupplierConsultation $consultation, string $reason): SupplierConsultation
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de l’annulation.']);
        }

        return $this->transition($actor, $consultation, SupplierConsultationStatus::Cancelled, function (SupplierConsultation $locked, $lines, $quotationLines) use ($actor, $reason) {
            if (! $locked->status->isOpen()) {
                throw ValidationException::withMessages(['status' => 'Cette consultation est déjà clôturée.']);
            }
            if ($this->convertedQuotationLines($locked->organization()->firstOrFail(), $quotationLines->keys()->all())->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => 'Une commande fournisseur a été créée depuis cette consultation : annulez-la d’abord.']);
            }
            $locked->cancelled_at = now();
            $locked->cancelled_by_user_id = $actor->getKey();
            $locked->cancellation_reason = mb_substr($reason, 0, 1000);
        }, 'supplier_consultation.cancelled');
    }

    private function transition(User $actor, SupplierConsultation $consultation, SupplierConsultationStatus $target, callable $apply, string $event): SupplierConsultation
    {
        $organization = $consultation->organization()->firstOrFail();
        $this->authorizeConsultations($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $consultation, $target, $apply, $event) {
            [$locked, $lines, , $quotationLines] = $this->lockConsultation($organization, (int) $consultation->getKey());
            $this->assertConsultationStore($actor, (int) $locked->store_id);
            if ($locked->status === $target) {
                return $locked; // repeated request
            }
            $from = $locked->status->value;
            $apply($locked, $lines, $quotationLines);
            $locked->status = $target;
            $locked->save();
            $this->audit->record($event, $actor, $organization, $locked->store()->first(), $locked,
                oldValues: ['status' => $from], newValues: ['status' => $target->value, 'consultation_number' => $locked->consultation_number,
                    'cancellation_reason' => $locked->cancellation_reason]);

            return $locked;
        });
    }
}
