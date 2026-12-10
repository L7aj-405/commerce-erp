<?php

namespace App\Services\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\SalesOrderDiscountType;
use App\Enums\SalesOrderLineType;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\ProductPriceResolver;
use App\Services\SalesLineCalculator;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Basket-level promotions: a percentage or a fixed amount off the eligible lines of a POS cart once a
 * minimum purchase is reached.
 *
 * The cart's earned discount is a pure function of its lines and the campaigns live NOW, recomputed
 * (under the order lock) on every line change and again at checkout, then stored on the draft as
 * `cart_promotion_*` — including the campaigns and the eligible lines, so allocation, display and the
 * immutable snapshot all read one source. It is allocated over the eligible lines before tax
 * (PosDraftCheckoutCalculator), so HT, VAT and TTC stay consistent and a return refunds each line's
 * share of it.
 *
 * Stacking is the campaign's conflict mode:
 *   exclude_existing  skips lines that already carry a price promotion (campaign or imported) and is
 *                     skipped itself when another basket campaign already applied (default)
 *   cumulative        takes the lines as they stand, on top of whatever applied before
 * "Best offer" is not offered for baskets (rejected by the admin form): a basket discount does not
 * replace a line price, so there is nothing to compare.
 */
class CartPromotionService
{
    public function __construct(
        private readonly PromotionPricingEngine $engine,
        private readonly ProductPriceResolver $resolver,
        private readonly SalesLineCalculator $lineCalculator,
    ) {}

    /**
     * Recomputes and stores the draft's basket discount.
     *
     * @return array{changed: bool, previous_amount: string, amount: string, name: string|null}
     */
    public function sync(SalesOrder $order): array
    {
        $previous = Decimal::normalize((string) ($order->cart_promotion_amount ?? '0'));
        if ($order->status !== SalesOrderStatus::Draft || $order->source !== SalesOrderSource::Pos
            || (($order->cart_promotion_snapshot['baked'] ?? false) === true)) {
            return ['changed' => false, 'previous_amount' => $previous, 'amount' => $previous, 'name' => $order->cart_promotion_name];
        }

        $plan = $this->plan($order);
        $amount = $plan['amount'];
        $changed = Decimal::compare($previous, $amount) !== 0
            || ($order->cart_promotion_snapshot['campaigns'] ?? null) !== ($plan['snapshot']['campaigns'] ?? null)
            || ($order->cart_promotion_snapshot['pending'] ?? null) !== ($plan['snapshot']['pending'] ?? null);

        if ($changed) {
            $order->cart_promotion_id = $plan['primary_id'];
            $order->cart_promotion_name = $plan['name'];
            $order->cart_promotion_amount = $amount;
            $order->cart_promotion_snapshot = $plan['snapshot'];
            $order->save();
        }

        return ['changed' => Decimal::compare($previous, $amount) !== 0, 'previous_amount' => $previous, 'amount' => $amount, 'name' => $plan['name']];
    }

    /**
     * @return array{amount: string, name: string|null, primary_id: int|null, snapshot: array<string, mixed>|null}
     */
    public function plan(SalesOrder $order, ?CarbonInterface $now = null): array
    {
        $now = $now ?? now();
        $order->loadMissing(['lines.productVariant.product', 'store']);
        $storeId = $order->store_id ? (int) $order->store_id : null;
        $channel = $order->source?->value ?? 'pos';

        /** @var Collection<int, Promotion> $campaigns */
        $campaigns = $this->engine->livePromotions((int) $order->organization_id, $now)
            ->filter(fn (Promotion $p) => $p->type->isCart() && $this->engine->appliesInContext($p, $storeId, $channel))
            ->sortBy([['activated_at', 'asc'], ['id', 'asc']])
            ->values();

        $lines = $order->lines->filter(fn (SalesOrderLine $line) => ! $line->is_bonus
            && $line->reference !== '__POS_SHIPPING__'
            && Decimal::compare((string) $line->taxable_amount, '0.0000') > 0)->values();

        if ($campaigns->isEmpty() || $lines->isEmpty()) {
            return ['amount' => '0.0000', 'name' => null, 'primary_id' => null, 'snapshot' => null];
        }

        $promoted = $lines->mapWithKeys(fn (SalesOrderLine $line) => [(int) $line->getKey() => $this->isPromoted($line, $order)])->all();
        $taken = $lines->mapWithKeys(fn (SalesOrderLine $line) => [(int) $line->getKey() => '0.0000'])->all();
        $applied = [];
        $excluded = [];
        $pending = null;

        foreach ($campaigns as $campaign) {
            $exclusive = $campaign->conflict_mode === PromotionConflictMode::ExcludeExisting;
            if ($exclusive && $applied !== []) {
                $excluded[] = $this->entry($campaign, 'existing_campaign');

                continue;
            }

            $eligible = $lines->filter(fn (SalesOrderLine $line) => $this->lineEligible($campaign, $line, $storeId, $channel)
                && ! ($exclusive && $promoted[(int) $line->getKey()]))->values();
            if ($eligible->isEmpty()) {
                $excluded[] = $this->entry($campaign, 'no_eligible_line');

                continue;
            }

            [$baseExcl, $baseIncl] = $this->bases($eligible, $taken);
            $minimum = Decimal::normalize((string) ($campaign->conditions['min_purchase'] ?? '0'));
            if (Decimal::compare($baseIncl, $minimum) < 0) {
                $excluded[] = $this->entry($campaign, 'minimum_not_reached') + ['min_purchase' => $minimum, 'missing_incl_tax' => Decimal::subtract($minimum, $baseIncl)];
                $pending ??= ['promotion_id' => (int) $campaign->getKey(), 'name' => $campaign->name, 'min_purchase' => $minimum, 'missing_incl_tax' => Decimal::subtract($minimum, $baseIncl)];

                continue;
            }

            $amount = $this->amountFor($campaign, $baseExcl, $baseIncl);
            if (Decimal::compare($amount, '0.0000') <= 0) {
                continue;
            }

            $shares = DiscountAllocator::allocate(
                $eligible->map(fn (SalesOrderLine $line) => Decimal::subtract((string) $line->taxable_amount, $taken[(int) $line->getKey()]))->all(),
                $amount,
            );
            if ($campaign->type->value === 'cart_fixed' && $campaign->amount_basis === 'ttc') {
                $shares = $this->exactTtc($eligible->values(), $taken, $shares, $baseIncl, Decimal::normalize((string) $campaign->value));
            }
            foreach ($eligible->values() as $i => $line) {
                $taken[(int) $line->getKey()] = Decimal::add($taken[(int) $line->getKey()], $shares[$i]);
            }
            $applied[] = [
                'promotion_id' => (int) $campaign->getKey(),
                'name' => $campaign->name,
                'type' => $campaign->type->value,
                'value' => Decimal::normalize((string) $campaign->value),
                'amount_basis' => $campaign->amount_basis,
                'conflict_mode' => $campaign->conflict_mode->value,
                'min_purchase' => $minimum,
                'amount' => Decimal::normalize(array_reduce($shares, fn (string $c, string $s) => Decimal::add($c, $s), '0.0000')),
                'line_ids' => $eligible->map(fn (SalesOrderLine $line) => (int) $line->getKey())->all(),
                // The exact HT share of each eligible line: the calculator and the invoice read these, never recompute.
                'shares' => $eligible->values()->mapWithKeys(fn (SalesOrderLine $line, int $i) => [(string) $line->getKey() => $shares[$i]])->all(),
            ];
        }

        $total = array_reduce($applied, fn (string $carry, array $a) => Decimal::add($carry, $a['amount']), '0.0000');
        if ($applied === [] && $pending === null) {
            return ['amount' => '0.0000', 'name' => null, 'primary_id' => null, 'snapshot' => null];
        }

        return [
            'amount' => $total,
            'name' => $applied === [] ? null : mb_substr(implode(' + ', array_column($applied, 'name')), 0, 200),
            'primary_id' => $applied === [] ? null : $applied[0]['promotion_id'],
            'snapshot' => [
                'version' => 1,
                'kind' => 'cart',
                'evaluated_at' => $now->toIso8601String(),
                'campaigns' => $applied,
                'excluded' => $excluded,
                'pending' => $pending,
                'baked' => false,
            ],
        ];
    }

    /**
     * "50 DH off" must take exactly 50.00 off the TTC total. Per-line VAT is rounded to 4 decimals, so the
     * blended HT conversion can leave the cart a few ten-thousandths away from the target; nudge the share of
     * the line with the most room until the cart total matches, so checkout never leaves a sub-cent balance.
     *
     * @param  Collection<int, SalesOrderLine>  $eligible
     * @param  array<int, string>  $taken
     * @param  list<string>  $shares
     * @return list<string>
     */
    private function exactTtc(Collection $eligible, array $taken, array $shares, string $baseIncl, string $fixed): array
    {
        $take = Decimal::compare($fixed, $baseIncl) > 0 ? $baseIncl : $fixed;
        $target = Decimal::subtract($baseIncl, $take);
        $totals = [];
        foreach ($eligible as $i => $line) {
            $totals[$i] = $this->lineTotal($line, Decimal::add($taken[(int) $line->getKey()], $shares[$i]));
        }
        for ($attempt = 0; $attempt < 24; $attempt++) {
            $now = array_reduce($totals, fn (string $c, string $v) => Decimal::add($c, $v), '0.0000');
            $delta = Decimal::subtract($now, $target);
            if (Decimal::compare($delta, '0.0000') === 0) {
                break;
            }
            $step = Decimal::compare($delta, '0.0000') > 0 ? '0.0001' : '-0.0001';
            // Try the nudge on every line and keep the one that lands closest to the target.
            $best = null;
            foreach ($eligible as $i => $line) {
                $candidate = Decimal::add($shares[$i], $step);
                $limit = Decimal::subtract((string) $line->taxable_amount, $taken[(int) $line->getKey()]);
                if (Decimal::compare($candidate, '0.0000') < 0 || Decimal::compare($candidate, $limit) > 0) {
                    continue;
                }
                $total = $this->lineTotal($line, Decimal::add($taken[(int) $line->getKey()], $candidate));
                $remaining = Decimal::subtract(Decimal::add(Decimal::subtract($now, $totals[$i]), $total), $target);
                $distance = ltrim($remaining, '-');
                if ($best === null || Decimal::compare($distance, $best['distance']) < 0) {
                    $best = ['i' => $i, 'share' => $candidate, 'total' => $total, 'distance' => $distance];
                }
            }
            if ($best === null || Decimal::compare($best['distance'], ltrim($delta, '-')) >= 0) {
                break;
            }
            $shares[$best['i']] = $best['share'];
            $totals[$best['i']] = $best['total'];
        }

        return $shares;
    }

    /** The line's TTC total once `$extra` HT more has been taken off it (same maths as the checkout bake). */
    private function lineTotal(SalesOrderLine $line, string $extra): string
    {
        $promotion = Decimal::normalize((string) ($line->promotion_discount_amount ?? '0'));
        $discount = Decimal::add((string) $line->discount_amount, $extra);
        if (Decimal::compare($discount, (string) $line->subtotal_excl_tax) > 0) {
            $discount = (string) $line->subtotal_excl_tax;
        }

        return $this->lineCalculator->calculate(
            $line->quantity, $line->unit_price_excl_tax, $line->tax_rate, SalesOrderDiscountType::Fixed,
            Decimal::subtract($discount, $promotion), true, $promotion,
        )['total_incl_tax'];
    }

    /** A line already discounted by a price campaign or an imported (WooCommerce) promotion. */
    private function isPromoted(SalesOrderLine $line, SalesOrder $order): bool
    {
        if ($line->promotion_id !== null && Decimal::compare((string) ($line->promotion_discount_amount ?? '0'), '0') > 0) {
            return true;
        }
        $variant = $line->productVariant;
        if (! $variant || $line->line_type !== SalesOrderLineType::Catalog) {
            return false;
        }

        return $this->resolver->importedPromotion($variant, $this->resolver->resolve($variant, $order->store)) !== null;
    }

    private function lineEligible(Promotion $campaign, SalesOrderLine $line, ?int $storeId, string $channel): bool
    {
        $variant = $line->productVariant;
        if (! $variant) {
            // Custom lines (no catalogue article) only belong to a campaign that targets the whole catalogue.
            return (bool) $campaign->applies_to_all;
        }

        return $this->engine->eligible($campaign, $variant, $storeId, $channel);
    }

    /**
     * What the eligible lines still hold, HT and TTC, after the basket campaigns already applied.
     *
     * @param  Collection<int, SalesOrderLine>  $eligible
     * @param  array<int, string>  $taken
     * @return array{0: string, 1: string}
     */
    private function bases(Collection $eligible, array $taken): array
    {
        $excl = '0.0000';
        $incl = '0.0000';
        foreach ($eligible as $line) {
            $left = Decimal::subtract((string) $line->taxable_amount, $taken[(int) $line->getKey()]);
            $excl = Decimal::add($excl, $left);
            $incl = Decimal::add($incl, Decimal::add($left, Decimal::percentage($left, (string) $line->tax_rate)));
        }

        return [$excl, $incl];
    }

    /** HT amount of the campaign over a base, never more than the base. */
    private function amountFor(Promotion $campaign, string $baseExcl, string $baseIncl): string
    {
        $value = Decimal::normalize((string) $campaign->value);
        if ($campaign->type->value === 'cart_percentage') {
            $amount = Decimal::percentage($baseExcl, Decimal::compare($value, '100.0000') > 0 ? '100.0000' : $value);
        } else {
            // A TTC amount is converted with the blended rate of the eligible lines.
            $amount = $campaign->amount_basis === 'ttc' && Decimal::compare($baseIncl, '0.0000') > 0
                ? Decimal::divide(Decimal::multiply($value, $baseExcl), $baseIncl, 4)
                : $value;
        }

        return Decimal::compare($amount, $baseExcl) > 0 ? $baseExcl : $amount;
    }

    /** @return array<string, mixed> */
    private function entry(Promotion $campaign, string $reason): array
    {
        return ['promotion_id' => (int) $campaign->getKey(), 'name' => $campaign->name, 'reason' => $reason];
    }
}
