<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderLineInvoicing;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-02 (P-05): "Solder le reliquat" — the supplier will not deliver the rest of one purchase-order line.
 *
 * closed_quantity = ordered − received. Refused when nothing remains, when the purchase order is not open to receipt, or
 * when non-void supplier invoices bill more than was received. The requirement's unreceived remainder becomes orderable
 * again (PARTIALLY_RECEIVED / SUPPLIER_CONFIRMED); the purchase order becomes RECEIVED (closed_short_at) once every line
 * is received or closed. Nothing moves in stock: only the commitment is ended. Audited (purchase_order_line.closed_short).
 *
 * Locks (canonical order): sales order -> requirement -> purchase order -> its lines -> supplier invoice lines.
 */
class ClosePurchaseOrderLineRemainderAction
{
    use MatchesActorTenant;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PurchaseOrderLineInvoicing $invoicing,
    ) {}

    public function execute(User $actor, PurchaseOrder $purchaseOrder, int $lineId, string $reason): PurchaseOrderLine
    {
        abort_unless($purchaseOrder->isSandboxInventory() === app(SandboxContext::class)->isSandbox(), 404);
        $purchaseOrder->loadMissing(['organization', 'store']);
        abort_unless(
            $this->actorTenantMatches($actor, $purchaseOrder->organization, $purchaseOrder->store)
            && $actor->organizationMemberships()->where('organization_id', $purchaseOrder->organization_id)->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
            && $actor->hasPermission($purchaseOrder->organization, 'procurement.manage'),
            403
        );
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Indiquez pourquoi le reliquat est soldé.']);
        }

        return DB::transaction(function () use ($actor, $purchaseOrder, $lineId, $reason) {
            $organizationId = $purchaseOrder->organization_id;
            $plain = PurchaseOrderLine::query()->where('organization_id', $organizationId)
                ->where('purchase_order_id', $purchaseOrder->getKey())->whereKey($lineId)
                ->firstOrFail(['id', 'sales_order_id', 'sales_order_procurement_id']);
            SalesOrder::query()->where('organization_id', $organizationId)->whereKey($plain->sales_order_id)->lockForUpdate()->first(['id']);
            $requirement = SalesOrderProcurement::query()->where('organization_id', $organizationId)
                ->whereKey($plain->sales_order_procurement_id)->lockForUpdate()->firstOrFail();
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $organizationId)
                ->whereKey($purchaseOrder->getKey())->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            $lines = PurchaseOrderLine::query()->where('organization_id', $organizationId)
                ->where('purchase_order_id', $purchaseOrder->getKey())->orderBy('id')->lockForUpdate()->get();
            $line = $lines->firstWhere('id', $lineId);
            if ($line === null || (int) $line->sales_order_procurement_id !== (int) $requirement->getKey()) {
                throw ValidationException::withMessages(['line' => 'Cette ligne a été modifiée entre-temps : rechargez la page.']);
            }

            if (! $purchaseOrder->status->isReceivable()) {
                throw ValidationException::withMessages(['line' => 'Cette commande fournisseur n’est pas ouverte : rien à solder.']);
            }
            $remainder = $line->openQuantity();
            if (Decimal::compare($remainder, '0') <= 0) {
                throw ValidationException::withMessages(['line' => 'Rien ne reste à recevoir sur cette ligne.']);
            }
            if (! $purchaseOrder->isSandboxInventory()) {
                $invoiced = $this->invoicing->quantities((int) $organizationId, [(int) $line->getKey()], lock: true)[$line->getKey()]['non_void'] ?? '0';
                if (Decimal::compare($invoiced, (string) $line->received_quantity) > 0) {
                    throw ValidationException::withMessages([
                        'line' => "Les factures fournisseur portent sur {$invoiced}, plus que la quantité reçue : corrigez d’abord la facture.",
                    ]);
                }
            }

            $line->closed_quantity = Decimal::add((string) $line->closed_quantity, $remainder);
            $line->closed_at = now();
            $line->closed_by_user_id = $actor->getKey();
            $line->close_reason = $reason;
            $line->save();

            // The remainder of the requirement no longer sits on an order: it may be ordered again.
            $oldRequirementStatus = $requirement->status;
            if ($requirement->status === SupplierProcurementStatus::Ordered) {
                $requirement->status = Decimal::compare((string) $requirement->received_quantity, '0') > 0
                    ? SupplierProcurementStatus::PartiallyReceived : SupplierProcurementStatus::SupplierConfirmed;
                $requirement->save();
            }

            $oldStatus = $purchaseOrder->status;
            if ($lines->every(fn (PurchaseOrderLine $l) => Decimal::compare($l->openQuantity(), '0') <= 0)) {
                $purchaseOrder->status = PurchaseOrderStatus::Received;
                $purchaseOrder->closed_short_at = now();
                $purchaseOrder->save();
            }

            $this->audit->record('purchase_order_line.closed_short', $actor, $purchaseOrder->organization, $purchaseOrder->store, $line,
                oldValues: ['purchase_order_status' => $oldStatus->value, 'requirement_status' => $oldRequirementStatus->value],
                newValues: [
                    'purchase_order_number' => $purchaseOrder->purchase_order_number,
                    'line_position' => $line->position,
                    'closed_quantity' => $remainder,
                    'received_quantity' => (string) $line->received_quantity,
                    'reason' => $reason,
                    'purchase_order_status' => $purchaseOrder->status->value,
                    'procurement_number' => $requirement->procurement_number,
                    'requirement_status' => $requirement->status->value,
                ]);

            return $line;
        });
    }
}
