<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderLineInvoicing;
use App\Services\Procurement\PurchaseOrderLinePriceResolver;
use App\Services\Procurement\PurchaseOrderTotals;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-02 (P-01): set or correct the negotiated unit price of one purchase-order line ("prix d'achat").
 *
 * Rules: procurement.manage in the organisation and membership of the purchase order's store; never on a cancelled
 * purchase order; frozen once an APPROVED supplier invoice references the line (the invoice is then the evidence).
 * Stale-form guard: the price the user saw (expected_unit_price, null when empty) must still be the stored one.
 * The previous value and source are kept in the audit log; the line records who changed it and when.
 *
 * Locks: purchase order -> its line -> (approved invoice lines, read FOR UPDATE).
 */
class UpdatePurchaseOrderLinePriceAction
{
    use MatchesActorTenant;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PurchaseOrderLineInvoicing $invoicing,
        private readonly PurchaseOrderTotals $totals,
    ) {}

    /** @param array{unit_price: mixed, expected_unit_price?: mixed} $data */
    public function execute(User $actor, PurchaseOrder $purchaseOrder, int $lineId, array $data): PurchaseOrderLine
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
        $price = Decimal::nonNegative((string) ($data['unit_price'] ?? ''), 'unit_price');
        $expected = array_key_exists('expected_unit_price', $data) && $data['expected_unit_price'] !== null && $data['expected_unit_price'] !== ''
            ? Decimal::normalize((string) $data['expected_unit_price'], 'expected_unit_price') : null;

        return DB::transaction(function () use ($actor, $purchaseOrder, $lineId, $price, $expected, $data) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $purchaseOrder->organization_id)
                ->whereKey($purchaseOrder->getKey())->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            $line = PurchaseOrderLine::query()->where('organization_id', $purchaseOrder->organization_id)
                ->where('purchase_order_id', $purchaseOrder->getKey())->whereKey($lineId)->lockForUpdate()->firstOrFail();

            if ($purchaseOrder->status === PurchaseOrderStatus::Cancelled) {
                throw ValidationException::withMessages(['unit_price' => 'Cette commande fournisseur est annulée : son prix ne peut plus être modifié.']);
            }
            $current = $line->unit_price === null ? null : Decimal::normalize((string) $line->unit_price);
            if (array_key_exists('expected_unit_price', $data) && $current !== $expected) {
                throw ValidationException::withMessages(['unit_price' => 'Le prix de cette ligne a été modifié entre-temps : rechargez la page.']);
            }
            if (! $purchaseOrder->isSandboxInventory()) {
                $invoiced = $this->invoicing->quantities((int) $purchaseOrder->organization_id, [(int) $line->getKey()], lock: true);
                if (Decimal::compare($invoiced[$line->getKey()]['approved'] ?? '0', '0') > 0) {
                    throw ValidationException::withMessages(['unit_price' => 'Prix figé : une facture fournisseur approuvée porte sur cette ligne.']);
                }
            }
            if ($current === $price && $line->price_source === PurchaseOrderLinePriceResolver::SOURCE_MANUAL) {
                return $line;
            }

            $old = ['unit_price' => $current, 'price_source' => $line->price_source];
            $line->unit_price = $price;
            $line->price_source = PurchaseOrderLinePriceResolver::SOURCE_MANUAL;
            $line->price_updated_at = now();
            $line->price_updated_by_user_id = $actor->getKey();
            $line->save();
            // PUR-03 T02: line and header totals follow the price (the purchase-order lock serialises every line writer).
            $this->totals->apply($purchaseOrder, PurchaseOrderLine::query()->where('organization_id', $purchaseOrder->organization_id)
                ->where('purchase_order_id', $purchaseOrder->getKey())->orderBy('id')->lockForUpdate()->get());
            $line->refresh();

            $this->audit->record('purchase_order_line.price_updated', $actor, $purchaseOrder->organization, $purchaseOrder->store, $line, $old, [
                'purchase_order_number' => $purchaseOrder->purchase_order_number,
                'line_position' => $line->position,
                'unit_price' => $price,
                'price_source' => PurchaseOrderLinePriceResolver::SOURCE_MANUAL,
                'currency_code' => $purchaseOrder->currency_code,
            ]);

            return $line;
        });
    }
}
