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

    /** PUR-07: rebate of an approved supplier credit note on a PO line (negative price difference, D-C2). */
    case CreditAdjustment = 'credit_adjustment';
    case CreditAdjustmentReversal = 'credit_adjustment_reversal';
}
