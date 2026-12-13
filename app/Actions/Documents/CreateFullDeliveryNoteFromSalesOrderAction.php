<?php

namespace App\Actions\Documents;

use App\Actions\Documents\Concerns\AuthorizesDocumentAction;
use App\Enums\DeliveryNoteStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderStatus;
use App\Models\DeliveryNote;
use App\Models\DeliveryNoteLine;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\DeliveryQuantityLedger;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentSnapshotVerifier;
use App\Services\DocumentTemplateRegistry;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\BusinessTime;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateFullDeliveryNoteFromSalesOrderAction
{
    use AuthorizesDocumentAction;

    public function __construct(
        private readonly DocumentSnapshotVerifier $verifier,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentTemplateRegistry $templates,
        private readonly AuditLogger $audit,
        private readonly DeliveryQuantityLedger $ledger,
        private readonly CommercialPolicyResolver $policies,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(User $actor, SalesOrder $order, array $data = []): DeliveryNote
    {
        $this->authorizeOrderDocument($actor, $order, 'delivery_notes.create');
        $deliveryDate = $data['delivery_date'] ?? BusinessTime::today($order->organization);
        $this->authorizeBusinessDate($actor, $order->organization, $deliveryDate, 'delivery_notes.backdate');

        return DB::transaction(function () use ($actor, $order, $data, $deliveryDate) {
            $order = SalesOrder::query()
                ->where('organization_id', $order->organization_id)->where('store_id', $order->store_id)
                ->whereKey($order->getKey())->lockForUpdate()->with(['lines', 'customer', 'organization', 'store'])->firstOrFail();
            // A Test Delivery Note is document-only and comes from a Test draft order.
            $eligibleStatuses = $order->sandbox_id !== null ? [SalesOrderStatus::Draft, SalesOrderStatus::Confirmed] : [SalesOrderStatus::Confirmed];
            // CP-03: partial / multiple delivery notes only when the commercial policy allows them (default: one full note).
            $partialAllowed = $order->sandbox_id === null && $this->policies->partialDeliveryNotesForOrder($order)['allowed'];
            $fulfillmentStatuses = [SalesOrderFulfillmentStatus::Unfulfilled, SalesOrderFulfillmentStatus::Fulfilled];
            if ($partialAllowed) {
                $fulfillmentStatuses[] = SalesOrderFulfillmentStatus::PartiallyFulfilled;
            }
            if (! in_array($order->status, $eligibleStatuses, true) || ! in_array($order->fulfillment_status, $fulfillmentStatuses, true)) {
                throw ValidationException::withMessages(['order' => 'Only a confirmed Sales Order can receive a full Delivery Note.']);
            }
            if ($order->lines->isEmpty()) {
                throw ValidationException::withMessages(['order' => 'A Sales Order must have lines before delivery can be documented.']);
            }
            // Quantity-based rule (replaces "one active full note"): documented quantities can never exceed the order.
            $documented = $this->ledger->documented($order);
            // Historical contract: without the partial policy a quantity payload is ignored and the note stays full.
            $requested = $partialAllowed ? self::normalizeLines($data['lines'] ?? null) : null;
            if ($documented !== [] && ! $partialAllowed) {
                throw ValidationException::withMessages(['order' => 'This Sales Order already has an active full Delivery Note.']);
            }
            $quantities = $this->quantities($order, $documented, $requested);
            $partial = $order->lines->contains(fn ($line) => InventoryQuantity::compare($quantities[$line->getKey()] ?? '0', (string) $line->quantity) !== 0);

            $note = new DeliveryNote;
            $note->organization_id = $order->organization_id;
            $note->store_id = $order->store_id;
            $note->sales_order_id = $order->getKey();
            $note->delivery_note_number = null;
            $note->status = DeliveryNoteStatus::Draft;
            $note->scope = $partial ? DeliveryNote::SCOPE_PARTIAL : DeliveryNote::SCOPE_FULL;
            $note->delivery_date = $deliveryDate;
            $note->recipient_name = $order->customer_name;
            $note->recipient_company = $order->customer_company;
            $note->recipient_phone = $order->customer_phone;
            $note->delivery_address = $order->customer?->billing_address;
            $note->notes = $data['notes'] ?? null;
            $note->seller_snapshot = $this->sellerProfile->snapshot($order->organization, $order->store);
            $note->template_version = $this->templates->currentDeliveryNoteVersion();
            $note->save();

            foreach ($order->lines as $source) {
                $quantity = $quantities[$source->getKey()] ?? null;
                if ($quantity === null || InventoryQuantity::compare($quantity, '0') <= 0) {
                    continue;
                }
                $line = new DeliveryNoteLine;
                $line->organization_id = $order->organization_id;
                $line->delivery_note_id = $note->getKey();
                $line->sales_order_line_id = $source->getKey();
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

            $this->verifier->verifyDeliveryNote($note);
            $this->audit->record('delivery_note.draft_created', $actor, $order->organization, $order->store, $note, newValues: [
                'sales_order_number' => $order->order_number, 'delivery_date' => $deliveryDate,
                'status' => DeliveryNoteStatus::Draft->value, 'scope' => $note->scope,
                'lines' => array_map(fn ($q) => (string) $q, array_filter($quantities, fn ($q) => InventoryQuantity::compare($q, '0') > 0)),
            ]);

            return $note->load(['lines', 'salesOrder']);
        });
    }

    /**
     * The quantity of each order line on the new note: the requested quantities (partial), or everything still
     * undocumented. Refuses over-documentation and foreign lines.
     *
     * @param  array<int, string>  $documented
     * @param  array<int|string, mixed>|null  $requested  order line id => quantity
     * @return array<int, string>
     */
    /**
     * Accepts [lineId => qty] or [['sales_order_line_id' => id, 'quantity' => qty], ...].
     *
     * @return array<int, string>|null
     */
    public static function normalizeLines(mixed $lines): ?array
    {
        if (! is_array($lines)) {
            return null;
        }
        $out = [];
        foreach ($lines as $key => $value) {
            [$id, $qty] = is_array($value) ? [$value['sales_order_line_id'] ?? null, $value['quantity'] ?? null] : [$key, $value];
            if (! is_numeric($id) || ! is_numeric($qty)) {
                throw ValidationException::withMessages(['lines' => 'Quantité de ligne invalide.']);
            }
            $out[(int) $id] = (string) $qty;
        }

        return $out;
    }

    private function quantities(SalesOrder $order, array $documented, ?array $requested): array
    {
        $lines = $order->lines->keyBy(fn ($line) => (int) $line->getKey());
        $remaining = $lines->map(fn ($line) => InventoryQuantity::subtract((string) $line->quantity, $documented[$line->getKey()] ?? '0'))->all();
        if ($requested === null) {
            $quantities = array_filter($remaining, fn ($q) => InventoryQuantity::compare($q, '0') > 0);
            if ($quantities === []) {
                throw ValidationException::withMessages(['order' => 'Toutes les quantités de cette commande figurent déjà sur un bon de livraison.']);
            }

            return $quantities;
        }
        $quantities = [];
        foreach ($requested as $lineId => $quantity) {
            if (! $lines->has((int) $lineId)) {
                throw ValidationException::withMessages(['lines' => 'Une ligne demandée n’appartient pas à cette commande.']);
            }
            if ($quantity === null || $quantity === '' || InventoryQuantity::compare(InventoryQuantity::normalize((string) $quantity), '0') === 0) {
                continue;
            }
            $quantity = InventoryQuantity::positive((string) $quantity);
            if (InventoryQuantity::compare($quantity, $remaining[(int) $lineId]) > 0) {
                throw ValidationException::withMessages(['lines' => sprintf('« %s » : %s demandé(s), %s restant(s) à livrer sur la commande.',
                    $lines[(int) $lineId]->product_name, $quantity, $remaining[(int) $lineId])]);
            }
            $quantities[(int) $lineId] = $quantity;
        }
        if ($quantities === []) {
            throw ValidationException::withMessages(['lines' => 'Indiquez au moins une quantité à livrer.']);
        }

        return $quantities;
    }
}
