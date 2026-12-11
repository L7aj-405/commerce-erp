<?php

namespace App\Services\Promotions;

use App\Enums\CatalogStatus;
use App\Enums\PromotionConflictMode;
use App\Enums\PromotionType;
use App\Enums\SalesOrderDiscountType;
use App\Enums\SalesOrderLineType;
use App\Enums\WarehouseStatus;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderInventoryAllocation;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\PosStockAllocator;
use App\Services\ProductPriceResolver;
use App\Services\SalesLineCalculator;
use App\Services\SalesOrderTotalsCalculator;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Buy X get Y: derives, from the PAID lines of a draft, the bonus ("Offert") lines it is owed, and
 * reconciles the draft to that plan.
 *
 * A bonus line is a real catalogue line of the order: its own stock allocation (so stock, reservation
 * and the later inventory movement are exact), its own invoice line, priced at zero through a 100%
 * promotion discount so revenue and VAT are zero while the cost of the goods is still recorded.
 *
 * The plan is a pure function of the paid lines, the live campaigns and the stock, so syncing is
 * idempotent: it creates what is missing, resizes what changed and removes what no longer qualifies
 * (quantity lowered, campaign expired or paused, article gone). Bonus lines can never be edited,
 * priced or deleted by hand. The sync runs under the order's row lock and a unique key forbids a
 * second bonus for the same paid line and campaign.
 */
class PromotionBonusService
{
    public function __construct(
        private readonly PromotionPricingEngine $engine,
        private readonly ProductPriceResolver $resolver,
        private readonly PosStockAllocator $stock,
        private readonly SalesLineCalculator $calculator,
        private readonly SalesOrderTotalsCalculator $totals,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Reconciles the draft with its bonus plan.
     *
     * @param  list<array{promotion_id: int, source_line_id: int}>  $accept  offers the seller confirmed
     * @return array{changes: list<array<string, mixed>>, offers: list<array<string, mixed>>}
     */
    public function sync(User $actor, SalesOrder $order, array $accept = []): array
    {
        return DB::transaction(function () use ($actor, $order, $accept) {
            $order = SalesOrder::query()->where('organization_id', $order->organization_id)->whereKey($order->getKey())->lockForUpdate()->with('store')->firstOrFail();
            if (! $order->isCommerciallyEditable()) {
                return ['changes' => [], 'offers' => []];
            }

            $lines = $order->lines()->with('productVariant')->get();
            /** @var Collection<string, SalesOrderLine> $existing */
            $existing = $lines->where('is_bonus', true)->keyBy(fn (SalesOrderLine $l) => $l->bonus_promotion_id.':'.$l->bonus_source_line_id);
            $plan = $this->plan($order, $lines->where('is_bonus', false)->where('line_type', SalesOrderLineType::Catalog)->values());

            $changes = [];
            $offers = [];
            $planned = [];
            foreach ($plan as $grant) {
                $key = $grant['promotion']->getKey().':'.$grant['source_line']->getKey();
                $current = $existing->get($key);
                $confirmed = $current !== null || $grant['mode'] === 'auto'
                    || collect($accept)->contains(fn ($a) => (int) $a['promotion_id'] === (int) $grant['promotion']->getKey() && (int) $a['source_line_id'] === (int) $grant['source_line']->getKey());
                if (! $confirmed) {
                    $offers[] = $this->offer($grant);

                    continue;
                }
                if ($grant['granted'] === 0) {
                    continue; // out of stock for the bonus article: nothing to give, the current line (if any) goes
                }
                $planned[$key] = true;
                if ($current === null) {
                    $this->write($actor, $order, $grant, null);
                    $changes[] = $this->change('bonus_added', $grant);
                } elseif ($this->differs($current, $grant)) {
                    $this->write($actor, $order, $grant, $current);
                    $changes[] = $this->change('bonus_changed', $grant, $current);
                }
            }
            foreach ($existing as $key => $line) {
                if (! isset($planned[$key])) {
                    $this->remove($actor, $order, $line);
                    $changes[] = ['reason' => 'bonus_removed', 'line_id' => (int) $line->getKey(), 'description' => $line->product_name,
                        'promotion' => $line->promotion_name, 'quantity' => Decimal::normalize((string) $line->quantity)];
                }
            }
            if ($changes !== []) {
                $this->totals->recalculate($order);
            }

            return ['changes' => $changes, 'offers' => $offers];
        });
    }

    /**
     * Confirm-mode bonuses the seller can still accept (read-only: nothing is written).
     *
     * @return list<array<string, mixed>>
     */
    public function pendingOffers(SalesOrder $order): array
    {
        $lines = $order->lines()->with('productVariant')->get();
        $given = $lines->where('is_bonus', true)->map(fn (SalesOrderLine $l) => $l->bonus_promotion_id.':'.$l->bonus_source_line_id)->all();
        $offers = [];
        foreach ($this->plan($order->loadMissing('store'), $lines->where('is_bonus', false)->where('line_type', SalesOrderLineType::Catalog)->values()) as $grant) {
            $key = $grant['promotion']->getKey().':'.$grant['source_line']->getKey();
            if ($grant['mode'] === 'confirm' && ! in_array($key, $given, true) && $grant['granted'] > 0) {
                $offers[] = $this->offer($grant);
            }
        }

        return $offers;
    }

    /**
     * @param  Collection<int, SalesOrderLine>  $paid
     * @return list<array<string, mixed>>
     */
    public function plan(SalesOrder $order, Collection $paid): array
    {
        $channel = $order->source?->value ?? 'manual';
        $storeId = $order->store_id ? (int) $order->store_id : null;
        $live = $this->engine->livePromotions((int) $order->organization_id)
            ->filter(fn (Promotion $p) => $p->type === PromotionType::BuyXGetY && $this->engine->appliesInContext($p, $storeId, $channel))
            ->sortBy([['activated_at', 'asc'], ['id', 'asc']])->values();
        if ($live->isEmpty()) {
            return [];
        }

        $taken = [];
        $plan = [];
        foreach ($paid as $source) {
            $variant = $source->productVariant;
            if (! $variant || $source->tax_unresolved || ! $this->isCataloguePriced($order, $source, $variant)) {
                continue;
            }
            // One Buy X Get Y campaign per paid line: bonuses of different campaigns never stack.
            $campaign = $live->first(fn (Promotion $p) => $this->engine->eligible($p, $variant, $storeId, $channel));
            if (! $campaign) {
                continue;
            }
            if ($campaign->conflict_mode === PromotionConflictMode::BestOffer) {
                continue; // not a valid mode for a bonus campaign: never silently treated as cumulative
            }
            if ($campaign->conflict_mode === PromotionConflictMode::ExcludeExisting
                && ($source->promotion_id !== null || $this->resolver->importedPromotion($variant, $this->resolver->resolve($variant, $order->store)) !== null)) {
                continue;
            }
            $rule = $this->rule($campaign);
            $requested = intdiv((int) Decimal::normalize((string) $source->quantity), $rule['buy']) * $rule['get'];
            if ($requested < 1) {
                continue;
            }
            $bonusVariant = $rule['bonus_variant_id'] === null
                ? $variant
                : ProductVariant::query()->where('organization_id', $order->organization_id)->whereKey($rule['bonus_variant_id'])->with(['product.defaultUnit', 'taxRate'])->first();
            if (! $bonusVariant || $bonusVariant->status !== CatalogStatus::Active || $bonusVariant->product?->status !== CatalogStatus::Active) {
                continue;
            }
            $price = $this->resolver->resolve($bonusVariant, $order->store);
            if ($price['config_missing'] || $price['unit_price_ht'] === null || Decimal::compare((string) $price['unit_price_ht'], '0.0000') <= 0) {
                continue;
            }

            $free = $this->stock->availableForBonus($order, $bonusVariant);
            $free = Decimal::subtract($free, $taken[$bonusVariant->getKey()] ?? '0.0000');
            $granted = min($requested, max(0, (int) floor((float) $free)));
            $taken[$bonusVariant->getKey()] = Decimal::add($taken[$bonusVariant->getKey()] ?? '0.0000', Decimal::normalize((string) $granted));

            $plan[] = [
                'promotion' => $campaign, 'source_line' => $source, 'variant' => $bonusVariant, 'price' => $price,
                'requested' => $requested, 'granted' => $granted, 'rule' => $rule, 'mode' => $rule['mode'],
            ];
        }

        return $plan;
    }

    /** @return array{buy: int, get: int, bonus_variant_id: ?int, mode: string} */
    public function rule(Promotion $promotion): array
    {
        $c = $promotion->conditions ?? [];

        return [
            'buy' => max(1, (int) ($c['buy_quantity'] ?? 1)),
            'get' => max(1, (int) ($c['get_quantity'] ?? 1)),
            'bonus_variant_id' => isset($c['bonus_variant_id']) ? (int) $c['bonus_variant_id'] : null,
            'mode' => ($c['bonus_mode'] ?? 'auto') === 'confirm' ? 'confirm' : 'auto',
        ];
    }

    /** A manual price override opts the paid line out, exactly as it does for price promotions. */
    private function isCataloguePriced(SalesOrder $order, SalesOrderLine $line, ProductVariant $variant): bool
    {
        $price = $this->resolver->resolve($variant, $order->store);

        return $price['unit_price_ht'] !== null
            && ($line->promotion_id !== null || Decimal::compare((string) $line->unit_price_excl_tax, (string) $price['unit_price_ht']) === 0);
    }

    /** @param array<string, mixed> $grant */
    private function differs(SalesOrderLine $line, array $grant): bool
    {
        return (int) $line->product_variant_id !== (int) $grant['variant']->getKey()
            || Decimal::compare(Decimal::normalize((string) $line->quantity), Decimal::normalize((string) $grant['granted'])) !== 0;
    }

    /** @param array<string, mixed> $grant */
    private function write(User $actor, SalesOrder $order, array $grant, ?SalesOrderLine $line): void
    {
        /** @var ProductVariant $variant */
        $variant = $grant['variant'];
        $price = $grant['price'];
        $promotion = $grant['promotion'];
        $unit = Decimal::normalize((string) $price['unit_price_ht']);
        $quantity = Decimal::normalize((string) $grant['granted']);
        $value = Decimal::multiply($quantity, $unit);
        $calc = $this->calculator->calculate($quantity, $unit, Decimal::normalize((string) $price['tax_rate_value']), SalesOrderDiscountType::None, '0', true, $value);

        $line ??= new SalesOrderLine;
        $line->organization_id = $order->organization_id;
        $line->sales_order_id = $order->getKey();
        $line->line_type = SalesOrderLineType::Catalog;
        $line->position ??= ((int) $order->lines()->max('position')) + 1;
        $line->product_variant_id = $variant->getKey();
        $line->product_name = $variant->product->name;
        $line->variant_name = $variant->label;
        $line->sku = $variant->sku;
        $line->reference = $variant->reference;
        $line->unit_label = $variant->product->defaultUnit?->symbol ?? $variant->product->defaultUnit?->name;
        $line->tax_name = $price['tax_name'];
        $line->tax_unresolved = false;
        $line->discount_type = SalesOrderDiscountType::None;
        foreach ($calc as $field => $v) {
            $line->{$field} = $v;
        }
        $line->is_bonus = true;
        $line->bonus_promotion_id = $promotion->getKey();
        $line->bonus_source_line_id = $grant['source_line']->getKey();
        $line->promotion_id = $promotion->getKey();
        $line->promotion_name = mb_substr((string) $promotion->name, 0, 160);
        $line->promotion_discount_amount = $value;
        $line->promotion_snapshot = [
            'version' => 1,
            'kind' => 'bonus',
            'evaluated_at' => now()->toIso8601String(),
            'base_unit_excl_tax' => $unit,
            'discount_amount' => $value,
            'net_unit_excl_tax' => '0.0000',
            'applied' => [[
                'promotion_id' => (int) $promotion->getKey(), 'name' => $promotion->name, 'type' => PromotionType::BuyXGetY->value,
                'discount_amount' => $value, 'conflict_mode' => $promotion->conflict_mode->value,
            ]],
            'excluded' => [],
            'bonus' => [
                'source_line_id' => (int) $grant['source_line']->getKey(),
                'source_product_variant_id' => (int) $grant['source_line']->product_variant_id,
                'buy_quantity' => $grant['rule']['buy'], 'get_quantity' => $grant['rule']['get'],
                'requested' => $grant['requested'], 'granted' => $grant['granted'], 'mode' => $grant['mode'],
            ],
        ];
        $line->purchase_price_snapshot = null;
        $line->cost_total_snapshot = null;
        $line->margin_amount_snapshot = null;
        $line->margin_rate_snapshot = null;
        $line->cost_status = 'pending';
        $line->save();

        $line->allocations()->where('organization_id', $line->organization_id)->delete();
        $warehouse = $this->warehouse($order, $variant);
        if ($warehouse) {
            foreach ($this->stock->planProvisional($order, $warehouse, $variant, $calc['quantity'], $line) as $prepared) {
                $allocation = new SalesOrderInventoryAllocation;
                $allocation->organization_id = $order->organization_id;
                $allocation->sales_order_line_id = $line->getKey();
                $allocation->warehouse_id = $prepared['warehouse']->getKey();
                $allocation->quantity = $prepared['quantity'];
                $allocation->save();
            }
        }

        $this->audit->record('sales_order.bonus_granted', $actor, $order->organization, $order->store, $order, newValues: [
            'order_number' => $order->order_number, 'promotion_id' => (int) $promotion->getKey(), 'promotion' => $promotion->name,
            'product_variant_id' => (int) $variant->getKey(), 'quantity' => $quantity, 'value_excl_tax' => $value,
            'source_line_id' => (int) $grant['source_line']->getKey(), 'requested' => $grant['requested'],
        ]);
    }

    private function remove(User $actor, SalesOrder $order, SalesOrderLine $line): void
    {
        $line->allocations()->where('organization_id', $line->organization_id)->delete();
        $line->delete();
        $this->audit->record('sales_order.bonus_removed', $actor, $order->organization, $order->store, $order, newValues: [
            'order_number' => $order->order_number, 'promotion_id' => $line->bonus_promotion_id, 'product_variant_id' => $line->product_variant_id,
            'quantity' => Decimal::normalize((string) $line->quantity),
        ]);
    }

    private function warehouse(SalesOrder $order, ProductVariant $variant): ?Warehouse
    {
        if ($order->pos_warehouse_id) {
            $warehouse = Warehouse::query()->where('organization_id', $order->organization_id)->whereKey($order->pos_warehouse_id)->first();
            if ($warehouse && $warehouse->status === WarehouseStatus::Active) {
                return $warehouse;
            }
        }

        return $this->stock->preferredWarehouse($order, $variant);
    }

    /** @param array<string, mixed> $grant */
    private function change(string $reason, array $grant, ?SalesOrderLine $previous = null): array
    {
        return [
            'reason' => $reason, 'description' => $grant['variant']->product->name, 'promotion' => $grant['promotion']->name,
            'quantity' => Decimal::normalize((string) $grant['granted']),
            'previous_quantity' => $previous ? Decimal::normalize((string) $previous->quantity) : null,
            'requested' => $grant['requested'],
        ];
    }

    /** @param array<string, mixed> $grant */
    private function offer(array $grant): array
    {
        return [
            'promotion_id' => (int) $grant['promotion']->getKey(), 'promotion' => $grant['promotion']->name,
            'source_line_id' => (int) $grant['source_line']->getKey(),
            'description' => $grant['variant']->product->name, 'quantity' => $grant['granted'], 'requested' => $grant['requested'],
            'available' => $grant['granted'] > 0,
        ];
    }
}
