<?php

namespace App\Services\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Models\Category;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Services\PriceCalculator;
use App\Services\ProductPriceResolver;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Centralised, server-side promotion pricing.
 *
 * It does NOT compute tax, totals or rounding rules of its own. It composes with the existing
 * pricing stack:
 *   - ProductPriceResolver supplies the resolved HT/TTC price and detects an imported promotion;
 *   - PriceCalculator converts TTC-entered campaign values to HT;
 *   - the returned discount is handed to SalesLineCalculator, which owns tax and totals.
 *
 * Catalogue prices are never written. The result is evaluated at line-pricing time and the caller
 * snapshots it on the document line, so issued documents are never recalculated.
 *
 * Campaigns are evaluated oldest-activation first: that ordering is what makes "exclude products
 * already on promotion" protect the campaign that was live before.
 */
class PromotionPricingEngine
{
    /** @var array<int, array<int, int|null>> organisation id => [category id => parent id] */
    private array $categoryParents = [];

    public function __construct(
        private readonly ProductPriceResolver $resolver,
        private readonly PriceCalculator $prices,
    ) {}

    /** @return Collection<int, Promotion> live campaigns of ONE organisation, targets loaded. */
    public function livePromotions(int $organizationId, ?CarbonInterface $now = null): Collection
    {
        return Promotion::query()
            ->where('organization_id', $organizationId)
            ->live($now ?? CarbonImmutable::now())
            ->with('targets')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $resolved  ProductPriceResolver::resolve() result for the variant
     * @param  Collection<int, Promotion>|null  $promotions  pre-loaded live campaigns (batch callers)
     */
    public function price(
        ProductVariant $variant,
        ?int $storeId,
        string $channel,
        string $quantity,
        string $unitExclTax,
        string $taxRate,
        array $resolved,
        ?CarbonInterface $now = null,
        ?Collection $promotions = null,
    ): PromotionOutcome {
        $now = ($now ?? CarbonImmutable::now());
        $evaluatedAt = $now->toIso8601String();
        $unit = Decimal::normalize($unitExclTax);
        $qty = Decimal::positive($quantity, 'quantity');

        $promotions ??= $this->livePromotions((int) $variant->organization_id, $now);
        $candidates = $promotions
            // Buy X get Y never changes the price of the paid line: it grants bonus lines (PromotionBonusService).
            ->filter(fn (Promotion $p) => $p->type->changesLinePrice() && $p->isLive($now) && $this->eligible($p, $variant, $storeId, $channel))
            ->sortBy([['activated_at', 'asc'], ['id', 'asc']])
            ->values();

        if ($candidates->isEmpty() || Decimal::compare($unit, '0.0000') <= 0) {
            return PromotionOutcome::none($unit, $evaluatedAt);
        }

        $imported = $this->resolver->importedPromotion($variant, $resolved);
        $selling = $resolved['unit_price_ttc'] ?? null;
        // The imported promotion's original price on the same footing as $unit (HT).
        $regularUnit = $imported && $selling !== null && Decimal::compare($selling, '0.0000') > 0
            ? Decimal::divide(Decimal::multiply($unit, $imported['regular_price_incl_tax']), $selling, 4)
            : null;

        $baseUnit = $unit;
        $currentTotal = Decimal::multiply($qty, $baseUnit);
        $applied = [];
        $excluded = [];
        $replacedImported = false;
        $hasImported = $imported !== null;

        foreach ($candidates as $campaign) {
            $mode = $campaign->conflict_mode;

            if ($mode === PromotionConflictMode::ExcludeExisting) {
                if ($hasImported || $applied !== []) {
                    $excluded[] = $this->excludedEntry($campaign, $hasImported ? 'imported_promotion' : 'existing_campaign');

                    continue;
                }
                [$discount, $tier] = $this->discountFor($campaign, $baseUnit, $qty, $taxRate);
            } elseif ($mode === PromotionConflictMode::Cumulative) {
                $currentUnit = Decimal::divide($currentTotal, $qty, 4);
                [$discount, $tier] = $this->discountFor($campaign, $currentUnit, $qty, $taxRate);
            } else { // BestOffer: compare against the original price, replace only if strictly cheaper
                $reference = $hasImported && $regularUnit !== null && ! $replacedImported ? $regularUnit : $baseUnit;
                [$discount, $tier] = $this->discountFor($campaign, $reference, $qty, $taxRate);
                if (Decimal::compare($discount, '0.0000') <= 0) {
                    continue;
                }
                $candidateTotal = Decimal::subtract(Decimal::multiply($qty, $reference), $discount);
                if (Decimal::compare($candidateTotal, $currentTotal) >= 0) {
                    $excluded[] = $this->excludedEntry($campaign, 'better_offer_exists');

                    continue;
                }
                // Replace whatever was applied before: the customer gets the single best price.
                if ($hasImported && $reference === $regularUnit) {
                    $replacedImported = true;
                }
                $applied = [];
                $baseUnit = $reference;
                $currentTotal = $candidateTotal;
                $applied[] = $this->appliedEntry($campaign, $discount, $tier, $reference);

                continue;
            }

            if (Decimal::compare($discount, '0.0000') <= 0) {
                continue;
            }

            $applied[] = $this->appliedEntry($campaign, $discount, $tier, $mode === PromotionConflictMode::Cumulative ? Decimal::divide($currentTotal, $qty, 4) : $baseUnit);
            $currentTotal = Decimal::subtract($currentTotal, $discount);
        }

        if ($applied === []) {
            return new PromotionOutcome($unit, '0.0000', $unit, [], $excluded, false, $evaluatedAt);
        }

        $totalDiscount = Decimal::subtract(Decimal::multiply($qty, $baseUnit), $currentTotal);

        return new PromotionOutcome(
            $baseUnit,
            $totalDiscount,
            Decimal::divide($currentTotal, $qty, 4),
            $applied,
            $excluded,
            $replacedImported,
            $evaluatedAt,
        );
    }

    /**
     * Do the campaign's channel and store restrictions admit this request? These depend on the
     * request (where the sale happens), not on the product, so they are checked once per request
     * by the catalogue/filter code and per line by pricing — through this single definition.
     */
    public function appliesInContext(Promotion $promotion, ?int $storeId, ?string $channel): bool
    {
        $channels = $promotion->channels;
        if (is_array($channels) && $channels !== [] && ($channel === null || ! in_array($channel, $channels, true))) {
            return false;
        }

        $targets = $promotion->relationLoaded('targets') ? $promotion->targets : $promotion->targets()->get();
        $storeIds = fn (bool $exclusion) => $targets
            ->filter(fn ($t) => $t->target_type === PromotionTargetType::Store && (bool) $t->is_exclusion === $exclusion)
            ->pluck('target_id')->map(fn ($id) => (int) $id)->all();

        $storeIn = $storeIds(false);
        if ($storeIn !== [] && ($storeId === null || ! in_array($storeId, $storeIn, true))) {
            return false;
        }

        return $storeId === null || ! in_array($storeId, $storeIds(true), true);
    }

    /**
     * Is this variant inside the campaign's targeting? Used by pricing, the POS filters and the
     * admin activation preview, so all three always agree. Never crosses organisations.
     */
    public function eligible(Promotion $promotion, ProductVariant $variant, ?int $storeId, ?string $channel): bool
    {
        if ((int) $promotion->organization_id !== (int) $variant->organization_id
            || ! $this->appliesInContext($promotion, $storeId, $channel)) {
            return false;
        }

        $targets = $promotion->relationLoaded('targets') ? $promotion->targets : $promotion->targets()->get();
        $product = $variant->relationLoaded('product') ? $variant->product : $variant->product()->first();
        $categoryChain = $this->categoryChain((int) $variant->organization_id, $product?->default_category_id ? (int) $product->default_category_id : null);
        $matches = fn (bool $exclusion) => $this->matchesAny(
            [
                PromotionTargetType::Variant->value => [(int) $variant->getKey()],
                PromotionTargetType::Product->value => [(int) $variant->product_id],
                PromotionTargetType::Brand->value => $product?->brand_id ? [(int) $product->brand_id] : [],
                PromotionTargetType::Category->value => $categoryChain,
            ],
            $targets,
            $exclusion,
        );

        if ($matches(true)) {
            return false;
        }

        return $promotion->applies_to_all || $matches(false);
    }

    /**
     * @param  array<string, list<int>>  $subject
     * @param  Collection<int, PromotionTarget>  $targets
     */
    private function matchesAny(array $subject, Collection $targets, bool $exclusion): bool
    {
        foreach ($targets as $target) {
            if ((bool) $target->is_exclusion !== $exclusion) {
                continue;
            }
            $type = $target->target_type->value;
            if (isset($subject[$type]) && in_array((int) $target->target_id, $subject[$type], true)) {
                return true;
            }
        }

        return false;
    }

    /** The category plus all its ancestors, so targeting a parent category covers its sub-categories. */
    private function categoryChain(int $organizationId, ?int $categoryId): array
    {
        if ($categoryId === null) {
            return [];
        }
        $this->categoryParents[$organizationId] ??= Category::query()
            ->where('organization_id', $organizationId)->pluck('parent_id', 'id')
            ->map(fn ($parent) => $parent === null ? null : (int) $parent)->all();

        $chain = [];
        $cursor = $categoryId;
        while ($cursor !== null && ! in_array($cursor, $chain, true)) {
            $chain[] = $cursor;
            $cursor = $this->categoryParents[$organizationId][$cursor] ?? null;
        }

        return $chain;
    }

    /**
     * Discount (HT, whole line) this campaign gives on `$unit` for `$qty`; 0 when it does not apply
     * (tier not reached, fixed price not below the current price...). Never exceeds the line subtotal.
     *
     * @return array{0: string, 1: array<string, mixed>|null} [discount, tier used]
     */
    private function discountFor(Promotion $promotion, string $unit, string $qty, string $taxRate): array
    {
        $type = $promotion->type;
        $value = $promotion->value !== null ? Decimal::normalize((string) $promotion->value) : '0.0000';
        $tier = null;

        if ($type === PromotionType::QuantityTier) {
            $tier = $this->tierFor($promotion, $qty);
            if ($tier === null) {
                return ['0.0000', null];
            }
            $type = PromotionType::from($tier['type']);
            $value = Decimal::normalize((string) $tier['value']);
        }

        $subtotal = Decimal::multiply($qty, $unit);
        $discount = match ($type) {
            PromotionType::Percentage => $this->percentageDiscount($subtotal, Decimal::compare($value, '100.0000') > 0 ? '100.0000' : $value, $taxRate),
            PromotionType::FixedAmount => Decimal::multiply($qty, $this->toExclTax($value, $promotion->amount_basis, $taxRate)),
            PromotionType::FixedPrice => $this->fixedPriceDiscount($value, $promotion->amount_basis, $taxRate, $unit, $qty),
            default => '0.0000',
        };

        if (Decimal::compare($discount, $subtotal) > 0) {
            $discount = $subtotal;
        }
        if (Decimal::compare($discount, '0.0000') < 0) {
            $discount = '0.0000';
        }

        return [$discount, $tier];
    }

    /**
     * A percentage off is taken on the price the customer SEES (TTC) and carried back to HT, so "1 000 DH, 5 % off"
     * is exactly 950.00 TTC: taking 5 % of the rounded HT (833.3333) would leave the customer 0.0001 short.
     * Identical to a plain HT percentage whenever the HT price is exact or the rate is zero.
     */
    private function percentageDiscount(string $subtotal, string $percent, string $taxRate): string
    {
        if (Decimal::compare($taxRate, '0.0000') <= 0) {
            return Decimal::percentage($subtotal, $percent);
        }
        $gross = Decimal::add($subtotal, Decimal::percentage($subtotal, $taxRate));
        $netGross = Decimal::subtract($gross, Decimal::percentage($gross, $percent));

        return Decimal::subtract($subtotal, $this->prices->exclusive($netGross, $taxRate));
    }

    private function fixedPriceDiscount(string $value, string $basis, string $taxRate, string $unit, string $qty): string
    {
        $net = $this->toExclTax($value, $basis, $taxRate);

        // A "promotional price" that is not below the current price is not a promotion.
        return Decimal::compare($net, $unit) >= 0
            ? '0.0000'
            : Decimal::multiply($qty, Decimal::subtract($unit, $net));
    }

    private function toExclTax(string $value, string $basis, string $taxRate): string
    {
        return $basis === 'ht' ? Decimal::normalize($value) : $this->prices->exclusive($value, $taxRate);
    }

    /** @return array{min_quantity: int, type: string, value: string}|null the highest tier reached */
    private function tierFor(Promotion $promotion, string $qty): ?array
    {
        $best = null;
        foreach (($promotion->conditions['tiers'] ?? []) as $tier) {
            if (! isset($tier['min_quantity'], $tier['type'], $tier['value'])
                || PromotionType::tryFrom((string) $tier['type']) === null
                || $tier['type'] === PromotionType::QuantityTier->value) {
                continue;
            }
            if (Decimal::compare($qty, (string) $tier['min_quantity']) >= 0
                && ($best === null || (int) $tier['min_quantity'] > (int) $best['min_quantity'])) {
                $best = ['min_quantity' => (int) $tier['min_quantity'], 'type' => (string) $tier['type'], 'value' => Decimal::normalize((string) $tier['value'])];
            }
        }

        return $best;
    }

    /** @return array<string, mixed> */
    private function appliedEntry(Promotion $promotion, string $discount, ?array $tier, string $unit): array
    {
        return [
            'promotion_id' => (int) $promotion->getKey(),
            'name' => $promotion->name,
            'public_title' => $promotion->appearance['public_title'] ?? null,
            'type' => $promotion->type->value,
            'conflict_mode' => $promotion->conflict_mode->value,
            'value' => $promotion->value !== null ? Decimal::normalize((string) $promotion->value) : null,
            'amount_basis' => $promotion->amount_basis,
            'tier' => $tier,
            'unit_excl_tax_before' => $unit,
            'discount_amount' => $discount,
            'rules_updated_at' => $promotion->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function excludedEntry(Promotion $promotion, string $reason): array
    {
        return ['promotion_id' => (int) $promotion->getKey(), 'name' => $promotion->name, 'reason' => $reason];
    }
}
