<?php

namespace App\Enums;

/**
 * What a campaign does with a product that already benefits from a promotion
 * (an imported WooCommerce promotion or another live campaign).
 */
enum PromotionConflictMode: string
{
    /** Default: the already-promoted product is left alone. */
    case ExcludeExisting = 'exclude_existing';
    /** The discount stacks on top of the price already reduced. */
    case Cumulative = 'cumulative';
    /** Whichever offer gives the customer the lowest price wins; they never stack. */
    case BestOffer = 'best_offer';
}
