<?php

namespace App\Actions\Procurement\Consultations;

use App\Actions\Procurement\Concerns\ManagesSupplierConsultations;
use App\Enums\PurchaseRequestStatus;
use App\Enums\SupplierConsultationStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseRequestLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierConsultationLine;
use App\Models\SupplierConsultationSupplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\SupplierConsultationNumberGenerator;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T02 (R-07, Q-04-3): create or edit a supplier consultation (CF-000001).
 *
 * - A draft is fully editable: lines (article, quantity, optional open purchase-request line) and invited suppliers are
 *   replaced as sent. Once sent, the lines are frozen and suppliers can only be added (a supplier who answered stays).
 * - One currency per consultation (default: the platform currency), so answers compare like for like.
 * - Stale-form guard: `expected_updated_at` (ISO-8601) must still match on edit.
 */
class SaveSupplierConsultationAction
{
    use ManagesSupplierConsultations;

    private const MAX_LINES = 200;

    private const MAX_SUPPLIERS = 20;

    public function __construct(
        private readonly SupplierConsultationNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{store_id?: int, currency_code?: ?string, reply_by?: ?string, notes?: ?string, expected_updated_at?: ?string,
     *     lines?: list<array{product_variant_id: int, quantity: mixed, purchase_request_line_id?: ?int, note?: ?string}>, supplier_ids?: list<int>}  $data
     */
    public function execute(User $actor, Organization $organization, ?SupplierConsultation $consultation, array $data): SupplierConsultation
    {
        $this->authorizeConsultations($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $consultation, $data) {
            $organizationId = $organization->getKey();
            $old = null;
            if ($consultation === null) {
                $store = Store::query()->where('organization_id', $organizationId)->whereKey((int) ($data['store_id'] ?? 0))->first();
                abort_if($store === null, 403);
                $this->assertConsultationStore($actor, (int) $store->getKey());
                $consultation = new SupplierConsultation;
                $consultation->organization_id = $organizationId;
                $consultation->store_id = $store->getKey();
                $consultation->status = SupplierConsultationStatus::Draft;
                $consultation->created_by_user_id = $actor->getKey();
            } else {
                [$consultation, $existingLines, $quotations] = $this->lockConsultation($organization, (int) $consultation->getKey());
                $this->assertConsultationStore($actor, (int) $consultation->store_id);
                $expected = $data['expected_updated_at'] ?? null;
                if ($expected !== null && $expected !== '' && ! CarbonImmutable::parse($expected)->equalTo($consultation->updated_at)) {
                    throw ValidationException::withMessages(['expected_updated_at' => 'Cette consultation a été modifiée entre-temps : rechargez la page.']);
                }
                if (! $consultation->status->isOpen()) {
                    throw ValidationException::withMessages(['status' => 'Cette consultation est clôturée ou annulée.']);
                }
                $old = $this->state($consultation);
            }

            $sent = $consultation->exists && $consultation->status === SupplierConsultationStatus::Sent;
            if (! $sent) {
                $currency = strtoupper(trim((string) (($data['currency_code'] ?? null) ?: ($consultation->currency_code ?: config('platform.currency_code', 'MAD')))));
                if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                    throw ValidationException::withMessages(['currency_code' => 'Devise invalide.']);
                }
                $consultation->currency_code = $currency;
            }
            $replyBy = ($data['reply_by'] ?? null) ?: null;
            if ($replyBy !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $replyBy)) {
                throw ValidationException::withMessages(['reply_by' => 'Date de réponse invalide.']);
            }
            $consultation->reply_by = $replyBy;
            $consultation->notes = trim((string) ($data['notes'] ?? '')) ?: null;
            $isNew = ! $consultation->exists;
            if ($isNew) {
                $consultation->consultation_number = $this->numbers->next($organization);
            }

            $supplierIds = array_values(array_unique(array_map('intval', $data['supplier_ids'] ?? [])));
            if (count($supplierIds) > self::MAX_SUPPLIERS) {
                throw ValidationException::withMessages(['supplier_ids' => 'Au plus '.self::MAX_SUPPLIERS.' fournisseurs par consultation.']);
            }
            $suppliers = Supplier::query()->where('organization_id', $organizationId)->whereKey($supplierIds)->get()->keyBy('id');
            $alreadyInvited = $consultation->exists ? SupplierConsultationSupplier::query()->where('organization_id', $organizationId)
                ->where('supplier_consultation_id', $consultation->getKey())->pluck('supplier_id')->map(fn ($id) => (int) $id)->all() : [];
            foreach ($supplierIds as $index => $supplierId) {
                $supplier = $suppliers->get($supplierId);
                // A supplier invited earlier and deactivated since stays on the consultation; new invitations need an active one.
                if ($supplier === null || (! $supplier->active && ! in_array($supplierId, $alreadyInvited, true))) {
                    throw ValidationException::withMessages(["supplier_ids.{$index}" => 'Fournisseur introuvable ou inactif.']);
                }
            }

            $prepared = $sent ? null : $this->prepareLines($organization, array_values($data['lines'] ?? []));
            $consultation->save();

            $invited = SupplierConsultationSupplier::query()->where('organization_id', $organizationId)
                ->where('supplier_consultation_id', $consultation->getKey())->get()->keyBy('supplier_id');
            if ($sent) {
                $answered = ($quotations ?? collect())->pluck('supplier_id')->map(fn ($id) => (int) $id)->unique();
                $removed = $invited->keys()->map(fn ($id) => (int) $id)->diff($supplierIds);
                if ($removed->isNotEmpty()) {
                    throw ValidationException::withMessages(['supplier_ids' => $removed->intersect($answered)->isNotEmpty()
                        ? 'Un fournisseur qui a répondu ne peut pas être retiré.'
                        : 'Une consultation envoyée ne retire pas de fournisseur : ajoutez-en seulement.']);
                }
            } else {
                SupplierConsultationSupplier::query()->where('organization_id', $organizationId)->where('supplier_consultation_id', $consultation->getKey())
                    ->whereNotIn('supplier_id', $supplierIds === [] ? [0] : $supplierIds)->delete();
            }
            foreach ($supplierIds as $supplierId) {
                if (! $invited->has($supplierId)) {
                    $row = new SupplierConsultationSupplier;
                    $row->organization_id = $organizationId;
                    $row->supplier_consultation_id = $consultation->getKey();
                    $row->supplier_id = $supplierId;
                    $row->save();
                }
            }

            if ($prepared !== null) {
                SupplierConsultationLine::query()->where('organization_id', $organizationId)->where('supplier_consultation_id', $consultation->getKey())->delete();
                foreach ($prepared as $position => $row) {
                    $line = new SupplierConsultationLine;
                    $line->organization_id = $organizationId;
                    $line->supplier_consultation_id = $consultation->getKey();
                    $line->position = $position + 1;
                    $line->product_variant_id = $row['variant_id'];
                    $line->quantity = $row['quantity'];
                    $line->purchase_request_line_id = $row['purchase_request_line_id'];
                    $line->note = $row['note'];
                    $line->save();
                }
            }

            $consultation->touch();
            $new = $this->state($consultation->refresh());
            $this->audit->record($isNew ? 'supplier_consultation.created' : 'supplier_consultation.updated', $actor, $organization,
                $consultation->store()->first(), $consultation, oldValues: $old ?? [], newValues: $new);

            return $consultation->load(['lines', 'suppliers']);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{variant_id: int, quantity: string, purchase_request_line_id: ?int, note: ?string}>
     */
    private function prepareLines(Organization $organization, array $lines): array
    {
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'Une consultation contient entre 1 et '.self::MAX_LINES.' lignes.']);
        }
        $organizationId = $organization->getKey();
        $variants = ProductVariant::query()->where('organization_id', $organizationId)
            ->whereKey(array_map(fn (array $line) => (int) ($line['product_variant_id'] ?? 0), $lines))->pluck('id')->flip();
        $requestLineIds = array_values(array_filter(array_map(fn (array $line) => (int) ($line['purchase_request_line_id'] ?? 0), $lines)));
        if (count($requestLineIds) !== count(array_unique($requestLineIds))) {
            throw ValidationException::withMessages(['lines' => 'Une ligne de demande d’achat ne figure qu’une fois dans la consultation.']);
        }
        $requestLines = $requestLineIds === [] ? collect() : PurchaseRequestLine::query()->where('organization_id', $organizationId)
            ->whereKey($requestLineIds)->with('purchaseRequest:id,status')->get()->keyBy('id');

        $prepared = [];
        foreach ($lines as $index => $line) {
            $variantId = (int) ($line['product_variant_id'] ?? 0);
            if (! $variants->has($variantId)) {
                throw ValidationException::withMessages(["lines.{$index}.product_variant_id" => 'Article introuvable dans cette organisation.']);
            }
            $quantity = InventoryQuantity::normalize((string) ($line['quantity'] ?? '0'), "lines.{$index}.quantity");
            if (Decimal::compare($quantity, '0') <= 0) {
                throw ValidationException::withMessages(["lines.{$index}.quantity" => 'La quantité demandée doit être positive.']);
            }
            $requestLineId = ($line['purchase_request_line_id'] ?? null) ? (int) $line['purchase_request_line_id'] : null;
            if ($requestLineId !== null) {
                $requestLine = $requestLines->get($requestLineId);
                if ($requestLine === null || (int) $requestLine->product_variant_id !== $variantId
                    || $requestLine->purchase_order_line_id !== null || $requestLine->purchaseRequest?->status !== PurchaseRequestStatus::Open) {
                    throw ValidationException::withMessages(["lines.{$index}.purchase_request_line_id" => 'Ligne de demande d’achat introuvable, déjà convertie ou d’un autre article.']);
                }
            }
            $note = trim((string) ($line['note'] ?? ''));
            $prepared[] = ['variant_id' => $variantId, 'quantity' => $quantity, 'purchase_request_line_id' => $requestLineId, 'note' => $note === '' ? null : mb_substr($note, 0, 1000)];
        }

        return $prepared;
    }

    /** @return array<string, mixed> */
    private function state(SupplierConsultation $consultation): array
    {
        return [
            'consultation_number' => $consultation->consultation_number, 'status' => $consultation->status->value,
            'currency_code' => $consultation->currency_code, 'reply_by' => $consultation->reply_by?->toDateString(),
            'lines' => SupplierConsultationLine::query()->where('organization_id', $consultation->organization_id)->where('supplier_consultation_id', $consultation->getKey())
                ->orderBy('position')->get()->map(fn (SupplierConsultationLine $line) => [
                    'product_variant_id' => $line->product_variant_id, 'quantity' => (string) $line->quantity, 'purchase_request_line_id' => $line->purchase_request_line_id,
                ])->all(),
            'supplier_ids' => SupplierConsultationSupplier::query()->where('organization_id', $consultation->organization_id)
                ->where('supplier_consultation_id', $consultation->getKey())->orderBy('supplier_id')->pluck('supplier_id')->all(),
        ];
    }
}
