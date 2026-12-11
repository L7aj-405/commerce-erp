<?php

namespace App\Services\Promotions;

use App\Enums\PromotionType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\SalesOrderLine;
use App\Services\PriceCalculator;
use App\Services\ProductPriceResolver;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Shapes the engine's results for the POS (announcement bar, filters, product cards, cart lines).
 * Presentation only: every figure comes from PromotionPricingEngine / SalesLineCalculator.
 */
class PosPromotionPresenter
{
    public function __construct(
        private readonly PromotionPricingEngine $engine,
        private readonly PromotionEligibilityQuery $eligibility,
        private readonly PriceCalculator $prices,
        private readonly ProductPriceResolver $resolver,
    ) {}

    /**
     * Live campaigns announced in this store/channel, oldest first.
     *
     * @return Collection<int, Promotion>
     */
    public function liveFor(int $organizationId, ?int $storeId, string $channel, ?CarbonInterface $now = null): Collection
    {
        return $this->engine->livePromotions($organizationId, $now)
            ->filter(fn (Promotion $p) => $this->engine->appliesInContext($p, $storeId, $channel))
            ->sortBy([['activated_at', 'asc'], ['id', 'asc']])
            ->values();
    }

    /** @return list<array<string, mixed>> */
    public function campaigns(int $organizationId, ?int $storeId, string $channel, ?CarbonInterface $now = null): array
    {
        $live = $this->liveFor($organizationId, $storeId, $channel, $now);

        return $live->map(function (Promotion $promotion) use ($live, $organizationId, $storeId, $channel) {
            $look = $this->appearance($promotion);

            return [
                'id' => (int) $promotion->getKey(),
                'name' => $promotion->name,
                'public_title' => $look['public_title'],
                'announcement_text' => $look['announcement_text'],
                'badge_text' => $look['badge_text'],
                'filter_label' => $look['filter_label'],
                'background_color' => $look['background_color'],
                'text_color' => $look['text_color'],
                'show_announcement_bar' => $look['show_announcement_bar'],
                'show_badge' => $look['show_badge'],
                'show_original_price' => $look['show_original_price'],
                'show_filter' => $look['show_filter'],
                'ends_at' => $promotion->ends_at?->toIso8601String(),
                'product_count' => $this->eligibleVariants($organizationId, $promotion, $live, $storeId, $channel)->count(),
            ];
        })->all();
    }

    /**
     * Sellable variants this campaign really applies to (targeting + conflict protection).
     *
     * @param  Collection<int, Promotion>  $live
     */
    public function eligibleVariants(int $organizationId, Promotion $promotion, Collection $live, ?int $storeId, string $channel): Builder
    {
        $query = ProductVariant::query()
            ->where('product_variants.organization_id', $organizationId)
            ->where('product_variants.status', 'active')
            ->whereIn('product_variants.product_id', Product::query()->where('organization_id', $organizationId)->where('status', 'active')->select('id'));

        return $this->eligibility->constrainEffective($query, $promotion, $live, $storeId, $channel, $this->engine);
    }

    /**
     * Restricts a (paginated) catalogue query to one campaign's products, or to every live
     * campaign's products for 'all'. An ended, unknown or foreign campaign id selects nothing:
     * "expired campaigns disappear" holds even for a stale filter held by an open POS tab.
     *
     * @param  Collection<int, Promotion>  $live  from liveFor() — already tenant- and context-scoped
     */
    public function constrainCatalogue(Builder $variants, string $filter, Collection $live, ?int $storeId, string $channel): Builder
    {
        $campaigns = $filter === 'all' ? $live : $live->filter(fn (Promotion $p) => (string) $p->getKey() === $filter);
        if ($campaigns->isEmpty()) {
            return $variants->whereRaw('1 = 0');
        }

        return $variants->where(function (Builder $any) use ($campaigns, $live, $storeId, $channel) {
            foreach ($campaigns as $campaign) {
                $any->orWhere(fn (Builder $group) => $this->eligibility->constrainEffective($group, $campaign, $live, $storeId, $channel, $this->engine));
            }
        });
    }

    /**
     * The campaign price of a product for the catalogue (quantity 1), or null when none applies.
     *
     * @param  array<string, mixed>  $resolved  ProductPriceResolver result
     * @param  Collection<int, Promotion>  $live  from liveFor(), loaded once per request
     * @return array<string, mixed>|null
     */
    public function productPromotion(ProductVariant $variant, array $resolved, ?int $storeId, string $channel, Collection $live, ?CarbonInterface $now = null): ?array
    {
        if ($live->isEmpty() || $resolved['unit_price_ht'] === null) {
            return null;
        }

        $outcome = $this->engine->price(
            $variant, $storeId, $channel, '1', (string) $resolved['unit_price_ht'], (string) $resolved['tax_rate_value'], $resolved, $now, $live,
        );
        if (! $outcome->hasDiscount()) {
            return null;
        }

        $primary = $outcome->primary();
        $campaign = $live->firstWhere('id', $primary['promotion_id']);
        $look = $campaign ? $this->appearance($campaign) : $this->appearance(new Promotion);
        $rate = (string) $resolved['tax_rate_value'];

        $price = $this->prices->inclusive($outcome->netUnitExclTax, $rate);
        $imported = $this->resolver->importedPromotion($variant, $resolved);
        // The reference price a customer recognises: the imported regular price when one exists,
        // otherwise the catalogue price the campaign discounts from.
        $original = $imported['regular_price_incl_tax'] ?? $this->prices->inclusive($outcome->baseUnitExclTax, $rate);
        if (Decimal::compare($original, $price) <= 0) {
            $original = $this->prices->inclusive($outcome->baseUnitExclTax, $rate);
        }

        return [
            'id' => (int) $primary['promotion_id'],
            'name' => $primary['name'],
            'badge_text' => $look['badge_text'],
            'show_badge' => $look['show_badge'],
            'show_original_price' => $look['show_original_price'],
            'background_color' => $look['background_color'],
            'text_color' => $look['text_color'],
            'original_price_incl_tax' => $original,
            'price_incl_tax' => $price,
            'discount_percent' => Decimal::compare($original, '0.0000') > 0
                ? Decimal::divide(Decimal::multiply(Decimal::subtract($original, $price), '100.0000'), $original, 2)
                : '0.0000',
        ];
    }

    /**
     * The "buy X get Y" offer a catalogue card advertises (it never changes the price), or null.
     * Same selection rule as the cart: the oldest live Buy X get Y campaign the variant is eligible for.
     *
     * @param  Collection<int, Promotion>  $live
     * @return array<string, mixed>|null
     */
    public function productBonus(ProductVariant $variant, ?int $storeId, string $channel, Collection $live): ?array
    {
        $campaign = $live->filter(fn (Promotion $p) => $p->type === PromotionType::BuyXGetY)
            ->first(fn (Promotion $p) => $this->engine->eligible($p, $variant, $storeId, $channel));
        if (! $campaign) {
            return null;
        }
        $rule = app(PromotionBonusService::class)->rule($campaign);
        $look = $this->appearance($campaign);

        return [
            'id' => (int) $campaign->getKey(),
            'name' => $campaign->name,
            'buy_quantity' => $rule['buy'],
            'get_quantity' => $rule['get'],
            'same_article' => $rule['bonus_variant_id'] === null,
            'badge_text' => $look['badge_text'],
            'show_badge' => $look['show_badge'],
            'background_color' => $look['background_color'],
            'text_color' => $look['text_color'],
        ];
    }

    /** @return array{id: int|null, name: string, discount_excl_tax: string, discount_incl_tax: string}|null */
    public function cartLinePromotion(SalesOrderLine $line): ?array
    {
        $amount = Decimal::normalize((string) ($line->promotion_discount_amount ?? '0'));
        if (Decimal::compare($amount, '0.0000') <= 0) {
            return null;
        }

        return [
            'id' => $line->promotion_id ? (int) $line->promotion_id : null,
            'name' => (string) ($line->promotion_name ?? ''),
            'discount_excl_tax' => $amount,
            'discount_incl_tax' => $this->prices->inclusive($amount, (string) $line->tax_rate),
        ];
    }

    /**
     * Appearance with safe defaults. Colours are only ever emitted as strict #rrggbb so a stored
     * value can never reach a `style` attribute as anything else.
     *
     * @return array<string, mixed>
     */
    public function appearance(Promotion $promotion): array
    {
        $a = is_array($promotion->appearance) ? $promotion->appearance : [];
        $text = fn (string $key, int $max) => isset($a[$key]) && is_string($a[$key]) && trim($a[$key]) !== '' ? mb_substr(trim($a[$key]), 0, $max) : null;
        $color = fn (string $key) => isset($a[$key]) && is_string($a[$key]) && preg_match('/^#[0-9a-fA-F]{6}$/', $a[$key]) ? strtolower($a[$key]) : null;
        $flag = fn (string $key, bool $default) => array_key_exists($key, $a) ? (bool) $a[$key] : $default;

        return [
            'public_title' => $text('public_title', 120),
            'announcement_text' => $text('announcement_text', 160),
            'badge_text' => $text('badge_text', 24),
            'filter_label' => $text('filter_label', 60),
            'background_color' => $color('background_color'),
            'text_color' => $color('text_color'),
            'show_announcement_bar' => $flag('show_announcement_bar', true),
            'show_badge' => $flag('show_badge', true),
            'show_original_price' => $flag('show_original_price', true),
            'show_filter' => $flag('show_filter', false),
        ];
    }
}
