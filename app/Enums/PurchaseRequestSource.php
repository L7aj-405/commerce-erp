<?php

namespace App\Enums;

/** PUR-03: where non-sales purchase demand comes from. */
enum PurchaseRequestSource: string
{
    case Manual = 'manual';
    case Reorder = 'reorder';
    case OutOfStock = 'out_of_stock';
}
