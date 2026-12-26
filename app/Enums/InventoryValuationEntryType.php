<?php

namespace App\Enums;

/** PUR-06: kind of an immutable valuation-ledger entry. */
enum InventoryValuationEntryType: string
{
    /** Legacy stock found when the variant's state is created (L1, unvalued). */
    case Initialisation = 'initialisation';
    case Movement = 'movement';
    case OpeningDeclaration = 'opening_declaration';
    case OpeningReversal = 'opening_reversal';
    case PriceAdjustment = 'price_adjustment';
    case PriceAdjustmentReversal = 'price_adjustment_reversal';
}
