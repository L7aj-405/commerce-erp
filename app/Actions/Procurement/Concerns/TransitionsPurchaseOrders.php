<?php

namespace App\Actions\Procurement\Concerns;

use App\Actions\Procurement\IssuePurchaseOrderRevisionAction;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T03: shared steps of submit / approve / reject.
 *
 * Lock order (canonical): sales orders → requirements → purchase order → its lines. The linked ids are read plainly first
 * and re-verified under lock. Placing an order (→ ordered) moves each fully covered SUPPLIER_CONFIRMED requirement to
 * ORDERED, as the sales-driven creation always did; a draft or an order waiting for approval commits nothing to it.
 */
trait TransitionsPurchaseOrders
{
    /** @return array{0: PurchaseOrder, 1: Collection<int, PurchaseOrderLine>, 2: Collection<int, SalesOrderProcurement>} */
    private function lockForTransition(PurchaseOrder $purchaseOrder): array
    {
        $organizationId = (int) $purchaseOrder->organization_id;
        $plain = PurchaseOrderLine::query()->where('organization_id', $organizationId)->where('purchase_order_id', $purchaseOrder->getKey())
            ->get(['sales_order_id', 'sales_order_procurement_id']);
        $orderIds = $plain->pluck('sales_order_id')->filter()->unique()->sort()->values()->all();
        $requirementIds = $plain->pluck('sales_order_procurement_id')->filter()->unique()->sort()->values()->all();
        if ($orderIds !== []) {
            SalesOrder::query()->where('organization_id', $organizationId)->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $requirements = $requirementIds === [] ? new Collection : SalesOrderProcurement::query()->where('organization_id', $organizationId)
            ->whereKey($requirementIds)->orderBy('id')->lockForUpdate()->get();

        $purchaseOrder = PurchaseOrder::query()->where('organization_id', $organizationId)->whereKey($purchaseOrder->getKey())
            ->with(['organization', 'store'])->lockForUpdate()->firstOrFail();
        $lines = PurchaseOrderLine::query()->where('organization_id', $organizationId)->where('purchase_order_id', $purchaseOrder->getKey())
            ->orderBy('id')->lockForUpdate()->get();
        if ($lines->pluck('sales_order_procurement_id')->filter()->diff($requirements->modelKeys())->isNotEmpty()) {
            throw ValidationException::withMessages(['purchase_order' => 'Cette commande fournisseur a été modifiée entre-temps : rechargez la page.']);
        }

        return [$purchaseOrder, $lines, $requirements->keyBy('id')];
    }

    /**
     * The order is placed with the supplier: ordered status, ordering trail, requirements fully on purchase orders → ORDERED.
     *
     * @param  Collection<int, PurchaseOrderLine>  $lines
     * @param  Collection<int, SalesOrderProcurement>  $requirements
     */
    private function place(User $actor, PurchaseOrder $purchaseOrder, Collection $lines, Collection $requirements): void
    {
        $purchaseOrder->status = PurchaseOrderStatus::Ordered;
        $purchaseOrder->ordered_at = now();
        $purchaseOrder->ordered_by_user_id = $actor->getKey();
        $purchaseOrder->save();

        $this->audit->record('purchase_order.ordered', $actor, $purchaseOrder->organization, $purchaseOrder->store, $purchaseOrder,
            newValues: ['purchase_order_number' => $purchaseOrder->purchase_order_number, 'status' => PurchaseOrderStatus::Ordered->value,
                'ordered_at' => $purchaseOrder->ordered_at->toIso8601String(), 'total_ttc' => $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc]);
        // PUR-04 (Q-04-2): placing an order issues revision 1 (snapshot only; the order and its lines are already locked).
        app(IssuePurchaseOrderRevisionAction::class)->execute($actor, $purchaseOrder, 'Commande passée au fournisseur', automatic: true);

        if ($requirements->isEmpty()) {
            return;
        }
        // Coverage counts only orders placed with the supplier: a quantity on a draft or a pending order is not ordered yet.
        $onOrders = PurchaseOrderLine::query()->where('organization_id', $purchaseOrder->organization_id)
            ->whereIn('sales_order_procurement_id', $requirements->modelKeys())
            ->whereHas('purchaseOrder', fn ($query) => $query->whereIn('status', [PurchaseOrderStatus::Ordered->value, PurchaseOrderStatus::PartiallyReceived->value, PurchaseOrderStatus::Received->value]))
            ->get(['sales_order_procurement_id', 'quantity', 'closed_quantity'])->groupBy('sales_order_procurement_id')
            ->map(fn ($rows) => $rows->reduce(fn (string $sum, PurchaseOrderLine $line) => Decimal::add($sum, Decimal::subtract((string) $line->quantity, (string) ($line->closed_quantity ?? '0'))), '0.0000'))
            ->all();
        $orders = SalesOrder::query()->where('organization_id', $purchaseOrder->organization_id)
            ->whereKey($requirements->pluck('sales_order_id')->unique()->all())->get(['id', 'order_number', 'status'])->keyBy('id');
        foreach ($requirements as $requirement) {
            if ($requirement->status !== SupplierProcurementStatus::SupplierConfirmed
                || Decimal::compare($onOrders[$requirement->getKey()] ?? '0.0000', (string) $requirement->quantity) < 0) {
                continue;
            }
            // Same transition as OrderProcurementAction, done here because every row is already locked in canonical order
            // and the approver holds procurement.approve, not necessarily procurement.manage.
            $order = $orders->get($requirement->sales_order_id);
            if ($order === null || ! in_array($order->status, [SalesOrderStatus::Draft, SalesOrderStatus::Confirmed], true)) {
                throw ValidationException::withMessages(['status' => 'Une commande client liée a été annulée : retirez sa ligne avant de commander.']);
            }
            $requirement->status = SupplierProcurementStatus::Ordered;
            $requirement->ordered_at = now();
            $requirement->ordered_by_user_id = $actor->getKey();
            if ($requirement->expected_at === null && $purchaseOrder->expected_delivery_date !== null) {
                $requirement->expected_at = $purchaseOrder->expected_delivery_date;
            }
            $requirement->save();
            $this->audit->record('procurement.ordered', $actor, $purchaseOrder->organization, $purchaseOrder->store, $requirement, newValues: [
                'procurement_number' => $requirement->procurement_number, 'sales_order_id' => $requirement->sales_order_id,
                'sales_order_number' => $order->order_number, 'supplier_id' => $requirement->supplier_id, 'quantity' => $requirement->quantity,
                'ordered_at' => $requirement->ordered_at->toIso8601String(),
                'purchase_order_id' => $purchaseOrder->getKey(), 'purchase_order_number' => $purchaseOrder->purchase_order_number,
            ]);
        }
    }

    /** Store-scoped access (D-A2): the actor's active store is the purchase order's and they are a member of it. */
    private function assertStoreAccess(User $actor, PurchaseOrder $purchaseOrder): void
    {
        abort_unless($this->actorTenantMatches($actor, $purchaseOrder->organization, $purchaseOrder->store)
            && $actor->organizationMemberships()->where('organization_id', $purchaseOrder->organization_id)->where('status', 'active')->exists()
            && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists(), 403);
    }
}
