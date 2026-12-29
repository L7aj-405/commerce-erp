<?php

namespace App\Enums;

/** PUR-05: goods-receipt (BR) life cycle. */
enum GoodsReceiptStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Reversed = 'reversed';
}
