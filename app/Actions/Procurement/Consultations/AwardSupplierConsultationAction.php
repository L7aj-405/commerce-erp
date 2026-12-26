<?php

namespace App\Actions\Procurement\Consultations;

use App\Actions\Procurement\Concerns\ManagesSupplierConsultations;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Enums\CatalogStatus;
use App\Enums\PurchaseOrderLineDemandType;
use App\Enums\PurchaseRequestStatus;
use App\Enums\SupplierConsultationStatus;
use App\Enums\SupplierQuotationStatus;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierQuotationLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T03 (R-07, R-24, Q-04-1): award answers per article, then convert the awards into draft purchase orders.
 *
 * Award: each consultation line gets at most one awarded quotation line, from a live, unexpired answer of this
 * consultation, available and priced. A line already converted keeps its award. A quotation with an awarded line is
 * accepted; one that loses all its awards goes back to recorded.
 *
 * Convert: one draft purchase order per awarded supplier (through CreatePurchaseOrderAction: supplier currency must
 * equal the consultation currency), each line priced from its quotation line (price_source quotation, link kept),
 * quantity = offered quantity or else the requested one, freight from the answer, expected date from the lead time.
 * Purchase-request lines of converted lines are linked (and their request converted when fully linked). Repeating the
 * conversion creates nothing (already converted lines are skipped). The consultation is closed afterwards.
 *
 * Lock order: consultation → lines → quotations → quotation lines (position 3) → purchase requests and their lines
 * (position 3, after the consultation) → new purchase orders (supplier, sequence).
 */
class AwardSupplierConsultationAction
{
    use ManagesSupplierConsultations;

    public function __construct(
        private readonly CreatePurchaseOrderAction $createPurchaseOrder,
        private readonly AuditLogger $audit,
    ) {}

    /** @param list<array{supplier_consultation_line_id: int, supplier_quotation_line_id: ?int}> $awards */
    public function award(User $actor, SupplierConsultation $consultation, array $awards): SupplierConsultation
    {
        $organization = $consultation->organization()->firstOrFail();
        $this->authorizeConsultations($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $consultation, $awards) {
            [$consultation, $lines, $quotations, $quotationLines] = $this->lockConsultation($organization, (int) $consultation->getKey());
            $this->assertConsultationStore($actor, (int) $consultation->store_id);
            if (! in_array($consultation->status, [SupplierConsultationStatus::Sent, SupplierConsultationStatus::Closed], true)) {
                throw ValidationException::withMessages(['status' => 'Seule une consultation envoyée ou clôturée s’attribue.']);
            }
            $converted = $this->convertedQuotationLines($organization, $quotationLines->keys()->all());
            $today = BusinessTime::today($organization);

            $changes = [];
            foreach (array_values($awards) as $index => $award) {
                $lineId = (int) ($award['supplier_consultation_line_id'] ?? 0);
                if (! $lines->has($lineId) || isset($changes[$lineId])) {
                    throw ValidationException::withMessages(["awards.{$index}.supplier_consultation_line_id" => 'Ligne de consultation introuvable ou répétée.']);
                }
                $currentAwarded = $quotationLines->first(fn (SupplierQuotationLine $q) => (int) $q->supplier_consultation_line_id === $lineId && $q->awarded);
                $chosenId = ($award['supplier_quotation_line_id'] ?? null) ? (int) $award['supplier_quotation_line_id'] : null;
                if ($currentAwarded !== null && $converted->has($currentAwarded->getKey()) && $chosenId !== (int) $currentAwarded->getKey()) {
                    throw ValidationException::withMessages(["awards.{$index}" => 'Cet article est déjà commandé : son attribution ne change plus.']);
                }
                if ($chosenId !== null) {
                    $chosen = $quotationLines->get($chosenId);
                    $quotation = $chosen ? $quotations->get($chosen->supplier_quotation_id) : null;
                    if ($chosen === null || (int) $chosen->supplier_consultation_line_id !== $lineId || $quotation === null || ! $quotation->status->isLive()) {
                        throw ValidationException::withMessages(["awards.{$index}.supplier_quotation_line_id" => 'Réponse introuvable ou remplacée pour cet article.']);
                    }
                    if (! $chosen->available || $chosen->unit_price === null) {
                        throw ValidationException::withMessages(["awards.{$index}.supplier_quotation_line_id" => 'Ce fournisseur n’a pas proposé cet article.']);
                    }
                    if ($quotation->valid_until !== null && $quotation->valid_until->toDateString() < $today) {
                        throw ValidationException::withMessages(["awards.{$index}.supplier_quotation_line_id" => 'Cette offre a expiré le '.$quotation->valid_until->format('d/m/Y').'.']);
                    }
                }
                $changes[$lineId] = $chosenId;
            }

            foreach ($changes as $lineId => $chosenId) {
                foreach ($quotationLines->where('supplier_consultation_line_id', $lineId) as $quotationLine) {
                    $awarded = $chosenId !== null && (int) $quotationLine->getKey() === $chosenId;
                    if ($quotationLine->awarded !== $awarded) {
                        $quotationLine->awarded = $awarded;
                        $quotationLine->save();
                    }
                }
            }

            $store = $consultation->store()->first();
            foreach ($quotations as $quotation) {
                if (! $quotation->status->isLive()) {
                    continue;
                }
                $hasAward = $quotationLines->where('supplier_quotation_id', $quotation->getKey())->contains(fn (SupplierQuotationLine $q) => $q->awarded);
                $target = $hasAward ? SupplierQuotationStatus::Accepted : SupplierQuotationStatus::Recorded;
                if ($quotation->status !== $target) {
                    $quotation->status = $target;
                    $quotation->decided_at = $hasAward ? now() : null;
                    $quotation->decided_by_user_id = $hasAward ? $actor->getKey() : null;
                    $quotation->save();
                    $this->audit->record($hasAward ? 'supplier_quotation.accepted' : 'supplier_quotation.award_withdrawn', $actor, $organization, $store, $quotation,
                        newValues: ['consultation_number' => $consultation->consultation_number, 'supplier_id' => $quotation->supplier_id]);
                }
            }
            $consultation->touch();

            return $consultation;
        });
    }

    /** @return Collection<int, PurchaseOrder> the purchase orders created by this call (empty on a repeat) */
    public function convert(User $actor, SupplierConsultation $consultation, array $data = []): Collection
    {
        $organization = $consultation->organization()->firstOrFail();
        $this->authorizeConsultations($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $consultation, $data) {
            [$consultation, $lines, $quotations, $quotationLines] = $this->lockConsultation($organization, (int) $consultation->getKey());
            $this->assertConsultationStore($actor, (int) $consultation->store_id);
            if (! in_array($consultation->status, [SupplierConsultationStatus::Sent, SupplierConsultationStatus::Closed], true)) {
                throw ValidationException::withMessages(['status' => 'Seule une consultation envoyée ou clôturée se convertit.']);
            }
            $awarded = $quotationLines->filter(fn (SupplierQuotationLine $q) => $q->awarded
                && ($quotations->get($q->supplier_quotation_id)?->status === SupplierQuotationStatus::Accepted));
            if ($awarded->isEmpty()) {
                throw ValidationException::withMessages(['awards' => 'Attribuez au moins un article avant de convertir.']);
            }
            $converted = $this->convertedQuotationLines($organization, $awarded->keys()->all());
            $pending = $awarded->reject(fn (SupplierQuotationLine $q) => $converted->has($q->getKey()));
            if ($pending->isEmpty()) {
                return collect(); // already converted (retry)
            }

            // Purchase requests behind the pending lines, locked before any purchase order is created.
            $requestLineIds = $pending->map(fn (SupplierQuotationLine $q) => $lines->get($q->supplier_consultation_line_id)?->purchase_request_line_id)
                ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $requestLines = collect();
            if ($requestLineIds !== []) {
                $requestIds = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())->whereKey($requestLineIds)
                    ->pluck('purchase_request_id')->unique()->sort()->values()->all();
                PurchaseRequest::query()->where('organization_id', $organization->getKey())->whereKey($requestIds)->orderBy('id')->lockForUpdate()->get(['id']);
                $requestLines = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())->whereKey($requestLineIds)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            }

            $variants = ProductVariant::query()->where('organization_id', $organization->getKey())
                ->whereKey($lines->pluck('product_variant_id')->all())->get()->keyBy('id');
            $groups = $pending->groupBy(fn (SupplierQuotationLine $q) => (int) $quotations->get($q->supplier_quotation_id)->supplier_id)->sortKeys();
            $today = CarbonImmutable::parse(BusinessTime::today($organization));
            $created = collect();
            foreach ($groups as $supplierId => $group) {
                $quotation = $quotations->get($group->first()->supplier_quotation_id);
                $supplier = Supplier::query()->where('organization_id', $organization->getKey())->whereKey($supplierId)->firstOrFail();
                $supplierCurrency = strtoupper((string) ($supplier->default_currency_code ?: config('platform.currency_code', 'MAD')));
                if ($supplierCurrency !== $quotation->currency_code) {
                    throw ValidationException::withMessages(['awards' => "{$supplier->name} facture en {$supplierCurrency} : l’offre en {$quotation->currency_code} ne se convertit pas."]);
                }
                $group = $group->sortBy(fn (SupplierQuotationLine $q) => $lines->get($q->supplier_consultation_line_id)->position)->values();
                $orderLines = [];
                $sources = [];
                foreach ($group as $index => $quotationLine) {
                    $line = $lines->get($quotationLine->supplier_consultation_line_id);
                    $variant = $variants->get($line->product_variant_id);
                    $orderLines[] = [
                        'product_variant_id' => $line->product_variant_id,
                        'demand_type' => $variant?->status === CatalogStatus::Active ? PurchaseOrderLineDemandType::Stock->value : PurchaseOrderLineDemandType::NewProduct->value,
                        'quantity' => (string) ($quotationLine->offered_quantity ?? $line->quantity),
                        'unit_price' => (string) $quotationLine->unit_price,
                        'discount_rate' => (string) $quotationLine->discount_rate,
                        'tax_rate' => $quotationLine->tax_rate === null ? null : (string) $quotationLine->tax_rate,
                        'supplier_sku' => $quotationLine->supplier_sku,
                    ];
                    $sources[$index] = ['supplier_quotation_line_id' => (int) $quotationLine->getKey(), 'unit_price' => (string) $quotationLine->unit_price];
                }
                $purchaseOrder = $this->createPurchaseOrder->execute($actor, $organization, [
                    'store_id' => $consultation->store_id, 'supplier_id' => $supplierId,
                    'expected_delivery_date' => ($data['expected_delivery_date'] ?? null)
                        ?: ($quotation->lead_time_days === null ? null : $today->addDays($quotation->lead_time_days)->toDateString()),
                    // The answer's freight goes on the first order built from it only.
                    'freight_ht' => $quotation->freight_ht !== null && $quotationLines->where('supplier_quotation_id', $quotation->getKey())->keys()
                        ->intersect($converted->keys())->isEmpty() ? (string) $quotation->freight_ht : null,
                    'notes' => "Consultation {$consultation->consultation_number}".($quotation->supplier_reference ? " — offre {$quotation->supplier_reference}" : ''),
                    'lines' => $orderLines,
                ], quotationSources: $sources);

                $poLines = $purchaseOrder->lines()->orderBy('position')->get()->values();
                foreach ($group as $index => $quotationLine) {
                    $requestLineId = $lines->get($quotationLine->supplier_consultation_line_id)->purchase_request_line_id;
                    $requestLine = $requestLineId ? $requestLines->get((int) $requestLineId) : null;
                    if ($requestLine !== null && $requestLine->purchase_order_line_id === null) {
                        $requestLine->purchase_order_line_id = $poLines[$index]->getKey();
                        $requestLine->save();
                    }
                }
                $created->push($purchaseOrder);
            }

            foreach ($requestLines->pluck('purchase_request_id')->unique() as $requestId) {
                $open = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())->where('purchase_request_id', $requestId)->whereNull('purchase_order_line_id')->exists();
                $request = PurchaseRequest::query()->where('organization_id', $organization->getKey())->whereKey($requestId)->with('store')->first();
                if (! $open && $request !== null && $request->status === PurchaseRequestStatus::Open) {
                    $request->status = PurchaseRequestStatus::Converted;
                    $request->save();
                    $this->audit->record('purchase_request.converted', $actor, $organization, $request->store, $request, newValues: [
                        'request_number' => $request->request_number, 'via_consultation' => $consultation->consultation_number,
                    ]);
                }
            }

            $from = $consultation->status;
            if ($from === SupplierConsultationStatus::Sent) {
                $consultation->status = SupplierConsultationStatus::Closed;
                $consultation->closed_at = now();
            }
            $consultation->save();
            $this->audit->record('supplier_consultation.converted', $actor, $organization, $consultation->store()->first(), $consultation, newValues: [
                'consultation_number' => $consultation->consultation_number, 'status' => $consultation->status->value,
                'purchase_orders' => $created->map(fn (PurchaseOrder $po) => ['id' => $po->getKey(), 'purchase_order_number' => $po->purchase_order_number, 'supplier_id' => $po->supplier_id])->all(),
            ]);

            return $created;
        });
    }
}
