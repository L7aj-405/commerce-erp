<?php

namespace App\Actions\Documents;

use App\Actions\Documents\Concerns\AuthorizesDocumentAction;
use App\Enums\DeliveryNoteStatus;
use App\Models\DeliveryNote;
use App\Models\DeliveryNoteLine;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\DeliveryQuantityLedger;
use App\Services\DocumentSnapshotVerifier;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateDeliveryNoteDraftAction
{
    use AuthorizesDocumentAction;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DeliveryQuantityLedger $ledger,
        private readonly CommercialPolicyResolver $policies,
        private readonly DocumentSnapshotVerifier $verifier,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(User $actor, DeliveryNote $note, array $data): DeliveryNote
    {
        $this->authorizeDeliveryNote($actor, $note, 'delivery_notes.update_draft');
        $date = $data['delivery_date'];
        $this->authorizeBusinessDate($actor, $note->organization, $date, 'delivery_notes.backdate');

        return DB::transaction(function () use ($actor, $note, $data, $date) {
            // CP-03: quantity edits compete with other notes of the order -> order lock first (same order as creation).
            $order = isset($data['lines']) ? SalesOrder::query()->where('organization_id', $note->organization_id)
                ->whereKey($note->sales_order_id)->lockForUpdate()->with(['lines', 'organization', 'customer'])->firstOrFail() : null;
            $note = DeliveryNote::query()->where('organization_id', $note->organization_id)->where('store_id', $note->store_id)
                ->whereKey($note->getKey())->lockForUpdate()->firstOrFail();
            if ($note->status !== DeliveryNoteStatus::Draft) {
                throw ValidationException::withMessages(['delivery_note' => 'Only a draft Delivery Note can be updated.']);
            }
            $oldDate = $note->delivery_date->toDateString();
            $updatedFields = [];
            foreach (['recipient_name', 'recipient_company', 'recipient_phone', 'delivery_address', 'notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    if ($note->{$field} !== $data[$field]) {
                        $updatedFields[] = $field;
                    }
                    $note->{$field} = $data[$field];
                }
            }
            $note->delivery_date = $date;
            $note->save();
            $quantities = $order !== null ? $this->replaceLines($note, $order, CreateFullDeliveryNoteFromSalesOrderAction::normalizeLines($data['lines']) ?? []) : null;
            if ($quantities !== null) {
                $updatedFields[] = 'lines';
            }
            $this->audit->record('delivery_note.draft_updated', $actor, $note->organization, $note->store, $note, oldValues: [
                'delivery_date' => $oldDate,
            ], newValues: [
                'delivery_date' => $date, 'updated_fields' => $updatedFields, 'sales_order_number' => $note->salesOrder->order_number,
                'lines' => $quantities,
                'status' => DeliveryNoteStatus::Draft->value,
            ]);

            return $note;
        });
    }

    /**
     * Replace the draft's quantities (order line id => quantity; 0 removes the line). Never exceeds what the order still
     * has undocumented on its OTHER active notes.
     *
     * @param  array<int|string, mixed>  $requested
     * @return array<int, string>
     */
    private function replaceLines(DeliveryNote $note, SalesOrder $order, array $requested): array
    {
        if ($note->sandbox_id !== null || ! $this->policies->partialDeliveryNotesForOrder($order)['allowed']) {
            throw ValidationException::withMessages(['lines' => 'Les bons de livraison partiels ne sont pas autorisés pour ce client (Paramètres commerciaux).']);
        }
        $lines = $order->lines->keyBy(fn ($line) => (int) $line->getKey());
        $documented = $this->ledger->documented($order, excludeNoteId: (int) $note->getKey());
        $quantities = [];
        foreach ($requested as $lineId => $quantity) {
            $source = $lines->get((int) $lineId);
            if ($source === null) {
                throw ValidationException::withMessages(['lines' => 'Une ligne demandée n’appartient pas à cette commande.']);
            }
            if ($quantity === null || $quantity === '' || InventoryQuantity::compare(InventoryQuantity::normalize((string) $quantity), '0') === 0) {
                continue;
            }
            $quantity = InventoryQuantity::positive((string) $quantity);
            $remaining = InventoryQuantity::subtract((string) $source->quantity, $documented[(int) $lineId] ?? '0');
            if (InventoryQuantity::compare($quantity, $remaining) > 0) {
                throw ValidationException::withMessages(['lines' => sprintf('« %s » : %s demandé(s), %s restant(s) à livrer sur la commande.', $source->product_name, $quantity, $remaining)]);
            }
            $quantities[(int) $lineId] = $quantity;
        }
        if ($quantities === []) {
            throw ValidationException::withMessages(['lines' => 'Indiquez au moins une quantité à livrer.']);
        }
        DeliveryNoteLine::query()->where('organization_id', $note->organization_id)->where('delivery_note_id', $note->getKey())->delete();
        foreach ($quantities as $lineId => $quantity) {
            $source = $lines[$lineId];
            $line = new DeliveryNoteLine;
            $line->organization_id = $note->organization_id;
            $line->delivery_note_id = $note->getKey();
            $line->sales_order_line_id = $lineId;
            $line->product_variant_id = $source->product_variant_id;
            $line->position = $source->position;
            $line->line_type = $source->line_type;
            $line->description = $source->product_name;
            foreach (['product_name', 'variant_name', 'sku', 'reference', 'unit_label'] as $field) {
                $line->{$field} = $source->{$field};
            }
            $line->quantity = $quantity;
            $line->ordered_quantity = $source->quantity;
            $line->save();
        }
        $full = count($quantities) === $lines->count() && $lines->every(fn ($line) => InventoryQuantity::compare($quantities[(int) $line->getKey()] ?? '0', (string) $line->quantity) === 0);
        $note->scope = $full ? DeliveryNote::SCOPE_FULL : DeliveryNote::SCOPE_PARTIAL;
        $note->save();
        $this->verifier->verifyDeliveryNote($note->unsetRelation('lines')->setRelation('salesOrder', $order));

        return array_map('strval', $quantities);
    }
}
