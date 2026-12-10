<?php

namespace App\Enums;

/**
 * Promotion mechanics. Each case is only added once its engine, UI and tests ship —
 * Buy X get Y, bonus products and cart-level discounts arrive in later phases.
 */
enum PromotionType: string
{
    case Percentage = 'percentage';
    case FixedAmount = 'fixed_amount';
    case FixedPrice = 'fixed_price';
    case QuantityTier = 'quantity_tier';
}
