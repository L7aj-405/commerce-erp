<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SalesOrderProcurement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderApproval;
use App\Services\Procurement\PurchaseOrderLinePriceResolver;
use App\Services\Procurement\PurchaseOrderTotals;
use App\Services\PurchaseOrderNumberGenerator;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create the real supplier purchase order (BCF) for one or more open procurement
 * requirements of the same supplier and store — an explicit financial commitment,
 * never created automatically.
 *
 * Rules: procurement.manage in the requirements' organisation and store; every
 * requirement SUPPLIER_CONFIRMED, of that active supplier, on a still-existing
 * line of a DRAFT or CONFIRMED Sales Order (never a cancelled one). Ordering
 * normally happens while the order is still a draft: it is the received goods,
 * not the purchase order, that later make the order confirmable. The ordered
 * quantity defaults to what is not yet on an active purchase order and can never
 * exceed it, so a second click / a second order is refused, and a partly
 * ordered requirement only leaves its remainder. A requirement whose whole
 * quantity is then on purchase orders moves to ORDERED through
 * OrderProcurementAction. A client operation id makes a retried submit return
 * the same purchase order.
 */
class CreatePurchaseOrderFromProcurementRequirementsAction
{
    use MatchesActorTenant;

    public function __construct(
        private readonly PurchaseOrderNumberGenerator $numbers,
        private readonly OrderProcurementAction $orderProcurement,
        private readonly DeriveSalesOrderProcurementRequirementsAction $deriveRequirements,
        private readonly AuditLogger $audit,
        private readonly PurchaseOrderLinePriceResolver $prices,
        private readonly PurchaseOrderTotals $totals,
        private readonly PurchaseOrderApproval $approval,
    ) {}

    /**
     * @param  list<int>  $requirementIds
     * @param  array{expected_delivery_date?: ?string, notes?: ?string, quantities?: array<int|string, string|int|float>, unit_prices?: array<int|string, string|int|float|null>, apply_catalog_prices?: bool, sales_order_id?: ?int}  $data
     */
    public function execute(User $actor, Organization $organization, Supplier $supplier, array $requirementIds, array $data = [], ?string $clientOperationId = null): PurchaseOrder
    {
        $requirementIds = array_values(array_unique(array_map('intval', $requirementIds)));
        if ($requirementIds === []) {
            throw ValidationException::withMessages(['requirement_ids' => 'Sélectionnez au moins un besoin d’approvisionnement.']);
        }
        $this->authorize($actor, $organization);
        abort_unless((int) $supplier->organization_id === (int) $organization->getKey(), 404);

        return DB::transaction(function () use ($actor, $organization, $supplier, $requirementIds, $data, $clientOperationId) {
            if ($clientOperationId !== null) {
                $existing = PurchaseOrder::query()->where('organization_id', $organization->getKey())
                    ->where('client_operation_id', $clientOperationId)->first();
                if ($existing) {
                    return $existing; // retried submit
                }
            }

            // Canonical lock order (PUR-02 A-05): sales orders before their requirements, both by ascending id, as
            // forSalesOrder, receipt and cancellation do. The order ids are read plainly first, then re-verified.
            $orderIds = SalesOrderProcurement::query()->where('organization_id', $organization->getKey())
                ->whereKey($requirementIds)->pluck('sales_order_id')->unique()->sort()->values()->all();
            $orders = SalesOrder::query()->where('organization_id', $organization->getKey())
                ->whereKey($orderIds)->with('store')->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $requirements = SalesOrderProcurement::query()->where('organization_id', $organization->getKey())
                ->whereKey($requirementIds)
                ->when(isset($data['sales_order_id']), fn ($query) => $query->where('sales_order_id', (int) $data['sales_order_id']))
                ->orderBy('id')->lockForUpdate()->get();
            if ($requirements->count() !== count($requirementIds)
                || $requirements->contains(fn (SalesOrderProcurement $r) => ! $orders->has($r->sales_order_id))) {
                throw (new ModelNotFoundException)->setModel(SalesOrderProcurement::class, $requirementIds);
            }

            $storeIds = $requirements->pluck('store_id')->unique();
            if ($storeIds->count() !== 1) {
                throw ValidationException::withMessages(['requirement_ids' => 'Une commande fournisseur ne couvre qu’un seul magasin.']);
            }
            // A purchase order has one currency (A-05): orders in different currencies cannot be consolidated.
            if ($orders->pluck('currency_code')->unique()->count() > 1) {
                throw ValidationException::withMessages(['requirement_ids' => 'Ces commandes client sont dans des devises différentes : une commande fournisseur par devise.']);
            }
            // A price must target a requirement of this purchase order (never silently dropped).
            $strayPrices = array_diff(array_map('intval', array_keys($data['unit_prices'] ?? [])), $requirementIds);
            if ($strayPrices !== []) {
                throw ValidationException::withMessages(['unit_prices' => 'Un prix saisi ne correspond à aucun besoin de cette commande fournisseur.']);
            }
            $store = $orders->first()?->store;
            // Store access is proven like every store-scoped action: the web active
            // store, or the MCP connection (whose caller checks store membership).
            abort_unless($store !== null && $this->actorTenantMatches($actor, $organization, $store)
                && $actor->storeMemberships()->where('store_id', $store->getKey())->exists(), 403);

            $supplier = Supplier::query()->where('organization_id', $organization->getKey())->whereKey($supplier->getKey())->lockForUpdate()->firstOrFail();
            if (! $supplier->active) {
                throw ValidationException::withMessages(['supplier_id' => 'Ce fournisseur est inactif.']);
            }

            $ordered = SalesOrderProcurement::activePurchaseOrderQuantities((int) $organization->getKey(), $requirementIds, lock: true);
            $prepared = [];
            foreach ($requirements as $requirement) {
                $number = $requirement->procurement_number;
                if ((int) $requirement->supplier_id !== (int) $supplier->getKey()) {
                    throw ValidationException::withMessages(['requirement_ids' => "Le besoin {$number} est confirmé auprès d’un autre fournisseur."]);
                }
                // Legacy: a requirement marked "ordered" by hand, with no purchase
                // order behind it, is regularised by putting it on one.
                $legacyOrdered = $requirement->status === SupplierProcurementStatus::Ordered
                    && Decimal::compare($ordered[$requirement->getKey()] ?? '0.0000', '0') === 0;
                if ($requirement->status === SupplierProcurementStatus::Ordered && ! $legacyOrdered) {
                    throw ValidationException::withMessages(['requirement_ids' => "Le besoin {$number} est déjà commandé au fournisseur."]);
                }
                // A partly received requirement may still have a quantity not yet ordered.
                if (! $legacyOrdered && ! in_array($requirement->status, [SupplierProcurementStatus::SupplierConfirmed, SupplierProcurementStatus::PartiallyReceived], true)) {
                    throw ValidationException::withMessages(['requirement_ids' => "Le besoin {$number} n’est pas ouvert à la commande (disponibilité fournisseur non confirmée, annulé ou déjà traité)."]);
                }
                $order = $orders->get($requirement->sales_order_id);
                if ($order === null || ! in_array($order->status, [SalesOrderStatus::Draft, SalesOrderStatus::Confirmed], true)) {
                    throw ValidationException::withMessages(['requirement_ids' => 'Une commande client annulée ne peut plus être approvisionnée.']);
                }
                $line = $requirement->sales_order_line_id === null ? null : SalesOrderLine::query()->where('organization_id', $organization->getKey())
                    ->where('sales_order_id', $order->getKey())->whereKey($requirement->sales_order_line_id)->first();
                if ($line === null) {
                    throw ValidationException::withMessages(['requirement_ids' => "La ligne de commande du besoin {$number} n’existe plus."]);
                }

                $remaining = Decimal::subtract((string) $requirement->quantity, $ordered[$requirement->getKey()] ?? '0.0000');
                if (Decimal::compare($remaining, '0') <= 0) {
                    throw ValidationException::withMessages(['requirement_ids' => "Le besoin {$number} est déjà entièrement couvert par une commande fournisseur."]);
                }
                $requested = $data['quantities'][$requirement->getKey()] ?? null;
                $quantity = $requested === null || $requested === '' ? $remaining : Decimal::normalize((string) $requested);
                if (Decimal::compare($quantity, '0') <= 0) {
                    throw ValidationException::withMessages(["quantities.{$requirement->getKey()}" => 'La quantité commandée doit être positive.']);
                }
                if (Decimal::compare($quantity, $remaining) > 0) {
                    throw ValidationException::withMessages(["quantities.{$requirement->getKey()}" => "Il ne reste que {$remaining} à commander pour le besoin {$number}."]);
                }
                $prepared[] = [$requirement, $order, $line, $quantity];
            }

            $first = $orders->first();
            $purchaseOrder = new PurchaseOrder;
            $purchaseOrder->organization_id = $organization->getKey();
            $purchaseOrder->store_id = $store->getKey();
            $purchaseOrder->supplier_id = $supplier->getKey();
            $purchaseOrder->purchase_order_number = $this->numbers->next($organization);
            // Placing the order is the user's explicit act: created directly as ordered.
            $purchaseOrder->status = PurchaseOrderStatus::Ordered;
            $purchaseOrder->currency_code = $first->currency_code;
            $purchaseOrder->order_date = BusinessTime::today($organization);
            $purchaseOrder->expected_delivery_date = $data['expected_delivery_date'] ?? null;
            $purchaseOrder->notes = $data['notes'] ?? null;
            $purchaseOrder->client_operation_id = $clientOperationId;
            $purchaseOrder->ordered_at = now();
            $purchaseOrder->created_by_user_id = $actor->getKey();
            $purchaseOrder->ordered_by_user_id = $actor->getKey();
            $purchaseOrder->save();

            // PUR-03 T02: the line VAT defaults to the variant's tax rate, so the header total TTC is meaningful.
            $taxRates = ProductVariant::query()->where('organization_id', $organization->getKey())
                ->whereKey(array_map(fn (array $row) => (int) $row[0]->product_variant_id, $prepared))->with('taxRate')->get()
                ->mapWithKeys(fn (ProductVariant $variant) => [$variant->getKey() => $variant->taxRate ? Decimal::normalize((string) $variant->taxRate->rate) : null]);
            foreach ($prepared as $position => [$requirement, $order, $line, $quantity]) {
                $poLine = new PurchaseOrderLine;
                $poLine->organization_id = $organization->getKey();
                $poLine->purchase_order_id = $purchaseOrder->getKey();
                $poLine->sales_order_procurement_id = $requirement->getKey();
                $poLine->sales_order_id = $order->getKey();
                $poLine->sales_order_line_id = $line->getKey();
                $poLine->product_variant_id = $requirement->product_variant_id;
                $poLine->position = $position + 1;
                $poLine->quantity = $quantity;
                // P-01: explicit buyer price, else (web flow only) a compatible catalogue proposal, else none — never
                // supplier_unit_cost. MCP creation keeps its published contract: a suggested price is never written.
                $price = $this->prices->resolve((int) $organization->getKey(), (int) $supplier->getKey(), (int) $requirement->product_variant_id,
                    (string) $purchaseOrder->currency_code, $quantity, $data['unit_prices'][$requirement->getKey()] ?? null, (bool) ($data['apply_catalog_prices'] ?? false));
                $poLine->unit_price = $price['unit_price'];
                $poLine->price_source = $price['price_source'];
                $poLine->tax_rate = $taxRates[(int) $requirement->product_variant_id] ?? null;
                $poLine->save();
            }
            $this->totals->apply($purchaseOrder, $purchaseOrder->lines()->orderBy('position')->get());
            // PUR-03 T03 (D-A4, Q-03-1): above the organisation threshold (or with an unpriced line while one is set) the
            // order waits for approval: nothing is placed with the supplier and no requirement becomes ORDERED yet.
            $purchaseOrder->setRelation('organization', $organization);
            $pendingApproval = $this->approval->required($purchaseOrder);
            if ($pendingApproval) {
                $purchaseOrder->status = PurchaseOrderStatus::PendingApproval;
                $purchaseOrder->ordered_at = null;
                $purchaseOrder->ordered_by_user_id = null;
                $purchaseOrder->submitted_at = now();
                $purchaseOrder->submitted_by_user_id = $actor->getKey();
                $purchaseOrder->save();
            }

            $context = ['purchase_order_number' => $purchaseOrder->purchase_order_number, 'supplier_id' => $supplier->getKey(), 'supplier_name' => $supplier->name];
            $lines = array_map(fn (array $row) => [
                'procurement_id' => $row[0]->getKey(), 'procurement_number' => $row[0]->procurement_number,
                'sales_order_id' => $row[1]->getKey(), 'sales_order_number' => $row[1]->order_number,
                'sales_order_line_id' => $row[2]->getKey(), 'quantity' => $row[3],
            ], $prepared);
            foreach ($purchaseOrder->lines()->orderBy('position')->get(['position', 'unit_price', 'price_source']) as $index => $saved) {
                $lines[$index]['unit_price'] = $saved->unit_price === null ? null : (string) $saved->unit_price;
                $lines[$index]['price_source'] = $saved->price_source;
            }
            $this->audit->record('purchase_order.created', $actor, $organization, $store, $purchaseOrder, newValues: [
                ...$context, 'status' => $purchaseOrder->status->value, 'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString(), 'lines' => $lines,
            ]);
            if ($pendingApproval) {
                $this->audit->record('purchase_order.submitted', $actor, $organization, $store, $purchaseOrder, newValues: [
                    ...$context, 'status' => PurchaseOrderStatus::PendingApproval->value, 'total_ttc' => $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc,
                ]);

                return $purchaseOrder->load('lines');
            }
            $this->audit->record('purchase_order.ordered', $actor, $organization, $store, $purchaseOrder, oldValues: ['status' => PurchaseOrderStatus::Draft->value], newValues: [
                ...$context, 'status' => PurchaseOrderStatus::Ordered->value, 'ordered_at' => $purchaseOrder->ordered_at->toIso8601String(),
            ]);
            // PUR-04 (Q-04-2): placing an order issues revision 1 (snapshot only, inside the same locks).
            app(IssuePurchaseOrderRevisionAction::class)->execute($actor, $purchaseOrder, 'Commande passée au fournisseur', automatic: true);

            // Requirements whose whole quantity is now on purchase orders are ordered.
            foreach ($prepared as [$requirement, , , $quantity]) {
                $onOrders = Decimal::add($ordered[$requirement->getKey()] ?? '0.0000', $quantity);
                if (Decimal::compare($onOrders, (string) $requirement->quantity) >= 0 && $requirement->status === SupplierProcurementStatus::SupplierConfirmed) {
                    $this->orderProcurement->execute($actor, $requirement, array_filter([
                        'expected_at' => $purchaseOrder->expected_delivery_date?->toDateString(),
                        'purchase_order_id' => $purchaseOrder->getKey(),
                        'purchase_order_number' => $purchaseOrder->purchase_order_number,
                    ]));
                }
            }

            return $purchaseOrder->load('lines');
        });
    }

    /**
     * "Créer la commande fournisseur" from one Sales Order: every open requirement
     * of that supplier on that order. A requirement still to be derived from the
     * converted quotation (an order converted before requirements existed) is
     * created first, under the order lock, with the same derivation rules.
     *
     * @param  array{expected_delivery_date?: ?string, notes?: ?string, unit_prices?: array<int|string, string|int|float|null>, apply_catalog_prices?: bool}  $data
     */
    public function forSalesOrder(User $actor, SalesOrder $order, Supplier $supplier, array $data = [], ?string $clientOperationId = null): PurchaseOrder
    {
        $organization = $order->organization;
        $this->authorize($actor, $organization);
        // Phase 6: the sales order must belong to the request's environment.
        abort_unless((string) $order->sandbox_id === (string) app(SandboxContext::class)->id(), 404);

        return DB::transaction(function () use ($actor, $order, $organization, $supplier, $data, $clientOperationId) {
            if ($clientOperationId !== null && ($existing = PurchaseOrder::query()->where('organization_id', $organization->getKey())
                ->where('client_operation_id', $clientOperationId)->first())) {
                return $existing; // retried submit
            }
            $order = SalesOrder::query()->where('organization_id', $organization->getKey())->whereKey($order->getKey())
                ->with('store')->lockForUpdate()->firstOrFail();
            abort_unless($this->actorTenantMatches($actor, $organization, $order->store)
                && $actor->storeMemberships()->where('store_id', $order->store_id)->exists(), 403);

            $this->deriveRequirements->execute($actor, $order);

            $requirements = SalesOrderProcurement::query()->where('organization_id', $organization->getKey())
                ->where('sales_order_id', $order->getKey())->where('supplier_id', $supplier->getKey())
                ->whereIn('status', [SupplierProcurementStatus::SupplierConfirmed->value, SupplierProcurementStatus::PartiallyReceived->value])
                ->orderBy('id')->get(['id', 'quantity']);
            $onOrders = SalesOrderProcurement::activePurchaseOrderQuantities((int) $organization->getKey(), $requirements->modelKeys());
            $open = $requirements->filter(fn (SalesOrderProcurement $r) => Decimal::compare((string) $r->quantity, $onOrders[$r->getKey()] ?? '0.0000') > 0)
                ->map(fn (SalesOrderProcurement $r) => (int) $r->getKey())->values()->all();
            if ($open === []) {
                throw ValidationException::withMessages(['supplier_id' => 'Aucun besoin à commander auprès de ce fournisseur sur cette commande.']);
            }

            return $this->execute($actor, $organization, $supplier, $open, [...$data, 'sales_order_id' => $order->getKey()], $clientOperationId);
        });
    }

    private function authorize(User $actor, Organization $organization): void
    {
        abort_unless(
            $this->actorOrganizationMatches($actor, $organization)
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->hasPermission($organization, 'procurement.manage'),
            403
        );
    }
}
