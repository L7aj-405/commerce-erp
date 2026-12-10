<?php

namespace App\Enums;

/**
 * Promotion mechanics. Each case is only added once its engine, UI and tests ship —
 * cart-level discounts arrive in a later phase.
 */
enum PromotionType: string
{
    case Percentage = 'percentage';
    case FixedAmount = 'fixed_amount';
    case FixedPrice = 'fixed_price';
    case QuantityTier = 'quantity_tier';
    /** Buy X get Y: free bonus lines, no price change on the paid line. */
    case BuyXGetY = 'buy_x_get_y';
}
