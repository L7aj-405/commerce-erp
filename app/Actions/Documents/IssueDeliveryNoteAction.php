<?php

namespace App\Actions\Documents;

use App\Actions\Documents\Concerns\AuthorizesDocumentAction;
use App\Enums\DeliveryNoteStatus;
use App\Enums\SalesOrderStatus;
use App\Models\DeliveryNote;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DeliveryNoteNumberGenerator;
use App\Services\Documents\DeliveryQuantityLedger;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentSnapshotVerifier;
use App\Services\DocumentTemplateRegistry;
use App\Services\Sandbox\SandboxDocumentNumberGenerator;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IssueDeliveryNoteAction
{
    use AuthorizesDocumentAction;

    public function __construct(
        private readonly DeliveryNoteNumberGenerator $numbers,
        private readonly DocumentSnapshotVerifier $verifier,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentTemplateRegistry $templates,
        private readonly AuditLogger $audit,
        private readonly SandboxDocumentNumberGenerator $testNumbers,
        private readonly DeliveryQuantityLedger $ledger,
    ) {}

    public function execute(User $actor, DeliveryNote $note): DeliveryNote
    {
        $this->authorizeDeliveryNote($actor, $note, 'delivery_notes.issue');

        return DB::transaction(function () use ($actor, $note) {
            $note = DeliveryNote::query()->where('organization_id', $note->organization_id)->where('store_id', $note->store_id)
                ->whereKey($note->getKey())->lockForUpdate()->with(['organization', 'store', 'salesOrder.lines', 'lines'])->firstOrFail();
            if ($note->status !== DeliveryNoteStatus::Draft) {
                throw ValidationException::withMessages(['delivery_note' => 'Only a draft Delivery Note can be issued.']);
            }
            // Issuing the Bon de livraison is a DOCUMENT operation only: the goods stay
            // with us and their stock stays reserved. Stock leaves only when a shipment
            // is explicitly handed over (App\Actions\Fulfillment / direct hand-over).
            $order = SalesOrder::query()->where('organization_id', $note->organization_id)->whereKey($note->sales_order_id)->lockForUpdate()->firstOrFail();
            $test = $note->sandbox_id !== null;
            if (! in_array($order->status, $test ? [SalesOrderStatus::Draft, SalesOrderStatus::Confirmed] : [SalesOrderStatus::Confirmed], true)) {
                throw ValidationException::withMessages(['order' => 'Only a confirmed Sales Order can have an issued Delivery Note.']);
            }
            // CP-03 quantity rule (replaces "one issued full note"): issued quantities per order line never exceed the order.
            $order->setRelation('lines', $note->salesOrder->lines);
            $issued = $this->ledger->documented($order, excludeNoteId: (int) $note->getKey(), issuedOnly: true);
            if ($note->scope !== DeliveryNote::SCOPE_PARTIAL && $issued !== []) {
                throw ValidationException::withMessages(['order' => 'This Sales Order already has an issued full Delivery Note.']);
            }
            foreach ($note->lines as $line) {
                $ordered = (string) $note->salesOrder->lines->firstWhere('id', $line->sales_order_line_id)?->quantity;
                if (InventoryQuantity::compare(InventoryQuantity::add($issued[$line->sales_order_line_id] ?? '0', (string) $line->quantity), $ordered) > 0) {
                    throw ValidationException::withMessages(['order' => sprintf('« %s » : la quantité documentée dépasserait la quantité commandée.', $line->product_name)]);
                }
            }
            $this->verifier->verifyDeliveryNote($note);
            $note->seller_snapshot = $this->sellerProfile->freezeCurrentPresentationSettings(
                $note->seller_snapshot,
                $note->organization,
            );
            $this->sellerProfile->validate($note->seller_snapshot);
            $this->templates->deliveryNoteView($note->template_version);
            $note->delivery_note_number = $test
                ? $this->testNumbers->next($note->organization, SandboxDocumentNumberGenerator::DELIVERY_NOTE)
                : $this->numbers->next($note->organization);
            $note->status = DeliveryNoteStatus::Issued;
            $note->issued_at = now();
            $note->issued_by_user_id = $actor->getKey();
            $note->save();
            $this->audit->record('delivery_note.issued', $actor, $note->organization, $note->store, $note, oldValues: ['status' => DeliveryNoteStatus::Draft->value], newValues: [
                'delivery_note_number' => $note->delivery_note_number, 'sales_order_number' => $note->salesOrder->order_number,
                'delivery_date' => $note->delivery_date->toDateString(), 'status' => DeliveryNoteStatus::Issued->value,
            ]);

            return $note;
        });
    }
}
