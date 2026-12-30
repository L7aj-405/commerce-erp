<?php

namespace App\Actions\Procurement\Receipts;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\CatalogStatus;
use App\Enums\PurchaseSubstitutionStatus;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseSubstitution;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-05 T04 (R-12, Q-05-4): the supplier delivers another article for a purchase-order line.
 *
 * A substitution is requested (`procurement.receive`) and decided by someone else (`procurement.substitutions.approve`,
 * approver ≠ requester). It never changes the purchase-order line: a goods receipt may then receive the substitute article
 * on that line, up to the approved quantity, and the stock moves on the article actually received. Stock / new-product
 * lines only — a sales-order line keeps the article the customer ordered (documented limitation).
 *
 * Lock order: purchase order → its line → substitutions.
 */
class ManagePurchaseSubstitutionAction
{
    use MatchesActorTenant;

    public function __construct(private readonly AuditLogger $audit) {}

    public function request(User $actor, PurchaseOrder $purchaseOrder, int $lineId, int $substituteVariantId, mixed $quantity, string $reason): PurchaseSubstitution
    {
        $this->authorize($actor, $purchaseOrder, 'procurement.receive');
        $reason = trim(mb_substr($reason, 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de la substitution.']);
        }
        if (! is_numeric($quantity) || Decimal::compare(Decimal::normalize((string) $quantity), '0') <= 0) {
            throw ValidationException::withMessages(['quantity' => 'La quantité doit être positive.']);
        }
        $quantity = InventoryQuantity::normalize((string) $quantity);
        $orgId = (int) $purchaseOrder->organization_id;

        return DB::transaction(function () use ($actor, $purchaseOrder, $lineId, $substituteVariantId, $quantity, $reason, $orgId) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($purchaseOrder->getKey())->with(['organization', 'store'])->lockForUpdate()->firstOrFail();
            $line = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())->whereKey($lineId)->lockForUpdate()->firstOrFail();
            if (! $purchaseOrder->status->isReceivable()) {
                throw ValidationException::withMessages(['purchase_order' => 'Cette commande fournisseur n’est pas ouverte à la réception.']);
            }
            if ($line->isForSalesOrder()) {
                throw ValidationException::withMessages(['purchase_order_line_id' => 'Une ligne liée à une commande client garde l’article commandé par le client.']);
            }
            if ((int) $line->product_variant_id === $substituteVariantId) {
                throw ValidationException::withMessages(['substitute_variant_id' => 'Choisissez un article différent de l’article commandé.']);
            }
            $variant = ProductVariant::query()->where('organization_id', $orgId)->whereKey($substituteVariantId)->with('product')->first();
            if ($variant === null || $variant->status !== CatalogStatus::Active || ($variant->product !== null && $variant->product->status !== CatalogStatus::Active)) {
                throw ValidationException::withMessages(['substitute_variant_id' => 'Article de remplacement introuvable ou inactif.']);
            }
            $open = $line->openQuantity();
            if (Decimal::compare($quantity, $open) > 0) {
                throw ValidationException::withMessages(['quantity' => "La quantité dépasse le reste à recevoir ({$open})."]);
            }

            $substitution = new PurchaseSubstitution;
            $substitution->organization_id = $orgId;
            $substitution->purchase_order_id = $purchaseOrder->getKey();
            $substitution->purchase_order_line_id = $line->getKey();
            $substitution->substitute_variant_id = $variant->getKey();
            $substitution->quantity = $quantity;
            $substitution->reason = $reason;
            $substitution->status = PurchaseSubstitutionStatus::Requested;
            $substitution->requested_by_user_id = $actor->getKey();
            $substitution->save();

            $this->audit->record('purchase_substitution.requested', $actor, $purchaseOrder->organization, $purchaseOrder->store, $substitution, newValues: [
                'purchase_order_number' => $purchaseOrder->purchase_order_number, 'purchase_order_line_id' => $line->getKey(),
                'ordered_variant_id' => $line->product_variant_id, 'substitute_variant_id' => $variant->getKey(), 'quantity' => $quantity, 'reason' => $reason,
            ]);

            return $substitution;
        });
    }

    public function decide(User $actor, PurchaseSubstitution $substitution, bool $approve, ?string $note): PurchaseSubstitution
    {
        $purchaseOrder = PurchaseOrder::query()->where('organization_id', $substitution->organization_id)->whereKey($substitution->purchase_order_id)->firstOrFail();
        $this->authorize($actor, $purchaseOrder, 'procurement.substitutions.approve');
        $note = $note === null ? null : (trim(mb_substr($note, 0, 1000)) ?: null);
        if (! $approve && $note === null) {
            throw ValidationException::withMessages(['note' => 'Indiquez le motif du refus.']);
        }
        $orgId = (int) $purchaseOrder->organization_id;

        return DB::transaction(function () use ($actor, $substitution, $approve, $note, $orgId, $purchaseOrder) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($purchaseOrder->getKey())->with(['organization', 'store'])->lockForUpdate()->firstOrFail();
            PurchaseOrderLine::query()->where('organization_id', $orgId)->whereKey($substitution->purchase_order_line_id)->lockForUpdate()->firstOrFail();
            $substitution = PurchaseSubstitution::query()->where('organization_id', $orgId)->whereKey($substitution->getKey())->lockForUpdate()->firstOrFail();
            if ($substitution->status !== PurchaseSubstitutionStatus::Requested) {
                throw ValidationException::withMessages(['substitution' => 'Cette substitution a déjà été traitée.']);
            }
            if ((int) $substitution->requested_by_user_id === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['substitution' => 'La substitution doit être validée par une autre personne que le demandeur.']);
            }
            $substitution->status = $approve ? PurchaseSubstitutionStatus::Approved : PurchaseSubstitutionStatus::Rejected;
            $substitution->decided_at = now();
            $substitution->decided_by_user_id = $actor->getKey();
            $substitution->decision_note = $note;
            $substitution->save();

            $this->audit->record($approve ? 'purchase_substitution.approved' : 'purchase_substitution.rejected', $actor, $purchaseOrder->organization, $purchaseOrder->store, $substitution,
                oldValues: ['status' => PurchaseSubstitutionStatus::Requested->value],
                newValues: ['status' => $substitution->status->value, 'purchase_order_number' => $purchaseOrder->purchase_order_number, 'note' => $note]);

            return $substitution;
        });
    }

    /** Quantity of an approved substitution not yet used by a posted (not reversed) goods receipt. Caller holds the PO line lock. */
    public static function remaining(PurchaseSubstitution $substitution): string
    {
        $used = DB::table('goods_receipt_lines as l')
            ->join('goods_receipts as r', fn ($join) => $join->on('r.id', '=', 'l.goods_receipt_id')->on('r.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $substitution->organization_id)->where('l.purchase_substitution_id', $substitution->getKey())
            ->where('r.status', 'posted')->selectRaw('COALESCE(SUM(l.accepted_quantity + l.quarantine_quantity), 0) as qty')->value('qty');

        return InventoryQuantity::subtract(InventoryQuantity::normalize((string) $substitution->quantity), InventoryQuantity::normalize((string) $used));
    }

    private function authorize(User $actor, PurchaseOrder $purchaseOrder, string $permission): void
    {
        abort_if(app(SandboxContext::class)->isSandbox() || $purchaseOrder->isSandboxInventory(), 404);
        $purchaseOrder->loadMissing(['organization', 'store']);
        $organization = $purchaseOrder->organization;
        abort_unless($this->actorTenantMatches($actor, $organization, $purchaseOrder->store)
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists()
            && $actor->hasPermission($organization, $permission), 403);
    }
}
