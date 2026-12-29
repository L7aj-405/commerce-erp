<?php

namespace App\Enums;

/** PUR-06: opening valuation (VO-) life cycle: draft → approved (posted) | cancelled; approved → reversed. */
enum InventoryOpeningValuationStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Reversed = 'reversed';
    case Cancelled = 'cancelled';
}
