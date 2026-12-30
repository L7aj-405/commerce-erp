<?php

namespace App\Actions\Procurement;

use App\Actions\Concerns\MatchesActorTenant;
use App\Actions\Procurement\Concerns\PreparesPurchaseOrderDraftLines;
use App\Enums\PurchaseRequestStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseOrderLinePriceResolver;
use App\Services\Procurement\PurchaseOrderTotals;
use App\Support\ExchangeRateSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T02: edit a DRAFT purchase order (never one submitted, ordered or cancelled).
 *
 * The payload replaces the header (supplier, expected date, notes, freight) and the stock / new-product lines: a line with
 * an `id` is updated, a line without is added, an existing stock / new-product line left out is removed. Sales-order lines
 * (a sales-driven order sent back to draft by a rejection) are kept as they are: they change only through their
 * requirement and the price action, and their presence pins the supplier. Lock order: purchase order → its lines →
 * supplier. `expected_updated_at` refuses an edit based on a stale page.
 */
class UpdatePurchaseOrderDraftAction
{
    use MatchesActorTenant;
    use PreparesPurchaseOrderDraftLines;

    public function __construct(
        private readonly PurchaseOrderLinePriceResolver $prices,
        private readonly PurchaseOrderTotals $totals,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{supplier_id: int, expected_delivery_date?: ?string, notes?: ?string, freight_ht?: string|int|float|null, exchange_rate?: ?string, exchange_rate_date?: ?string, lines: list<array<string, mixed>>, expected_updated_at?: ?string}  $data
     */
    public function execute(User $actor, PurchaseOrder $purchaseOrder, array $data): PurchaseOrder
    {
        $organization = $purchaseOrder->organization()->firstOrFail();
        $this->authorizeIndependentPurchasing($actor, $organization);

        return DB::transaction(function () use ($actor, $organization, $purchaseOrder, $data) {
            // PUR-03 T05: purchase requests sit before purchase orders in the canonical lock order; lock the requests whose
            // lines point at this order first, so a removed converted line can be handed back to its request.
            $requestIds = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())
                ->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->where('organization_id', $organization->getKey())
                    ->where('purchase_order_id', $purchaseOrder->getKey())->select('id'))
                ->distinct()->pluck('purchase_request_id')->sort()->values()->all();
            if ($requestIds !== []) {
                PurchaseRequest::query()->where('organization_id', $organization->getKey())->whereKey($requestIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $organization->getKey())->whereKey($purchaseOrder->getKey())
                ->with('store')->lockForUpdate()->firstOrFail();
            abort_unless($this->actorTenantMatches($actor, $organization, $purchaseOrder->store)
                && $actor->storeMemberships()->where('store_id', $purchaseOrder->store_id)->exists(), 403);
            if (! $purchaseOrder->status->isEditable()) {
                throw ValidationException::withMessages(['status' => 'Seule une commande fournisseur en brouillon peut être modifiée.']);
            }
            if (($data['expected_updated_at'] ?? null) && $purchaseOrder->updated_at?->toIso8601String() !== $data['expected_updated_at']) {
                throw ValidationException::withMessages(['status' => 'Cette commande fournisseur a été modifiée entre-temps : rechargez la page.']);
            }
            $existing = PurchaseOrderLine::query()->where('organization_id', $organization->getKey())->where('purchase_order_id', $purchaseOrder->getKey())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $salesLines = $existing->filter(fn (PurchaseOrderLine $line) => $line->isForSalesOrder());

            $supplierId = (int) ($data['supplier_id'] ?? $purchaseOrder->supplier_id);
            if ($salesLines->isNotEmpty() && $supplierId !== (int) $purchaseOrder->supplier_id) {
                throw ValidationException::withMessages(['supplier_id' => 'Le fournisseur d’une commande liée à des commandes client ne peut pas changer ici : changez le fournisseur du besoin.']);
            }
            $supplier = Supplier::query()->where('organization_id', $organization->getKey())->whereKey($supplierId)->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active) {
                throw ValidationException::withMessages(['supplier_id' => 'Fournisseur introuvable ou inactif.']);
            }
            $currency = $supplierId === (int) $purchaseOrder->supplier_id ? (string) $purchaseOrder->currency_code : $this->purchaseCurrency($supplier);

            $exchange = ExchangeRateSnapshot::from($organization, $currency, $data['exchange_rate'] ?? null, $data['exchange_rate_date'] ?? null);

            $payload = $data['lines'] ?? [];
            foreach ($payload as $index => $line) {
                $id = isset($line['id']) ? (int) $line['id'] : null;
                if ($id !== null && (! $existing->has($id) || $salesLines->has($id))) {
                    throw ValidationException::withMessages(["lines.{$index}.id" => 'Cette ligne n’appartient pas à la commande ou ne se modifie pas ici.']);
                }
            }
            $prepared = $payload === [] && $salesLines->isNotEmpty() ? [] : $this->prepareDraftLines($organization, $supplier, $currency, $payload, $this->prices);

            $before = $this->snapshot($purchaseOrder, $existing);
            $kept = [];
            $position = (int) $salesLines->max('position');
            foreach ($prepared as $line) {
                $poLine = $line['id'] !== null ? $existing->get($line['id']) : new PurchaseOrderLine;
                if (! $poLine->exists) {
                    $poLine->organization_id = $organization->getKey();
                    $poLine->purchase_order_id = $purchaseOrder->getKey();
                }
                $poLine->demand_type = $line['demand_type'];
                $poLine->product_variant_id = $line['variant']->getKey();
                $poLine->supplier_sku = $line['supplier_sku'];
                $poLine->position = ++$position;
                $poLine->quantity = $line['quantity'];
                if ($poLine->exists && $line['price_cleared']) {
                    $poLine->unit_price = null;
                    $poLine->price_source = null;
                } elseif ($poLine->unit_price === null || $line['price_source'] === PurchaseOrderLinePriceResolver::SOURCE_MANUAL || $poLine->isDirty(['product_variant_id', 'quantity'])) {
                    $poLine->unit_price = $line['unit_price'];
                    $poLine->price_source = $line['price_source'];
                }
                // PUR-04 (R-24): a line priced from a supplier quotation keeps that source while its price is unchanged;
                // another article breaks the link.
                if ($poLine->supplier_quotation_line_id !== null) {
                    if ($poLine->isDirty('product_variant_id')) {
                        $poLine->supplier_quotation_line_id = null;
                    } elseif (! $poLine->isDirty('unit_price') && $poLine->unit_price !== null) {
                        $poLine->price_source = PurchaseOrderLinePriceResolver::SOURCE_QUOTATION;
                    }
                }
                $poLine->discount_rate = $line['discount_rate'];
                $poLine->tax_rate = $line['tax_rate'];
                if ($poLine->isDirty('unit_price')) {
                    $poLine->price_updated_at = now();
                    $poLine->price_updated_by_user_id = $actor->getKey();
                }
                $poLine->save();
                $kept[] = (int) $poLine->getKey();
            }
            $removed = $existing->reject(fn (PurchaseOrderLine $line) => $line->isForSalesOrder() || in_array((int) $line->getKey(), $kept, true));
            if ($removed->isNotEmpty()) {
                // A removed line that came from a purchase request goes back to that request (open again).
                $unlinked = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())
                    ->whereIn('purchase_order_line_id', $removed->modelKeys())->lockForUpdate()->get();
                foreach ($unlinked as $requestLine) {
                    $requestLine->purchase_order_line_id = null;
                    $requestLine->save();
                }
                if ($unlinked->isNotEmpty()) {
                    PurchaseRequest::query()->where('organization_id', $organization->getKey())->whereKey($unlinked->pluck('purchase_request_id')->unique()->all())
                        ->where('status', PurchaseRequestStatus::Converted->value)->update(['status' => PurchaseRequestStatus::Open->value, 'updated_at' => now()]);
                }
                PurchaseOrderLine::query()->where('organization_id', $organization->getKey())->whereKey($removed->modelKeys())->delete();
            }

            $purchaseOrder->supplier_id = $supplier->getKey();
            $purchaseOrder->currency_code = $currency;
            $purchaseOrder->exchange_rate = $exchange['exchange_rate'];
            $purchaseOrder->exchange_rate_date = $exchange['exchange_rate_date'];
            $purchaseOrder->expected_delivery_date = ($data['expected_delivery_date'] ?? null) ?: null;
            $purchaseOrder->notes = ($data['notes'] ?? null) ?: null;
            $purchaseOrder->freight_ht = $this->freight($data['freight_ht'] ?? null);
            $purchaseOrder->save();

            $lines = PurchaseOrderLine::query()->where('organization_id', $organization->getKey())->where('purchase_order_id', $purchaseOrder->getKey())->orderBy('position')->get();
            $this->totals->apply($purchaseOrder, $lines);
            $after = $this->snapshot($purchaseOrder->refresh(), $lines->keyBy('id'));
            if ($before !== $after) {
                $this->audit->record('purchase_order.updated', $actor, $organization, $purchaseOrder->store, $purchaseOrder, oldValues: $before, newValues: $after);
            }

            return $purchaseOrder->load('lines');
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(PurchaseOrder $purchaseOrder, $lines): array
    {
        return [
            'supplier_id' => (int) $purchaseOrder->supplier_id, 'currency_code' => (string) $purchaseOrder->currency_code,
            'exchange_rate' => $purchaseOrder->exchange_rate === null ? null : (string) $purchaseOrder->exchange_rate,
            'exchange_rate_date' => $purchaseOrder->exchange_rate_date?->toDateString(),
            'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString(), 'notes' => $purchaseOrder->notes,
            'freight_ht' => (string) $purchaseOrder->freight_ht, 'total_ttc' => $purchaseOrder->total_ttc === null ? null : (string) $purchaseOrder->total_ttc,
            'lines' => $lines->sortBy('id')->map(fn (PurchaseOrderLine $l) => [
                'id' => (int) $l->getKey(), 'demand_type' => ($l->demand_type?->value) ?? 'sales_order', 'product_variant_id' => (int) $l->product_variant_id,
                'quantity' => (string) $l->quantity, 'unit_price' => $l->unit_price === null ? null : (string) $l->unit_price,
                'discount_rate' => (string) $l->discount_rate, 'tax_rate' => $l->tax_rate === null ? null : (string) $l->tax_rate,
            ])->values()->all(),
        ];
    }
}
