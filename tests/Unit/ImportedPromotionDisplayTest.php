<?php

namespace Tests\Unit;

use App\Models\ProductVariant;
use App\Services\PriceCalculator;
use App\Services\ProductPriceResolver;
use PHPUnit\Framework\TestCase;

/**
 * The imported promotion is display-only: original price struck through, promo
 * price highlighted, discount % computed. It must never invent a discount.
 */
class ImportedPromotionDisplayTest extends TestCase
{
    private function resolver(): ProductPriceResolver
    {
        return new ProductPriceResolver(new PriceCalculator);
    }

    private function variant(array $attributes): ProductVariant
    {
        return (new ProductVariant)->forceFill($attributes);
    }

    public function test_ttc_basis_variant_exposes_original_price_and_percentage(): void
    {
        $variant = $this->variant(['public_price_ttc' => '80.0000', 'regular_sale_price' => '100.0000', 'promotional_sale_price' => '80.0000']);
        $resolved = ['unit_price_ttc' => '80.0000', 'tax_rate_value' => '20.0000'];

        $promotion = $this->resolver()->importedPromotion($variant, $resolved);

        $this->assertSame('100.0000', $promotion['regular_price_incl_tax']);
        $this->assertSame('20.0000', $promotion['discount_percent']);
    }

    public function test_ht_basis_variant_converts_the_original_price_to_ttc(): void
    {
        // Stored HT: regular 100 HT, promo 80 HT, 20% VAT -> shown 96 TTC (was 120 TTC).
        $variant = $this->variant(['unit_price_ht' => '80.0000', 'regular_sale_price' => '100.0000', 'promotional_sale_price' => '80.0000']);
        $resolved = ['unit_price_ttc' => '96.0000', 'tax_rate_value' => '20.0000'];

        $promotion = $this->resolver()->importedPromotion($variant, $resolved);

        $this->assertSame('120.0000', $promotion['regular_price_incl_tax']);
        $this->assertSame('20.0000', $promotion['discount_percent']);
    }

    public function test_the_percentage_is_basis_independent_even_when_the_resolver_reports_the_stored_value_as_ttc(): void
    {
        // Regression (browser UAT): an HT-basis import whose resolver-reported
        // price is the stored 80 showed "-33%" (mixed bases). Must be -20%.
        $variant = $this->variant(['unit_price_ht' => '80.0000', 'default_sale_price' => '80.0000', 'regular_sale_price' => '100.0000', 'promotional_sale_price' => '80.0000']);

        $promotion = $this->resolver()->importedPromotion($variant, ['unit_price_ttc' => '80.0000', 'tax_rate_value' => '20.0000']);

        $this->assertSame('20.0000', $promotion['discount_percent']);
        $this->assertSame('100.0000', $promotion['regular_price_incl_tax']);
    }

    public function test_no_promotion_is_reported_without_a_promotional_price(): void
    {
        $variant = $this->variant(['public_price_ttc' => '100.0000', 'regular_sale_price' => '100.0000', 'promotional_sale_price' => null]);

        $this->assertNull($this->resolver()->importedPromotion($variant, ['unit_price_ttc' => '100.0000', 'tax_rate_value' => '20.0000']));
    }

    public function test_a_stale_promotion_is_ignored_when_the_selling_price_is_not_below_the_original(): void
    {
        // The price was edited back up manually: no fake "discount".
        $variant = $this->variant(['public_price_ttc' => '120.0000', 'regular_sale_price' => '100.0000', 'promotional_sale_price' => '80.0000']);

        $this->assertNull($this->resolver()->importedPromotion($variant, ['unit_price_ttc' => '120.0000', 'tax_rate_value' => '20.0000']));
    }

    public function test_an_unresolvable_selling_price_reports_no_promotion(): void
    {
        $variant = $this->variant(['regular_sale_price' => '100.0000', 'promotional_sale_price' => '80.0000']);

        $this->assertNull($this->resolver()->importedPromotion($variant, ['unit_price_ttc' => null, 'tax_rate_value' => '0.0000']));
    }
}
