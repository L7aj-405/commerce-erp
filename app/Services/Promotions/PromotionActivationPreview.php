<?php

namespace App\Services\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Services\PriceCalculator;
use App\Services\ProductPriceResolver;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Server-generated "what would activating this campaign do?", shown before activation.
 *
 * It evaluates the SAME engine the POS uses: once with the currently live campaigns ("current"), once
 * with this campaign added as the newest one ("resulting"). Store/channel restrictions are ignored on
 * purpose (the preview answers "which products", not "in which till"); conflict protection is
 * evaluated for the POS channel.
 */
class PromotionActivationPreview
{
    private const CHANNEL = 'pos';

    public function __construct(
        private readonly PromotionPricingEngine $engine,
        private readonly PromotionEligibilityQuery $eligibility,
        private readonly ProductPriceResolver $resolver,
        private readonly PriceCalculator $prices,
    ) {}

    /** @return array<string, mixed> */
    public function summary(Promotion $promotion): array
    {
        $orgId = (int) $promotion->organization_id;
        $candidate = $this->candidate($promotion);
        $live = $this->liveWithoutSelf($promotion);

        $targeted = $this->targeted($orgId, $candidate)->count();
        $eligible = $this->eligible($orgId, $candidate, $live)->count();
        $importedConflicts = $this->eligibility->whereImportedPromotion($this->targeted($orgId, $candidate))->count();

        return [
            'targeted' => $targeted,
            'eligible' => $eligible,
            'excluded' => $targeted - $eligible,
            'imported_conflicts' => $importedConflicts,
            'campaign_conflicts' => $live->filter(fn (Promotion $other) => $this->overlaps($orgId, $candidate, $other))->map(fn (Promotion $other) => [
                'id' => (int) $other->getKey(), 'name' => $other->name,
            ])->values()->all(),
            'conflict_mode' => $promotion->conflict_mode->value,
            'lifecycle_after' => $this->lifecycleAfter($promotion),
        ];
    }

    /**
     * One page of affected products with the three prices.
     *
     * @param  'all'|'eligible'|'excluded'  $scope
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function rows(Promotion $promotion, string $scope, ?string $search, int $page, int $perPage = 25): array
    {
        $orgId = (int) $promotion->organization_id;
        $candidate = $this->candidate($promotion);
        $live = $this->liveWithoutSelf($promotion);

        $query = $this->targeted($orgId, $candidate);
        if ($scope === 'eligible') {
            $query = $this->eligible($orgId, $candidate, $live);
        } elseif ($scope === 'excluded') {
            $query->whereNotIn('product_variants.id', $this->eligible($orgId, $candidate, $live)->select('product_variants.id'));
        }
        if ($search !== null && trim($search) !== '') {
            $like = '%'.trim($search).'%';
            $query->where(fn (Builder $q) => $q->where('product_variants.sku', 'like', $like)
                ->orWhere('product_variants.reference', 'like', $like)
                ->orWhereIn('product_variants.product_id', Product::query()->where('organization_id', $orgId)->where('name', 'like', $like)->select('id')));
        }

        $paginator = $query->with(['product:id,name,brand_id,default_category_id', 'taxRate:id,name,rate'])
            ->orderBy('product_variants.id')->paginate($perPage, ['product_variants.*'], 'page', $page);

        $withCandidate = $live->concat([$this->activeClone($candidate)])->values();
        $now = CarbonImmutable::now();
        $rows = $paginator->getCollection()->map(fn (ProductVariant $variant) => $this->row($variant, $live, $withCandidate, $candidate, $now))->values()->all();

        return ['data' => $rows, 'total' => $paginator->total(), 'page' => $paginator->currentPage(), 'per_page' => $perPage];
    }

    /** @return array<string, mixed> */
    private function row(ProductVariant $variant, $live, $withCandidate, Promotion $candidate, CarbonImmutable $now): array
    {
        $resolved = $this->resolver->resolve($variant, null);
        $base = [
            'variant_id' => (int) $variant->getKey(),
            'sku' => $variant->sku,
            'name' => trim($variant->product?->name.' '.($variant->label ?? '')),
        ];
        if ($resolved['unit_price_ht'] === null) {
            return $base + ['status' => 'excluded', 'reason' => 'price_unresolved', 'original_price' => null, 'current_price' => null, 'resulting_price' => null, 'discount_percent' => null];
        }

        $rate = (string) $resolved['tax_rate_value'];
        $ht = (string) $resolved['unit_price_ht'];
        $before = $this->engine->price($variant, null, self::CHANNEL, '1', $ht, $rate, $resolved, $now, $live);
        if ($candidate->type === PromotionType::BuyXGetY || $candidate->type->isCart()) {
            // Buy X get Y and basket campaigns leave every product price untouched: the preview shows whether the
            // product takes part (a product already promoted is excluded by default) and the rule itself.
            $imported = $this->resolver->importedPromotion($variant, $resolved);
            $reason = null;
            if ($candidate->conflict_mode === PromotionConflictMode::ExcludeExisting) {
                $reason = $imported !== null ? 'imported_promotion' : ($before->hasDiscount() ? 'existing_campaign' : null);
            }
            $catalogue = (string) ($resolved['unit_price_ttc'] ?? $this->prices->inclusive($ht, $rate));
            $current = $this->prices->inclusive($before->netUnitExclTax, $rate);
            $rule = $candidate->type === PromotionType::BuyXGetY ? app(PromotionBonusService::class)->rule($candidate) : null;

            return $base + [
                'status' => $reason === null ? 'eligible' : 'excluded',
                'reason' => $reason,
                'original_price' => $imported['regular_price_incl_tax'] ?? $catalogue,
                'current_price' => $current,
                'resulting_price' => $current,
                'discount_percent' => '0.0000',
            ] + ($rule !== null ? ['bonus' => ['buy' => $rule['buy'], 'get' => $rule['get']]] : [
                'cart' => ['type' => $candidate->type->value, 'value' => Decimal::normalize((string) $candidate->value), 'min_purchase' => Decimal::normalize((string) ($candidate->conditions['min_purchase'] ?? '0'))],
            ]);
        }
        $after = $this->engine->price($variant, null, self::CHANNEL, '1', $ht, $rate, $resolved, $now, $withCandidate);

        $imported = $this->resolver->importedPromotion($variant, $resolved);
        $catalogue = (string) ($resolved['unit_price_ttc'] ?? $this->prices->inclusive($ht, $rate));
        $original = $imported['regular_price_incl_tax'] ?? $catalogue;
        $current = $this->prices->inclusive($before->netUnitExclTax, $rate);
        $resulting = $this->prices->inclusive($after->netUnitExclTax, $rate);

        $applies = collect($after->applied)->contains(fn (array $a) => (int) $a['promotion_id'] === (int) $candidate->getKey());
        $reason = null;
        if (! $applies) {
            $entry = collect($after->excluded)->firstWhere('promotion_id', (int) $candidate->getKey());
            $reason = $entry['reason'] ?? 'no_discount';
        }
        $percent = Decimal::compare($original, '0.0000') > 0
            ? Decimal::divide(Decimal::multiply(Decimal::subtract($original, $resulting), '100.0000'), $original, 4)
            : '0.0000';

        return $base + [
            'status' => $applies ? 'eligible' : 'excluded',
            'reason' => $reason,
            'original_price' => $original,
            'current_price' => $current,
            'resulting_price' => $resulting,
            'discount_percent' => $percent,
        ];
    }

    /** The campaign as the preview evaluates it: store/channel restrictions lifted. */
    private function candidate(Promotion $promotion): Promotion
    {
        $candidate = $promotion->replicate();
        $candidate->id = $promotion->getKey();
        $candidate->exists = true;
        $candidate->channels = null;
        $candidate->setRelation('targets', $promotion->targets()->get()
            ->reject(fn ($t) => $t->target_type === PromotionTargetType::Store)->values());

        return $candidate;
    }

    private function activeClone(Promotion $candidate): Promotion
    {
        $clone = clone $candidate;
        $clone->status = PromotionStatus::Active;
        $clone->starts_at = null;
        $clone->ends_at = null;
        $clone->activated_at = CarbonImmutable::now();

        return $clone;
    }

    /** @return Collection<int, Promotion> */
    private function liveWithoutSelf(Promotion $promotion)
    {
        return $this->engine->livePromotions((int) $promotion->organization_id)
            ->reject(fn (Promotion $p) => (int) $p->getKey() === (int) $promotion->getKey())->values();
    }

    private function targeted(int $orgId, Promotion $candidate): Builder
    {
        return $this->eligibility->constrainTargeting($this->base($orgId), $candidate);
    }

    private function eligible(int $orgId, Promotion $candidate, $live): Builder
    {
        // Evaluated as the newest campaign: every live one is older. Only campaigns that change a line price can
        // take a product away from a price campaign: Buy X get Y and basket campaigns leave the price untouched.
        $live = $live->filter(fn (Promotion $p) => $p->type->changesLinePrice())->values();
        $asNewest = $this->activeClone($candidate);

        return $this->eligibility->constrainEffective($this->base($orgId), $asNewest, $live, null, self::CHANNEL, $this->engine);
    }

    private function base(int $orgId): Builder
    {
        return ProductVariant::query()
            ->where('product_variants.organization_id', $orgId)
            ->where('product_variants.status', 'active')
            ->whereIn('product_variants.product_id', Product::query()->where('organization_id', $orgId)->where('status', 'active')->select('id'));
    }

    private function overlaps(int $orgId, Promotion $candidate, Promotion $other): bool
    {
        $other->loadMissing('targets');

        return $this->eligibility->constrainTargeting($this->targeted($orgId, $candidate), $other)->exists();
    }

    private function lifecycleAfter(Promotion $promotion): string
    {
        $clone = $this->activeClone($promotion);
        $clone->starts_at = $promotion->starts_at;
        $clone->ends_at = $promotion->ends_at;

        return $clone->lifecycle(CarbonImmutable::now());
    }
}
