<?php

namespace App\Actions\Procurement\Concerns;

use App\Enums\CatalogStatus;
use App\Enums\PurchaseOrderLineDemandType;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Procurement\PurchaseOrderLinePriceResolver;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T02: shared rules for the lines of a purchase order that is not driven by a sales order (stock / new product).
 *
 * - The variant belongs to the organisation. A stock line needs an active variant; a new-product line may reference a
 *   variant not yet validated (inactive): it cannot be received until validated (T04/T08).
 * - Quantity > 0; unit price ≥ 0 (explicit → 'manual', else a compatible catalogue term → 'catalog', else none);
 *   discount_rate in [0, 100]; tax_rate in [0, 100] or the variant's tax rate when not given.
 * - Never a sales-order line here: those come only from requirements (CreatePurchaseOrderFromProcurementRequirementsAction).
 */
trait PreparesPurchaseOrderDraftLines
{
    private const MAX_DRAFT_LINES = 200;

    /** The authorisation every independent purchase-order write needs (organisation, membership, permission). */
    private function authorizeIndependentPurchasing(User $actor, Organization $organization): void
    {
        abort_unless(
            $this->actorOrganizationMatches($actor, $organization)
            && $organization->status === 'active'
            && $actor->organizationMemberships()->where('organization_id', $organization->getKey())->where('status', 'active')->exists()
            && $actor->hasPermission($organization, 'procurement.orders.create'),
            403
        );
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{variant: ProductVariant, demand_type: PurchaseOrderLineDemandType, quantity: string, unit_price: ?string, price_source: ?string, discount_rate: string, tax_rate: ?string, supplier_sku: ?string, id: ?int, price_cleared: bool}>
     */
    private function prepareDraftLines(Organization $organization, Supplier $supplier, string $currency, array $lines, PurchaseOrderLinePriceResolver $prices): array
    {
        if ($lines === [] || count($lines) > self::MAX_DRAFT_LINES) {
            throw ValidationException::withMessages(['lines' => 'Une commande fournisseur contient entre 1 et '.self::MAX_DRAFT_LINES.' lignes.']);
        }

        $variantIds = array_values(array_unique(array_map(fn (array $line) => (int) ($line['product_variant_id'] ?? 0), $lines)));
        $variants = ProductVariant::query()->where('organization_id', $organization->getKey())->whereKey($variantIds)->with('taxRate')->get()->keyBy('id');

        $prepared = [];
        foreach (array_values($lines) as $index => $line) {
            $variant = $variants->get((int) ($line['product_variant_id'] ?? 0));
            if ($variant === null) {
                throw ValidationException::withMessages(["lines.{$index}.product_variant_id" => 'Article introuvable dans cette organisation.']);
            }
            $type = PurchaseOrderLineDemandType::tryFrom((string) ($line['demand_type'] ?? PurchaseOrderLineDemandType::Stock->value));
            if ($type === null || $type === PurchaseOrderLineDemandType::SalesOrder) {
                throw ValidationException::withMessages(["lines.{$index}.demand_type" => 'Une ligne pour une commande client se crée depuis la commande client.']);
            }
            if ($type === PurchaseOrderLineDemandType::Stock && $variant->status !== CatalogStatus::Active) {
                throw ValidationException::withMessages(["lines.{$index}.product_variant_id" => 'Cet article est inactif : activez-le ou commandez-le comme nouvel article.']);
            }
            $quantity = Decimal::normalize((string) ($line['quantity'] ?? '0'), "lines.{$index}.quantity");
            if (Decimal::compare($quantity, '0') <= 0) {
                throw ValidationException::withMessages(["lines.{$index}.quantity" => 'La quantité commandée doit être positive.']);
            }
            $discount = Decimal::normalize((string) (($line['discount_rate'] ?? null) ?: '0'), "lines.{$index}.discount_rate");
            if (Decimal::compare($discount, '0') < 0 || Decimal::compare($discount, '100') > 0) {
                throw ValidationException::withMessages(["lines.{$index}.discount_rate" => 'La remise est comprise entre 0 et 100 %.']);
            }
            $taxInput = $line['tax_rate'] ?? null;
            $tax = $taxInput === null || $taxInput === ''
                ? ($variant->taxRate ? Decimal::normalize((string) $variant->taxRate->rate) : null)
                : Decimal::normalize((string) $taxInput, "lines.{$index}.tax_rate");
            if ($tax !== null && (Decimal::compare($tax, '0') < 0 || Decimal::compare($tax, '100') > 0)) {
                throw ValidationException::withMessages(["lines.{$index}.tax_rate" => 'Le taux de TVA est compris entre 0 et 100 %.']);
            }
            $price = $prices->resolve((int) $organization->getKey(), (int) $supplier->getKey(), (int) $variant->getKey(), $currency, $quantity, $line['unit_price'] ?? null);
            $sku = trim((string) ($line['supplier_sku'] ?? ''));

            $prepared[] = [
                'id' => isset($line['id']) ? (int) $line['id'] : null,
                'variant' => $variant,
                'demand_type' => $type,
                'quantity' => $quantity,
                'unit_price' => $price['unit_price'],
                'price_source' => $price['price_source'],
                'discount_rate' => $discount,
                'tax_rate' => $tax,
                'supplier_sku' => $sku === '' ? null : mb_substr($sku, 0, 100),
                // The buyer emptied the price field (key sent, no value): an existing line loses its price.
                'price_cleared' => array_key_exists('unit_price', $line) && ($line['unit_price'] === null || $line['unit_price'] === ''),
            ];
        }

        return $prepared;
    }

    /** The purchase order's currency: the supplier's default currency, else the organisation's (platform) currency. */
    private function purchaseCurrency(Supplier $supplier): string
    {
        return strtoupper((string) ($supplier->default_currency_code ?: config('platform.currency_code', 'MAD')));
    }

    private function freight(mixed $value): string
    {
        $freight = Decimal::normalize((string) (($value ?? null) ?: '0'), 'freight_ht');
        if (Decimal::compare($freight, '0') < 0) {
            throw ValidationException::withMessages(['freight_ht' => 'Les frais de port ne peuvent pas être négatifs.']);
        }

        return $freight;
    }
}
