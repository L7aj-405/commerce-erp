<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\AuthorizesReplenishment;
use App\Enums\PurchaseRequestStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T05: convert the open lines of a purchase request into DRAFT purchase orders, one per supplier (D-B2 split).
 *
 * Lock order: purchase request → its lines, then each draft is created by CreatePurchaseOrderAction (supplier, sequence).
 * A converted line keeps purchase_order_line_id (unique): converting again skips it, so a double click or a second
 * buyer creates no second purchase-order line (RT-03-07). Every open line needs a supplier (suggested or chosen here).
 */
class ConvertPurchaseRequestAction
{
    use AuthorizesReplenishment;

    public function __construct(
        private readonly CreatePurchaseOrderAction $createPurchaseOrder,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{suppliers?: array<int|string, int|string|null>, expected_delivery_date?: ?string}  $data  suppliers keyed by request line id
     * @return Collection<int, PurchaseOrder> the drafts created by this call
     */
    public function execute(User $actor, PurchaseRequest $request, array $data = []): Collection
    {
        $organization = $request->organization()->firstOrFail();
        $this->authorizeReplenishment($actor, $organization, ['procurement.orders.create']);

        return DB::transaction(function () use ($actor, $organization, $request, $data) {
            $request = PurchaseRequest::query()->where('organization_id', $organization->getKey())->whereKey($request->getKey())
                ->with('store')->lockForUpdate()->firstOrFail();
            abort_unless((int) $actor->active_store_id === (int) $request->store_id
                && $actor->storeMemberships()->where('store_id', $request->store_id)->exists(), 403);
            $lines = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())->where('purchase_request_id', $request->getKey())
                ->orderBy('id')->lockForUpdate()->get();
            if ($request->status === PurchaseRequestStatus::Cancelled) {
                throw ValidationException::withMessages(['status' => 'Cette demande d’achat est annulée.']);
            }
            $open = $lines->whereNull('purchase_order_line_id');
            if ($open->isEmpty()) {
                return collect(); // already converted (retry)
            }

            $groups = [];
            foreach ($open as $line) {
                $chosen = $data['suppliers'][$line->getKey()] ?? null;
                $supplierId = (int) ($chosen ?: $line->suggested_supplier_id);
                if ($supplierId === 0) {
                    throw ValidationException::withMessages(["suppliers.{$line->getKey()}" => 'Choisissez le fournisseur de chaque ligne avant de convertir.']);
                }
                $groups[$supplierId][] = $line;
            }
            ksort($groups);

            $created = collect();
            foreach ($groups as $supplierId => $group) {
                $purchaseOrder = $this->createPurchaseOrder->execute($actor, $organization, [
                    'store_id' => $request->store_id, 'supplier_id' => $supplierId,
                    'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                    'notes' => "Demande d’achat {$request->request_number}",
                    'lines' => array_map(fn (PurchaseRequestLine $line) => [
                        'product_variant_id' => $line->product_variant_id, 'demand_type' => 'stock', 'quantity' => (string) $line->quantity,
                    ], $group),
                ]);
                $poLines = $purchaseOrder->lines()->orderBy('position')->get()->values();
                foreach (array_values($group) as $index => $line) {
                    $line->purchase_order_line_id = $poLines[$index]->getKey();
                    $line->save();
                }
                $created->push($purchaseOrder);
            }
            $request->status = PurchaseRequestStatus::Converted;
            $request->save();
            $this->audit->record('purchase_request.converted', $actor, $organization, $request->store, $request, newValues: [
                'request_number' => $request->request_number,
                'purchase_orders' => $created->map(fn ($po) => ['id' => $po->getKey(), 'purchase_order_number' => $po->purchase_order_number])->all(),
            ]);

            return $created;
        });
    }
}
