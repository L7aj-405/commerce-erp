<?php

namespace App\Services\Promotions;

use App\Enums\SalesOrderDiscountType;
use App\Models\ProductVariant;
use App\Services\SalesLineCalculator;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Prices ONE catalogue line at its catalogue price WITH the live promotions, through the same engine
 * and calculator as the sales-order editor. Used by the paths that build lines themselves (exchange
 * simulation and creation, items added to a completed sale, Devis lines) so no commercial document
 * quietly skips a campaign the POS would honour.
 *
 * It only prices NEW lines: a document that already exists keeps the snapshot it was sold under.
 */
class CataloguePromotionPricing
{
    public function __construct(
        private readonly PromotionPricingEngine $engine,
        private readonly SalesLineCalculator $calculator,
    ) {}

    /**
     * @param  array<string, mixed>  $price  ProductPriceResolver::resolve() result (tax resolved, HT known)
     * @return array{calculated: array<string, mixed>, outcome: PromotionOutcome}
     */
    public function line(
        ProductVariant $variant,
        ?int $storeId,
        string $channel,
        string $quantity,
        array $price,
        bool $wholeQuantity = true,
        ?CarbonInterface $now = null,
    ): array {
        $unit = Decimal::normalize((string) $price['unit_price_ht']);
        $outcome = $this->engine->price($variant, $storeId, $channel, $quantity, $unit, (string) $price['tax_rate_value'], $price, $now);
        if ($outcome->hasDiscount()) {
            // Equal to $unit, except when a "best offer" campaign replaces an imported promotion.
            $unit = $outcome->baseUnitExclTax;
        }

        return [
            'calculated' => $this->calculator->calculate(
                $quantity, $unit, (string) $price['tax_rate_value'], SalesOrderDiscountType::None, '0', $wholeQuantity, $outcome->discountAmount,
            ),
            'outcome' => $outcome,
        ];
    }

    /** Writes the promotion trail (campaign, name, amount, immutable snapshot) on a document line. */
    public static function stamp(Model $line, PromotionOutcome $outcome): void
    {
        if (! $outcome->hasDiscount()) {
            $line->promotion_id = null;
            $line->promotion_name = null;
            $line->promotion_discount_amount = '0.0000';
            $line->promotion_snapshot = null;

            return;
        }
        $primary = $outcome->primary();
        $line->promotion_id = $primary['promotion_id'];
        $line->promotion_name = mb_substr((string) $primary['name'], 0, 160);
        $line->promotion_discount_amount = $outcome->discountAmount;
        $line->promotion_snapshot = $outcome->snapshot();
    }
}
