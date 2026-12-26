<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\PreparesPurchaseOrderDraftLines;
use App\Enums\PurchaseOrderStatus;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderLinePriceResolver;
use App\Services\Procurement\PurchaseOrderTotals;
use App\Services\PurchaseOrderNumberGenerator;
use App\Support\BusinessTime;
use App\Support\ExchangeRateSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T02 (P-02, R-01, R-02): a DRAFT purchase order for stock or new products, independent of any sales order.
 *
 * Rules: `procurement.orders.create`, the actor's active store and a membership of it (D-A2: purchasing is store-scoped);
 * an active supplier of the organisation; currency = supplier default currency, else the organisation currency (P-17);
 * prices: explicit → manual, else a compatible catalogue term (D-A5) → catalog, else none. Totals are computed
 * (PurchaseOrderTotals). Nothing is committed to the supplier yet: submission / approval / ordering is T03. A client
 * operation id makes a retried submit return the same draft.
 */
class CreatePurchaseOrderAction
{
    use MatchesActorTenant;
    use PreparesPurchaseOrderDraftLines;

    public function __construct(
        private readonly PurchaseOrderNumberGenerator $numbers,
        private readonly PurchaseOrderLinePriceResolver $prices,
        private readonly PurchaseOrderTotals $totals,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{store_id: int, supplier_id: int, expected_delivery_date?: ?string, notes?: ?string, freight_ht?: string|int|float|null, exchange_rate?: ?string, exchange_rate_date?: ?string, lines: list<array<string, mixed>>}  $data
     */
    /**
     * @param  array<int, array{supplier_quotation_line_id: int, unit_price: string}>  $quotationSources  internal (PUR-04 conversion), keyed
     *                                                                                                    by line index: the line is priced from that quotation line (price_source quotation), never from HTTP input
     */
    public function execute(User $actor, Organization $organization, array $data, ?string $clientOperationId = null, array $quotationSources = []): PurchaseOrder
    {
        $this->authorizeIndependentPurchasing($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $data, $clientOperationId, $quotationSources) {
            if ($clientOperationId !== null && ($existing = PurchaseOrder::query()->where('organization_id', $organization->getKey())
                ->where('client_operation_id', $clientOperationId)->first())) {
                return $existing->load('lines'); // retried submit
            }

            $store = Store::query()->where('organization_id', $organization->getKey())->whereKey((int) ($data['store_id'] ?? 0))->first();
            abort_unless($store !== null && $this->actorTenantMatches($actor, $organization, $store)
                && $actor->storeMemberships()->where('store_id', $store->getKey())->exists(), 403);

            // Lock order: purchase orders and their lines are new rows; the supplier (level 8) is the only existing row locked.
            $supplier = Supplier::query()->where('organization_id', $organization->getKey())->whereKey((int) ($data['supplier_id'] ?? 0))->lockForUpdate()->first();
            if ($supplier === null) {
                throw ValidationException::withMessages(['supplier_id' => 'Fournisseur introuvable.']);
            }
            if (! $supplier->active) {
                throw ValidationException::withMessages(['supplier_id' => 'Ce fournisseur est inactif.']);
            }
            $currency = $this->purchaseCurrency($supplier);
            $exchange = ExchangeRateSnapshot::from($organization, $currency, $data['exchange_rate'] ?? null, $data['exchange_rate_date'] ?? null);
            $prepared = $this->prepareDraftLines($organization, $supplier, $currency, $data['lines'] ?? [], $this->prices);

            $purchaseOrder = new PurchaseOrder;
            $purchaseOrder->organization_id = $organization->getKey();
            $purchaseOrder->store_id = $store->getKey();
            $purchaseOrder->supplier_id = $supplier->getKey();
            $purchaseOrder->purchase_order_number = $this->numbers->next($organization);
            $purchaseOrder->status = PurchaseOrderStatus::Draft;
            $purchaseOrder->currency_code = $currency;
            $purchaseOrder->exchange_rate = $exchange['exchange_rate'];
            $purchaseOrder->exchange_rate_date = $exchange['exchange_rate_date'];
            $purchaseOrder->order_date = BusinessTime::today($organization);
            $purchaseOrder->expected_delivery_date = ($data['expected_delivery_date'] ?? null) ?: null;
            $purchaseOrder->notes = ($data['notes'] ?? null) ?: null;
            $purchaseOrder->freight_ht = $this->freight($data['freight_ht'] ?? null);
            $purchaseOrder->client_operation_id = $clientOperationId;
            $purchaseOrder->created_by_user_id = $actor->getKey();
            $purchaseOrder->save();

            foreach ($prepared as $position => $line) {
                $poLine = new PurchaseOrderLine;
                $poLine->organization_id = $organization->getKey();
                $poLine->purchase_order_id = $purchaseOrder->getKey();
                $poLine->demand_type = $line['demand_type'];
                $poLine->product_variant_id = $line['variant']->getKey();
                $poLine->supplier_sku = $line['supplier_sku'];
                $poLine->position = $position + 1;
                $poLine->quantity = $line['quantity'];
                $poLine->unit_price = $line['unit_price'];
                $poLine->price_source = $line['price_source'];
                if (isset($quotationSources[$position])) {
                    $poLine->unit_price = $quotationSources[$position]['unit_price'];
                    $poLine->price_source = PurchaseOrderLinePriceResolver::SOURCE_QUOTATION;
                    $poLine->supplier_quotation_line_id = $quotationSources[$position]['supplier_quotation_line_id'];
                }
                $poLine->discount_rate = $line['discount_rate'];
                $poLine->tax_rate = $line['tax_rate'];
                $poLine->save();
            }

            $lines = $purchaseOrder->lines()->orderBy('position')->get();
            $this->totals->apply($purchaseOrder, $lines);

            $this->audit->record('purchase_order.created', $actor, $organization, $store, $purchaseOrder, newValues: [
                'purchase_order_number' => $purchaseOrder->purchase_order_number, 'supplier_id' => $supplier->getKey(), 'supplier_name' => $supplier->name,
                'status' => PurchaseOrderStatus::Draft->value, 'currency_code' => $currency, 'freight_ht' => (string) $purchaseOrder->freight_ht,
                'exchange_rate' => $exchange['exchange_rate'], 'exchange_rate_date' => $exchange['exchange_rate_date'],
                'total_ttc' => $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc,
                'lines' => $lines->map(fn (PurchaseOrderLine $l) => [
                    'demand_type' => $l->demand_type->value, 'product_variant_id' => $l->product_variant_id, 'quantity' => (string) $l->quantity,
                    'unit_price' => $l->unit_price === null ? null : (string) $l->unit_price, 'price_source' => $l->price_source,
                    'supplier_quotation_line_id' => $l->supplier_quotation_line_id,
                    'discount_rate' => (string) $l->discount_rate, 'tax_rate' => $l->tax_rate === null ? null : (string) $l->tax_rate,
                ])->all(),
            ]);

            return $purchaseOrder->load('lines');
        });
    }
}
