<?php

namespace App\Enums;

/**
 * Promotion mechanics. Each case is only added once its engine, UI and tests ship.
 */
enum PromotionType: string
{
    case Percentage = 'percentage';
    case FixedAmount = 'fixed_amount';
    case FixedPrice = 'fixed_price';
    case QuantityTier = 'quantity_tier';
    /** Buy X get Y: free bonus lines, no price change on the paid line. */
    case BuyXGetY = 'buy_x_get_y';
    /** Basket: a percentage off the eligible lines of the cart, once a minimum purchase is reached. */
    case CartPercentage = 'cart_percentage';
    /** Basket: a fixed amount off the eligible lines of the cart, once a minimum purchase is reached. */
    case CartFixed = 'cart_fixed';

    /** Basket campaigns discount the whole cart (CartPromotionService), never one line's price. */
    public function isCart(): bool
    {
        return $this === self::CartPercentage || $this === self::CartFixed;
    }

    /** Only these types are evaluated by PromotionPricingEngine::price(). */
    public function changesLinePrice(): bool
    {
        return $this !== self::BuyXGetY && ! $this->isCart();
    }
}
