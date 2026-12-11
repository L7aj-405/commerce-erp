<?php

namespace App\Services\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionTargetType;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * SQL form of PromotionPricingEngine::eligible(), for PAGINATED catalogue queries (the POS
 * campaign filter, the admin activation preview) where filtering rows in PHP would leave holes
 * in the pages. It must stay in lock-step with the engine: PromotionEligibilityParityTest asserts
 * both always select the same variants.
 *
 * `$variants` is an Eloquent query on ProductVariant (table `product_variants`). Store and channel
 * restrictions are NOT here: they are properties of the request, checked once with
 * PromotionPricingEngine::appliesInContext().
 */
class PromotionEligibilityQuery
{
    /** Targeting only: the variants the campaign's include/exclude targets select. */
    public function constrainTargeting(Builder $variants, Promotion $promotion): Builder
    {
        $targets = $promotion->relationLoaded('targets') ? $promotion->targets : $promotion->targets()->get();

        $variants->where(function (Builder $q) use ($promotion, $targets) {
            if ($promotion->applies_to_all) {
                return;
            }
            $q->where(function (Builder $any) use ($promotion, $targets) {
                $this->applyTargets($any, $promotion, $targets->reject(fn (PromotionTarget $t) => $t->is_exclusion), 'or');
                // No inclusion target at all: the campaign matches nothing (mirrors eligible()).
                if ($targets->reject(fn (PromotionTarget $t) => $t->is_exclusion)->filter(fn (PromotionTarget $t) => $t->target_type !== PromotionTargetType::Store)->isEmpty()) {
                    $any->whereRaw('1 = 0');
                }
            });
        });

        $excluded = $targets->filter(fn (PromotionTarget $t) => $t->is_exclusion);
        if ($excluded->isNotEmpty()) {
            $variants->whereNot(function (Builder $q) use ($promotion, $excluded) {
                $this->applyTargets($q, $promotion, $excluded, 'or');
                if ($excluded->filter(fn (PromotionTarget $t) => $t->target_type !== PromotionTargetType::Store)->isEmpty()) {
                    $q->whereRaw('1 = 0');
                }
            });
        }

        return $variants;
    }

    /**
     * What "eligible for this campaign" means to a cashier: targeted AND not already protected by
     * an existing promotion, per the campaign's conflict mode (exclude_existing => not on an
     * imported promotion and not matched by an older live campaign).
     *
     * @param  Collection<int, Promotion>  $liveCampaigns  every live campaign of the organisation
     */
    public function constrainEffective(Builder $variants, Promotion $promotion, Collection $liveCampaigns, ?int $storeId, ?string $channel, PromotionPricingEngine $engine): Builder
    {
        $this->constrainTargeting($variants, $promotion);

        if ($promotion->conflict_mode === PromotionConflictMode::ExcludeExisting) {
            $variants->whereNot(fn (Builder $q) => $this->whereImportedPromotion($q));

            foreach ($liveCampaigns as $older) {
                if ($older->getKey() === $promotion->getKey()
                    || ! $this->isOlder($older, $promotion)
                    || ! $engine->appliesInContext($older, $storeId, $channel)) {
                    continue;
                }
                $variants->whereNot(fn (Builder $q) => $this->constrainTargeting($q, $older));
            }
        }

        return $variants;
    }

    /**
     * Variants carrying an imported (e.g. WooCommerce) promotion: a promotional price strictly below
     * the regular one that is still the effective price. Mirrors ProductPriceResolver::importedPromotion().
     */
    public function whereImportedPromotion(Builder $q): Builder
    {
        return $q->whereNotNull('product_variants.promotional_sale_price')
            ->whereNotNull('product_variants.regular_sale_price')
            ->whereColumn('product_variants.regular_sale_price', '>', 'product_variants.promotional_sale_price')
            ->where(function (Builder $effective) {
                $effective->whereColumn('product_variants.public_price_ttc', 'product_variants.promotional_sale_price')
                    ->orWhere(function (Builder $ht) {
                        $ht->whereNull('product_variants.public_price_ttc')
                            ->whereColumn('product_variants.unit_price_ht', 'product_variants.promotional_sale_price');
                    })
                    ->orWhere(function (Builder $legacy) {
                        $legacy->whereNull('product_variants.public_price_ttc')->whereNull('product_variants.unit_price_ht')
                            ->whereColumn('product_variants.default_sale_price', 'product_variants.promotional_sale_price');
                    });
            });
    }

    private function isOlder(Promotion $candidate, Promotion $than): bool
    {
        $a = $candidate->activated_at?->getTimestamp() ?? PHP_INT_MAX;
        $b = $than->activated_at?->getTimestamp() ?? PHP_INT_MAX;

        return $a < $b || ($a === $b && $candidate->getKey() < $than->getKey());
    }

    /** @param  Collection<int, PromotionTarget>  $targets */
    private function applyTargets(Builder $q, Promotion $promotion, Collection $targets, string $boolean): void
    {
        $ids = fn (PromotionTargetType $type) => $targets->filter(fn (PromotionTarget $t) => $t->target_type === $type)
            ->pluck('target_id')->map(fn ($id) => (int) $id)->all();

        if ($variantIds = $ids(PromotionTargetType::Variant)) {
            $q->orWhereIn('product_variants.id', $variantIds);
        }
        if ($productIds = $ids(PromotionTargetType::Product)) {
            $q->orWhereIn('product_variants.product_id', $productIds);
        }
        if ($brandIds = $ids(PromotionTargetType::Brand)) {
            $q->orWhereIn('product_variants.product_id', Product::query()
                ->where('organization_id', $promotion->organization_id)->whereIn('brand_id', $brandIds)->select('id'));
        }
        if ($categoryIds = $ids(PromotionTargetType::Category)) {
            $q->orWhereIn('product_variants.product_id', Product::query()
                ->where('organization_id', $promotion->organization_id)
                ->whereIn('default_category_id', $this->withDescendants((int) $promotion->organization_id, $categoryIds))->select('id'));
        }
    }

    /** @param list<int> $roots @return list<int> the categories and all their sub-categories */
    private function withDescendants(int $organizationId, array $roots): array
    {
        $parents = Category::query()->where('organization_id', $organizationId)->pluck('parent_id', 'id');
        $all = $roots;
        do {
            $added = false;
            foreach ($parents as $id => $parent) {
                if ($parent !== null && in_array((int) $parent, $all, true) && ! in_array((int) $id, $all, true)) {
                    $all[] = (int) $id;
                    $added = true;
                }
            }
        } while ($added);

        return $all;
    }
}
