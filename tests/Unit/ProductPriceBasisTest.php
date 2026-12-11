<?php

namespace Tests\Unit;

use App\Models\ProductVariant;
use App\Models\TaxRate;
use App\Services\PriceCalculator;
use App\Services\ProductPriceResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One documented interpretation of HT/TTC across the catalogue: public_price_ttc wins; else a
 * stored unit_price_ht is authoritative and TTC is derived; default_sale_price is a legacy TTC
 * except when it merely mirrors the stored HT (tax-exclusive WooCommerce sync).
 */
class ProductPriceBasisTest extends TestCase
{
    private function resolve(array $attributes, string $rate = '20.0000'): array
    {
        $variant = (new ProductVariant)->forceFill($attributes);
        $variant->setRelation('taxRate', null);
        $tax = (new TaxRate)->forceFill(['id' => 1, 'name' => 'TVA', 'rate' => $rate]);

        return (new ProductPriceResolver(new PriceCalculator))->resolveWith($variant, $tax);
    }

    public function test_ttc_import_derives_ht(): void
    {
        $r = $this->resolve(['public_price_ttc' => '120.0000', 'default_sale_price' => '120.0000']);

        $this->assertSame('120.0000', $r['unit_price_ttc']);
        $this->assertSame('100.0000', $r['unit_price_ht']);
    }

    public function test_tax_exclusive_woo_sync_mirror_is_not_read_as_ttc(): void
    {
        // The sync writes unit_price_ht = default_sale_price = 100 (HT) and no TTC.
        $r = $this->resolve(['unit_price_ht' => '100.0000', 'default_sale_price' => '100.0000']);

        $this->assertSame('100.0000', $r['unit_price_ht']);
        $this->assertSame('120.0000', $r['unit_price_ttc'], 'the displayed TTC must equal HT + VAT, the amount actually charged');
    }

    public function test_legacy_variant_with_explicit_ht_and_a_distinct_default_price_keeps_its_ttc(): void
    {
        $r = $this->resolve(['unit_price_ht' => '100.0000', 'default_sale_price' => '125.0000']);

        $this->assertSame('125.0000', $r['unit_price_ttc']);
        $this->assertSame('100.0000', $r['unit_price_ht']);
    }

    public function test_legacy_default_price_only_is_ttc(): void
    {
        $r = $this->resolve(['default_sale_price' => '60.0000'], '20.0000');

        $this->assertSame('60.0000', $r['unit_price_ttc']);
        $this->assertSame('50.0000', $r['unit_price_ht']);
    }

    public function test_explicit_ttc_wins_over_a_mirrored_ht(): void
    {
        $r = $this->resolve(['public_price_ttc' => '130.0000', 'unit_price_ht' => '100.0000', 'default_sale_price' => '100.0000']);

        $this->assertSame('130.0000', $r['unit_price_ttc']);
    }

    #[DataProvider('rates')]
    public function test_ht_mirror_round_trips_across_vat_rates(string $rate, string $ht, string $expectedTtc): void
    {
        $r = $this->resolve(['unit_price_ht' => $ht, 'default_sale_price' => $ht], $rate);

        $this->assertSame($expectedTtc, $r['unit_price_ttc']);
        $this->assertSame($ht, $r['unit_price_ht']);
    }

    public static function rates(): array
    {
        return [
            'zero rated' => ['0.0000', '80.0000', '80.0000'],
            '7%' => ['7.0000', '100.0000', '107.0000'],
            '10%' => ['10.0000', '33.3333', '36.6666'],
            '14%' => ['14.0000', '19.9900', '22.7886'],
            '20% rounding' => ['20.0000', '0.3333', '0.4000'],
        ];
    }

    public function test_woo_promotional_price_on_ht_basis_displays_and_charges_the_same_ttc(): void
    {
        // regular 100 HT, promo 80 HT, 20%: the card shows 96 TTC (was 120 TTC) and 96 is charged.
        $variant = (new ProductVariant)->forceFill([
            'unit_price_ht' => '80.0000', 'default_sale_price' => '80.0000',
            'regular_sale_price' => '100.0000', 'promotional_sale_price' => '80.0000',
        ]);
        $variant->setRelation('taxRate', null);
        $resolver = new ProductPriceResolver(new PriceCalculator);
        $resolved = $resolver->resolveWith($variant, (new TaxRate)->forceFill(['id' => 1, 'name' => 'TVA', 'rate' => '20.0000']));
        $promotion = $resolver->importedPromotion($variant, $resolved);

        $this->assertSame('96.0000', $resolved['unit_price_ttc']);
        $this->assertSame('120.0000', $promotion['regular_price_incl_tax']);
        $this->assertSame('20.0000', $promotion['discount_percent']);
    }
}
