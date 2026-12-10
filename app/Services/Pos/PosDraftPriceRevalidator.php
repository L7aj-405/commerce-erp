<?php

namespace App\Services\Pos;

use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Enums\SalesOrderLineType;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Models\Organization;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\Store;
use App\Models\User;
use App\Services\PosDraftCheckoutCalculator;
use App\Services\ProductPriceResolver;
use App\Services\Promotions\CartPromotionService;
use App\Services\Promotions\PromotionBonusService;
use App\Services\Promotions\PromotionPricingEngine;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Before a POS draft is paid, re-evaluates every promotion server-side against the clock.
 *
 * A campaign can expire (or a new one go live) between "add to cart" and "pay". The draft's lines
 * are re-priced through the SAME path that priced them (SaveSalesOrderLineAction), and the caller
 * is told the previous and updated totals so the seller must acknowledge the new amount: the
 * amount is never changed silently. Only drafts are touched — completed sales, issued documents
 * and their snapshots are never re-priced.
 */
class PosDraftPriceRevalidator
{
    public function __construct(
        private readonly PromotionPricingEngine $engine,
        private readonly ProductPriceResolver $resolver,
        private readonly SaveSalesOrderLineAction $saveLine,
        private readonly PosDraftCheckoutCalculator $summary,
        private readonly PromotionBonusService $bonus,
        private readonly CartPromotionService $cartPromotion,
    ) {}

    /**
     * @return array{changed: bool, previous_total: string, new_total: string, changes: list<array<string, mixed>>}
     */
    public function revalidate(User $actor, Organization $organization, Store $store, int $draftId): array
    {
        return DB::transaction(function () use ($actor, $organization, $store, $draftId) {
            $draft = SalesOrder::query()
                ->where('organization_id', $organization->getKey())
                ->where('store_id', $store->getKey())
                ->where('source', SalesOrderSource::Pos->value)
                ->whereKey($draftId)
                ->lockForUpdate()
                ->with(['lines.productVariant.product', 'lines.productVariant.taxRate', 'store'])
                ->firstOrFail();

            $previousTotal = $this->summary->summary($draft)['total'];
            if ($draft->status !== SalesOrderStatus::Draft) {
                return ['changed' => false, 'previous_total' => $previousTotal, 'new_total' => $previousTotal, 'changes' => []];
            }

            $now = now();
            $live = $this->engine->livePromotions((int) $organization->getKey(), $now);
            $changes = [];

            foreach ($draft->lines as $line) {
                $change = $this->staleness($draft, $line, $live, $now);
                if ($change === null) {
                    continue;
                }
                $this->saveLine->execute($actor, $draft, [
                    'line_type' => 'catalog',
                    'product_variant_id' => $line->product_variant_id,
                    'warehouse_id' => $draft->pos_warehouse_id,
                    'quantity' => $line->quantity,
                    'tax_rate_id' => $line->tax_rate_id,
                    'discount_type' => $line->discount_type->value,
                    'discount_value' => $line->discount_value,
                    'reference' => $line->reference,
                    'unit_label' => $line->unit_label,
                ], $line);
                $changes[] = $change;
            }

            // Bonus lines follow the (re-priced) paid lines and the campaigns still live now.
            foreach ($this->bonus->sync($actor, $draft)['changes'] as $bonusChange) {
                $changes[] = $bonusChange + ['previous_discount' => '0.0000', 'new_discount' => '0.0000', 'line_id' => null];
            }
            // The basket discount follows the re-priced lines and the campaigns live now (threshold, expiry).
            $previousCartName = $draft->cart_promotion_name;
            $cart = $this->cartPromotion->sync($draft->unsetRelation('lines'));
            if ($cart['changed']) {
                $started = Decimal::compare($cart['previous_amount'], '0') <= 0;
                $ended = Decimal::compare($cart['amount'], '0') <= 0;
                $changes[] = [
                    'line_id' => null,
                    'description' => $cart['name'] ?? $draft->cart_promotion_name ?? 'Remise panier',
                    'reason' => $started ? 'cart_started' : ($ended ? 'cart_ended' : 'cart_changed'),
                    'previous_promotion' => $started ? null : $previousCartName,
                    'previous_discount' => $cart['previous_amount'],
                    'new_promotion' => $cart['name'],
                    'new_discount' => $cart['amount'],
                ];
            }
            $newTotal = $changes === [] ? $previousTotal : $this->summary->summary($draft->fresh('lines'))['total'];

            return [
                'changed' => $changes !== [] || Decimal::compare($previousTotal, $newTotal) !== 0,
                'previous_total' => $previousTotal,
                'new_total' => $newTotal,
                'changes' => $changes,
            ];
        });
    }

    /**
     * What would change on this line, or null when it is up to date (or must not be re-priced).
     *
     * @param  Collection<int, Promotion>  $live
     * @return array<string, mixed>|null
     */
    private function staleness(SalesOrder $draft, SalesOrderLine $line, $live, $now): ?array
    {
        $variant = $line->productVariant;
        if ($line->is_bonus || $line->line_type !== SalesOrderLineType::Catalog || ! $variant || $line->tax_unresolved) {
            return null;
        }

        $price = $this->resolver->resolve($variant, $draft->store);
        if ($price['unit_price_ht'] === null) {
            return null;
        }

        // A manual price override (stored unit price differs from the catalogue's) is not promoted.
        $promoted = $line->promotion_id !== null;
        if (! $promoted && Decimal::compare((string) $line->unit_price_excl_tax, (string) $price['unit_price_ht']) !== 0) {
            return null;
        }

        $outcome = $this->engine->price(
            $variant, $draft->store_id ? (int) $draft->store_id : null, $draft->source?->value ?? 'manual',
            (string) $line->quantity, (string) $price['unit_price_ht'], (string) $price['tax_rate_value'], $price, $now, $live,
        );

        $storedDiscount = Decimal::normalize((string) ($line->promotion_discount_amount ?? '0'));
        $sameCampaign = ((int) ($line->promotion_id ?? 0)) === ((int) ($outcome->primary()['promotion_id'] ?? 0));
        if ($sameCampaign && Decimal::compare($storedDiscount, $outcome->discountAmount) === 0) {
            return null;
        }

        $expired = $promoted && ! $live->contains(fn (Promotion $p) => (int) $p->getKey() === (int) $line->promotion_id);

        return [
            'line_id' => (int) $line->getKey(),
            'description' => $line->product_name,
            'reason' => $expired ? 'expired' : ($promoted && $outcome->hasDiscount() ? 'changed' : ($outcome->hasDiscount() ? 'started' : 'ended')),
            'previous_promotion' => $promoted ? $line->promotion_name : null,
            'previous_discount' => $storedDiscount,
            'new_promotion' => $outcome->primary()['name'] ?? null,
            'new_discount' => $outcome->discountAmount,
        ];
    }
}
