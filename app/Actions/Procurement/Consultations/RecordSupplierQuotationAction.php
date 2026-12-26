<?php

namespace App\Actions\Procurement\Consultations;

use App\Actions\Procurement\Concerns\ManagesSupplierConsultations;
use App\Enums\SupplierConsultationStatus;
use App\Enums\SupplierQuotationStatus;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationSupplier;
use App\Models\SupplierQuotation;
use App\Models\SupplierQuotationLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T02 (R-07, Q-04-4): the buyer records a supplier's answer to a sent consultation.
 *
 * A recorded quotation is immutable. Recording a new answer from the same supplier supersedes the previous live one
 * (recorded / accepted), unless one of its lines was already converted into a purchase order. A supplier answering
 * without an invitation is invited at the same time. Currency = the consultation's. Each answered line: available with
 * a unit price ≥ 0 (discount 0..100, VAT 0..100), or unavailable (no price).
 */
class RecordSupplierQuotationAction
{
    use ManagesSupplierConsultations;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{supplier_id: int, supplier_reference?: ?string, received_on?: ?string, valid_until?: ?string, lead_time_days?: mixed,
     *     freight_ht?: mixed, notes?: ?string, lines: list<array{supplier_consultation_line_id: int, available?: bool, offered_quantity?: mixed,
     *     unit_price?: mixed, discount_rate?: mixed, tax_rate?: mixed, supplier_sku?: ?string}>}  $data
     */
    public function execute(User $actor, SupplierConsultation $consultation, array $data): SupplierQuotation
    {
        $organization = $consultation->organization()->firstOrFail();
        $this->authorizeConsultations($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $consultation, $data) {
            [$consultation, $lines, $quotations, $quotationLines] = $this->lockConsultation($organization, (int) $consultation->getKey());
            $this->assertConsultationStore($actor, (int) $consultation->store_id);
            if ($consultation->status !== SupplierConsultationStatus::Sent) {
                throw ValidationException::withMessages(['status' => 'Les réponses se saisissent sur une consultation envoyée et non clôturée.']);
            }
            $supplier = Supplier::query()->where('organization_id', $organization->getKey())->whereKey((int) ($data['supplier_id'] ?? 0))->first();
            if ($supplier === null) {
                throw ValidationException::withMessages(['supplier_id' => 'Fournisseur introuvable.']);
            }

            $today = BusinessTime::today($organization);
            $receivedOn = ($data['received_on'] ?? null) ?: $today;
            $validUntil = ($data['valid_until'] ?? null) ?: null;
            foreach (['received_on' => $receivedOn, 'valid_until' => $validUntil] as $field => $value) {
                if ($value !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                    throw ValidationException::withMessages([$field => 'Date invalide.']);
                }
            }
            if ($receivedOn > $today) {
                throw ValidationException::withMessages(['received_on' => 'La date de réception ne peut pas être future.']);
            }
            if ($validUntil !== null && $validUntil < $receivedOn) {
                throw ValidationException::withMessages(['valid_until' => 'La validité se termine avant la date de réception.']);
            }
            $leadTime = $data['lead_time_days'] ?? null;
            if ($leadTime !== null && $leadTime !== '' && (! is_numeric($leadTime) || (int) $leadTime < 0 || (int) $leadTime > 3650 || (string) (int) $leadTime !== (string) $leadTime)) {
                throw ValidationException::withMessages(['lead_time_days' => 'Le délai est un nombre de jours entre 0 et 3650.']);
            }
            $freight = ($data['freight_ht'] ?? null) === null || $data['freight_ht'] === '' ? null : Decimal::nonNegative((string) $data['freight_ht'], 'freight_ht');

            $answered = array_values($data['lines'] ?? []);
            if ($answered === []) {
                throw ValidationException::withMessages(['lines' => 'Saisissez la réponse d’au moins un article.']);
            }
            $prepared = [];
            foreach ($answered as $index => $row) {
                $lineId = (int) ($row['supplier_consultation_line_id'] ?? 0);
                if (! $lines->has($lineId)) {
                    throw ValidationException::withMessages(["lines.{$index}.supplier_consultation_line_id" => 'Ligne de consultation introuvable.']);
                }
                if (isset($prepared[$lineId])) {
                    throw ValidationException::withMessages(["lines.{$index}.supplier_consultation_line_id" => 'Chaque article ne reçoit qu’une réponse.']);
                }
                $available = filter_var($row['available'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $price = null;
                $offered = null;
                $discount = '0.0000';
                $tax = null;
                if ($available) {
                    if (($row['unit_price'] ?? null) === null || $row['unit_price'] === '') {
                        throw ValidationException::withMessages(["lines.{$index}.unit_price" => 'Indiquez le prix proposé, ou marquez l’article indisponible.']);
                    }
                    $price = Decimal::nonNegative((string) $row['unit_price'], "lines.{$index}.unit_price");
                    if (($row['offered_quantity'] ?? null) !== null && $row['offered_quantity'] !== '') {
                        $offered = InventoryQuantity::normalize((string) $row['offered_quantity'], "lines.{$index}.offered_quantity");
                        if (Decimal::compare($offered, '0') <= 0) {
                            throw ValidationException::withMessages(["lines.{$index}.offered_quantity" => 'La quantité proposée doit être positive.']);
                        }
                    }
                    $discount = Decimal::normalize((string) (($row['discount_rate'] ?? null) ?: '0'), "lines.{$index}.discount_rate");
                    if (Decimal::compare($discount, '0') < 0 || Decimal::compare($discount, '100') > 0) {
                        throw ValidationException::withMessages(["lines.{$index}.discount_rate" => 'La remise est comprise entre 0 et 100 %.']);
                    }
                    if (($row['tax_rate'] ?? null) !== null && $row['tax_rate'] !== '') {
                        $tax = Decimal::normalize((string) $row['tax_rate'], "lines.{$index}.tax_rate");
                        if (Decimal::compare($tax, '0') < 0 || Decimal::compare($tax, '100') > 0) {
                            throw ValidationException::withMessages(["lines.{$index}.tax_rate" => 'Le taux de TVA est compris entre 0 et 100 %.']);
                        }
                    }
                }
                $sku = trim((string) ($row['supplier_sku'] ?? ''));
                $prepared[$lineId] = ['available' => $available, 'offered' => $offered, 'price' => $price, 'discount' => $discount, 'tax' => $tax,
                    'sku' => $sku === '' ? null : mb_substr($sku, 0, 100)];
            }

            $previous = $quotations->first(fn (SupplierQuotation $quotation) => (int) $quotation->supplier_id === (int) $supplier->getKey() && $quotation->status->isLive());
            if ($previous !== null) {
                $previousLineIds = $quotationLines->where('supplier_quotation_id', $previous->getKey())->keys()->all();
                if ($this->convertedQuotationLines($organization, $previousLineIds)->isNotEmpty()) {
                    throw ValidationException::withMessages(['supplier_id' => 'La réponse précédente de ce fournisseur a déjà été convertie en commande : elle ne peut plus être remplacée.']);
                }
                $previous->status = SupplierQuotationStatus::Superseded;
                $previous->decided_at = now();
                $previous->decided_by_user_id = $actor->getKey();
                $previous->save();
                SupplierQuotationLine::query()->where('organization_id', $organization->getKey())->whereIn('id', $previousLineIds === [] ? [0] : $previousLineIds)->update(['awarded' => false]);
            }

            $invited = SupplierConsultationSupplier::query()->where('organization_id', $organization->getKey())
                ->where('supplier_consultation_id', $consultation->getKey())->where('supplier_id', $supplier->getKey())->exists();
            if (! $invited) {
                $invitation = new SupplierConsultationSupplier;
                $invitation->organization_id = $organization->getKey();
                $invitation->supplier_consultation_id = $consultation->getKey();
                $invitation->supplier_id = $supplier->getKey();
                $invitation->save();
            }

            $quotation = new SupplierQuotation;
            $quotation->organization_id = $organization->getKey();
            $quotation->supplier_consultation_id = $consultation->getKey();
            $quotation->supplier_id = $supplier->getKey();
            $quotation->status = SupplierQuotationStatus::Recorded;
            $quotation->supplier_reference = trim((string) ($data['supplier_reference'] ?? '')) ?: null;
            $quotation->received_on = $receivedOn;
            $quotation->valid_until = $validUntil;
            $quotation->currency_code = $consultation->currency_code;
            $quotation->lead_time_days = $leadTime === null || $leadTime === '' ? null : (int) $leadTime;
            $quotation->freight_ht = $freight;
            $quotation->notes = trim((string) ($data['notes'] ?? '')) ?: null;
            $quotation->supersedes_quotation_id = $previous?->getKey();
            $quotation->recorded_by_user_id = $actor->getKey();
            $quotation->save();
            foreach ($prepared as $lineId => $row) {
                $line = new SupplierQuotationLine;
                $line->organization_id = $organization->getKey();
                $line->supplier_quotation_id = $quotation->getKey();
                $line->supplier_consultation_line_id = $lineId;
                $line->available = $row['available'];
                $line->offered_quantity = $row['offered'];
                $line->unit_price = $row['price'];
                $line->discount_rate = $row['discount'];
                $line->tax_rate = $row['tax'];
                $line->supplier_sku = $row['sku'];
                $line->save();
            }

            $store = $consultation->store()->first();
            if ($previous !== null) {
                $this->audit->record('supplier_quotation.superseded', $actor, $organization, $store, $previous,
                    newValues: ['superseded_by' => $quotation->getKey(), 'supplier_id' => $supplier->getKey()]);
            }
            $this->audit->record('supplier_quotation.recorded', $actor, $organization, $store, $quotation, newValues: [
                'consultation_number' => $consultation->consultation_number, 'supplier_id' => $supplier->getKey(), 'supplier_name' => $supplier->name,
                'currency_code' => $quotation->currency_code, 'received_on' => $receivedOn, 'valid_until' => $validUntil,
                'lead_time_days' => $quotation->lead_time_days, 'freight_ht' => $freight, 'supersedes_quotation_id' => $previous?->getKey(),
                'lines' => array_map(fn (int $lineId, array $row) => ['supplier_consultation_line_id' => $lineId, 'available' => $row['available'],
                    'offered_quantity' => $row['offered'], 'unit_price' => $row['price'], 'discount_rate' => $row['discount'], 'tax_rate' => $row['tax']],
                    array_keys($prepared), $prepared),
            ]);

            return $quotation->load('lines');
        });
    }

    /** Reject a live answer (not converted): its awarded lines are released. */
    public function reject(User $actor, SupplierQuotation $quotation, string $reason): SupplierQuotation
    {
        $organization = $quotation->organization()->firstOrFail();
        $this->authorizeConsultations($actor, $organization);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif du rejet.']);
        }

        return DB::transaction(function () use ($actor, $organization, $quotation, $reason) {
            [$consultation, , $quotations, $quotationLines] = $this->lockConsultation($organization, (int) $quotation->supplier_consultation_id);
            $this->assertConsultationStore($actor, (int) $consultation->store_id);
            $quotation = $quotations->get($quotation->getKey()) ?? abort(404);
            if ($quotation->status === SupplierQuotationStatus::Rejected) {
                return $quotation;
            }
            if (! $quotation->status->isLive()) {
                throw ValidationException::withMessages(['status' => 'Cette réponse n’est plus active.']);
            }
            $lineIds = $quotationLines->where('supplier_quotation_id', $quotation->getKey())->keys()->all();
            if ($this->convertedQuotationLines($organization, $lineIds)->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => 'Cette réponse a été convertie en commande : annulez la commande d’abord.']);
            }
            $from = $quotation->status->value;
            $quotation->status = SupplierQuotationStatus::Rejected;
            $quotation->decided_at = now();
            $quotation->decided_by_user_id = $actor->getKey();
            $quotation->rejection_reason = mb_substr($reason, 0, 1000);
            $quotation->save();
            SupplierQuotationLine::query()->where('organization_id', $organization->getKey())->whereIn('id', $lineIds === [] ? [0] : $lineIds)->update(['awarded' => false]);
            $this->audit->record('supplier_quotation.rejected', $actor, $organization, $consultation->store()->first(), $quotation,
                oldValues: ['status' => $from], newValues: ['status' => 'rejected', 'reason' => $quotation->rejection_reason]);

            return $quotation;
        });
    }
}
