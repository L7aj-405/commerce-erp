<?php

namespace App\Services;

use App\Enums\CatalogStatus;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxRate;
use App\Support\Decimal;

/**
 * Resolves the EFFECTIVE tax rate and tax-exclusive (HT) unit price for a
 * Product variant, without ever mutating stored data.
 *
 * Tax rate resolution order (never hardcodes a rate):
 *   1. the variant's own tax_rate_id
 *   2. the active Store's default_tax_rate_id
 *   3. the organisation's default (is_default) Tax Rate
 *   4. none
 *
 * HT resolution:
 *   - if `unit_price_ht` is stored -> use it verbatim  (ht_source = "stored")
 *   - else derive from the public price: HT = TTC / (1 + rate/100)  ("derived")
 *   - if the HT must be derived but no tax rate is resolvable -> HT is null and
 *     `config_missing` is true (callers that need HT for a financial finalisation
 *     must fail loudly rather than record a wrong value).
 *
 * Price basis convention (single source of truth):
 *   - `public_price_ttc`  : explicit customer-facing TTC price (wins when set);
 *   - `unit_price_ht`     : explicit HT price (TTC is derived from it when no TTC is stored);
 *   - `default_sale_price`: legacy customer-facing TTC — except when it merely mirrors a stored
 *                           `unit_price_ht` (tax-exclusive WooCommerce sync), where it is ignored.
 * Stored data is never rewritten.
 */
class ProductPriceResolver
{
    public function __construct(private readonly PriceCalculator $prices) {}

    /**
     * @return array{
     *   tax_rate_id: int|null, tax_name: string|null, tax_rate_value: string,
     *   tax_source: string, unit_price_ht: string|null, unit_price_ttc: string|null,
     *   ht_source: string, config_missing: bool
     * }
     */
    public function resolve(ProductVariant $variant, ?Store $store): array
    {
        return $this->resolveWith($variant, $this->defaultTaxRate($store, (int) $variant->organization_id));
    }

    /**
     * Same as resolve() but with the Store/organisation default tax rate already
     * looked up once — for endpoints that resolve a whole page of variants.
     *
     * @return array<string, mixed>
     */
    public function resolveWith(ProductVariant $variant, ?TaxRate $defaultTaxRate): array
    {
        $productTax = $variant->relationLoaded('taxRate') ? $variant->taxRate : $variant->taxRate()->getResults();

        $taxRate = $productTax;
        $taxSource = $productTax ? 'product' : null;
        if (! $taxRate && $defaultTaxRate) {
            $taxRate = $defaultTaxRate;
            $taxSource = 'store';
        }

        $rateValue = $taxRate ? Decimal::normalize((string) $taxRate->rate) : '0.0000';
        $storedHt = $this->stored($variant->unit_price_ht);
        $explicitTtc = $this->stored($variant->public_price_ttc);
        $legacy = $this->stored($variant->default_sale_price);
        // A tax-exclusive WooCommerce sync mirrors its HT price into default_sale_price. When no
        // explicit TTC exists and the legacy price equals the stored HT, it is that mirror — not
        // a customer-facing TTC — so the TTC is derived from the HT instead of echoing it.
        $legacyIsHtMirror = $explicitTtc === null && $storedHt !== null && $legacy !== null && Decimal::compare($legacy, $storedHt) === 0;
        $publicTtc = $explicitTtc ?? ($legacyIsHtMirror ? null : $legacy);

        if ($storedHt !== null) {
            $ht = $storedHt;
            $htSource = 'stored';
            $ttc = $publicTtc ?? $this->prices->inclusive($ht, $rateValue);
        } elseif ($publicTtc !== null && $taxRate !== null) {
            $ht = $this->prices->exclusive($publicTtc, $rateValue);
            $htSource = 'derived';
            $ttc = $publicTtc;
        } else {
            // Public price but no explicit HT and no tax rate anywhere: the HT / VAT
            // split cannot be trusted. Keep the TTC for display, flag the gap.
            $ht = null;
            $htSource = 'unknown';
            $ttc = $publicTtc;
        }

        return [
            'tax_rate_id' => $taxRate?->getKey(),
            'tax_name' => $taxRate?->name,
            'tax_rate_value' => $rateValue,
            'tax_source' => $taxSource ?? 'none',
            'unit_price_ht' => $ht,
            'unit_price_ttc' => $ttc,
            'ht_source' => $htSource,
            'config_missing' => $ht === null,
        ];
    }

    /**
     * The imported (e.g. WooCommerce) promotion of a variant, for DISPLAY only:
     * the original price struck through next to the selling price.
     *
     * Regular and promotional prices are stored on the same basis as the price the
     * sync made effective (TTC or HT). The discount percentage and the original
     * price are therefore derived from their RATIO, which is independent of that
     * basis, and scaled onto the selling price exactly as the resolver reports it —
     * so the struck-through price is always consistent with the displayed one.
     *
     * Returns null unless the variant has a promotional price, the original is
     * genuinely above it, AND the stored effective price still equals the promo
     * price — so a stale or manually-edited price never shows a fake discount.
     * Never mutates stored data and never changes the selling price.
     *
     * @param  array<string, mixed>  $resolved  the result of resolve()/resolveWith()
     * @return array{regular_price_incl_tax: string, discount_percent: string}|null
     */
    public function importedPromotion(ProductVariant $variant, array $resolved): ?array
    {
        $regular = $this->stored($variant->regular_sale_price);
        $promo = $this->stored($variant->promotional_sale_price);
        $selling = $resolved['unit_price_ttc'] ?? null;

        if ($regular === null || $promo === null || $selling === null
            || Decimal::compare($promo, '0.0000') <= 0 || Decimal::compare($regular, $promo) <= 0) {
            return null;
        }

        $effective = $this->stored($variant->public_price_ttc)
            ?? $this->stored($variant->unit_price_ht)
            ?? $this->stored($variant->default_sale_price);
        if ($effective === null || Decimal::compare($effective, $promo) !== 0) {
            return null;
        }

        return [
            'regular_price_incl_tax' => Decimal::divide(Decimal::multiply($selling, $regular), $promo, 4),
            'discount_percent' => Decimal::divide(Decimal::multiply(Decimal::subtract($regular, $promo), '100.0000'), $regular, 4),
        ];
    }

    public function defaultTaxRate(?Store $store, int $organizationId): ?TaxRate
    {
        if ($store && $store->default_tax_rate_id) {
            $rate = $store->relationLoaded('defaultTaxRate') ? $store->defaultTaxRate : $store->defaultTaxRate()->getResults();
            if ($rate && $rate->status === CatalogStatus::Active) {
                return $rate;
            }
        }

        return TaxRate::query()
            ->where('organization_id', $organizationId)
            ->where('is_default', true)
            ->where('status', CatalogStatus::Active->value)
            ->first();
    }

    private function stored(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Decimal::normalize((string) $value);
    }
}
