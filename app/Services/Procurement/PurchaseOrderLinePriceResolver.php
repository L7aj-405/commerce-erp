<?php

namespace App\Services\Procurement;

use App\Models\ProductVariantSupplier;
use App\Support\Decimal;

/**
 * PUR-02 (P-01, D-A5): the price a purchase-order line starts with.
 *
 * Order of precedence: an explicit price entered by the buyer ('manual'), otherwise the supplier catalogue term
 * ('catalog') only when it is commercially compatible with the order, otherwise none (NULL: "prix non renseigné").
 * Compatible = active catalogue relation of this supplier and variant, a known purchase price, the same currency as the
 * purchase order, a quantity at least the minimum order quantity and a multiple of the order multiple.
 *
 * It never reads sales_order_procurements.supplier_unit_cost (deprecated, never written) and never invents a price.
 */
final class PurchaseOrderLinePriceResolver
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_CATALOG = 'catalog';

    /** PUR-04 (R-24): priced from an awarded supplier quotation line (purchase_order_lines.supplier_quotation_line_id). */
    public const SOURCE_QUOTATION = 'quotation';

    /**
     * @return array{unit_price: ?string, price_source: ?string, hint: ?string}
     *                                                                          hint explains why a catalogue price was not proposed (null when proposed or when no relation exists)
     */
    public function resolve(int $organizationId, int $supplierId, int $variantId, string $currencyCode, string $quantity, mixed $explicitPrice = null, bool $useCatalog = true): array
    {
        if ($explicitPrice !== null && $explicitPrice !== '') {
            return ['unit_price' => Decimal::nonNegative((string) $explicitPrice, 'unit_price'), 'price_source' => self::SOURCE_MANUAL, 'hint' => null];
        }

        $term = $useCatalog ? $this->catalogTerm($organizationId, $supplierId, $variantId) : null;
        if ($term === null) {
            return ['unit_price' => null, 'price_source' => null, 'hint' => null];
        }
        $hint = $this->incompatibility($term, $currencyCode, $quantity);
        if ($hint !== null) {
            return ['unit_price' => null, 'price_source' => null, 'hint' => $hint];
        }

        return ['unit_price' => Decimal::normalize((string) $term->purchase_price), 'price_source' => self::SOURCE_CATALOG, 'hint' => null];
    }

    /**
     * The catalogue proposal shown before ordering (readiness card), with the same compatibility rules.
     *
     * @return array{unit_price: ?string, currency_code: ?string, hint: ?string}
     */
    public function proposal(int $organizationId, int $supplierId, int $variantId, string $currencyCode, string $quantity): array
    {
        $term = $this->catalogTerm($organizationId, $supplierId, $variantId);
        if ($term === null) {
            return ['unit_price' => null, 'currency_code' => null, 'hint' => null];
        }
        $hint = $this->incompatibility($term, $currencyCode, $quantity);

        return [
            'unit_price' => $hint === null ? Decimal::normalize((string) $term->purchase_price) : null,
            'currency_code' => $term->currency_code,
            'hint' => $hint,
        ];
    }

    private function catalogTerm(int $organizationId, int $supplierId, int $variantId): ?ProductVariantSupplier
    {
        return ProductVariantSupplier::query()
            ->where('organization_id', $organizationId)
            ->where('supplier_id', $supplierId)
            ->where('product_variant_id', $variantId)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();
    }

    private function incompatibility(ProductVariantSupplier $term, string $currencyCode, string $quantity): ?string
    {
        if ($term->purchase_price === null) {
            return 'Aucun prix d’achat au catalogue fournisseur.';
        }
        if (strtoupper((string) $term->currency_code) !== strtoupper($currencyCode)) {
            return "Prix catalogue en {$term->currency_code}, commande en {$currencyCode} : prix à saisir.";
        }
        $minimum = $term->minimum_order_quantity === null ? null : Decimal::normalize((string) $term->minimum_order_quantity);
        if ($minimum !== null && Decimal::compare($quantity, $minimum) < 0) {
            return 'Quantité inférieure au minimum de commande du catalogue ('.Decimal::round($minimum, 4).') : prix à confirmer.';
        }
        $multiple = $term->order_multiple === null ? null : Decimal::normalize((string) $term->order_multiple);
        if ($multiple !== null && Decimal::compare($multiple, '0') > 0 && ! $this->isMultiple($quantity, $multiple)) {
            return 'Quantité hors multiple de commande du catalogue ('.Decimal::round($multiple, 4).') : prix à confirmer.';
        }

        return null;
    }

    private function isMultiple(string $quantity, string $multiple): bool
    {
        // Exact with 4-decimal fixed point: scale both to integers (x 10^4) and test the remainder.
        $q = bcmul($quantity, '10000', 0);
        $m = bcmul($multiple, '10000', 0);

        return bccomp(bcmod($q, $m), '0', 0) === 0;
    }
}
