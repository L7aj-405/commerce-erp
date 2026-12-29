<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\TransitionsPurchaseOrders;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderRevision;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentPdfService;
use App\Services\DocumentTemplateRegistry;
use App\Services\Procurement\PurchaseOrderSnapshot;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-04 T04 (R-08, Q-04-2): freeze the current content of a placed purchase order as its next revision. Live-only.
 *
 * `automatic` (issue as part of another operation, which authorised the actor — placement of the order): no permission
 * check of its own, an unchanged order returns its last revision, Test Mode does nothing, and NO PDF is rendered inside the
 * caller's locks (a rendering failure must never undo a placement): `pdf_sha256` is then recorded the first time the
 * revision's PDF is generated (PurchaseOrderDocumentController::revisionPdf) — the only field ever filled after issue.
 *
 * Locks (canonical position 4): purchase order -> its lines. Receipts are never written. Safe inside an outer transaction.
 */
class IssuePurchaseOrderRevisionAction
{
    use MatchesActorTenant;
    use TransitionsPurchaseOrders;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PurchaseOrderSnapshot $snapshots,
        private readonly DocumentPdfService $documents,
        private readonly DocumentTemplateRegistry $templates,
    ) {}

    public function execute(User $actor, PurchaseOrder $purchaseOrder, ?string $reason = null, bool $automatic = false): ?PurchaseOrderRevision
    {
        if (app(SandboxContext::class)->isSandbox()) {
            abort_unless($automatic, 404);

            return null;
        }
        if (! $automatic) {
            $purchaseOrder->loadMissing(['organization', 'store']);
            $this->assertStoreAccess($actor, $purchaseOrder);
            abort_unless($actor->hasPermission($purchaseOrder->organization, 'procurement.documents.send'), 403);
        }

        return DB::transaction(function () use ($actor, $purchaseOrder, $reason, $automatic) {
            $order = PurchaseOrder::query()->where('organization_id', $purchaseOrder->organization_id)
                ->whereKey($purchaseOrder->getKey())->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            $lines = PurchaseOrderLine::query()->where('organization_id', $order->organization_id)
                ->where('purchase_order_id', $order->getKey())->orderBy('id')->lockForUpdate()->get();
            if (! in_array($order->status, [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received], true)) {
                throw ValidationException::withMessages(['purchase_order' => 'Seule une commande fournisseur passée au fournisseur peut être émise.']);
            }

            $snapshot = $this->snapshots->build($order, $lines);
            $hash = $this->snapshots->contentHash($snapshot);
            $last = PurchaseOrderRevision::query()->where('organization_id', $order->organization_id)
                ->where('purchase_order_id', $order->getKey())->orderByDesc('revision_number')->lockForUpdate()->first();
            if ($last !== null && $last->content_sha256 === $hash) {
                if ($automatic) {
                    return $last;
                }
                throw ValidationException::withMessages(['purchase_order' => "Aucune modification depuis la révision {$last->revision_number}."]);
            }

            $reason = trim((string) $reason) === '' ? null : trim((string) $reason);
            $revision = new PurchaseOrderRevision;
            $revision->forceFill([
                'organization_id' => $order->organization_id,
                'purchase_order_id' => $order->getKey(),
                'revision_number' => (int) $order->current_revision + 1,
                'snapshot' => $snapshot,
                'content_sha256' => $hash,
                'template_version' => $this->templates->currentPurchaseOrderVersion(),
                'reason' => $reason,
                'issued_at' => now(),
                'issued_by_user_id' => $actor->getKey(),
            ]);
            if (! $automatic) {
                $revision->pdf_sha256 = hash('sha256', $this->documents->purchaseOrder($order, $revision)['bytes']);
            }
            $revision->save();

            $order->current_revision = $revision->revision_number;
            $order->save();
            $purchaseOrder->setAttribute('current_revision', $revision->revision_number);
            $purchaseOrder->syncOriginalAttribute('current_revision');

            $this->audit->record('purchase_order.revision_issued', $actor, $order->organization, $order->store, $order, newValues: [
                'purchase_order_number' => $order->purchase_order_number,
                'revision_number' => $revision->revision_number,
                'content_sha256' => $hash,
                'reason' => $reason,
            ]);

            return $revision;
        });
    }
}
