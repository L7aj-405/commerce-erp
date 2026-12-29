<?php

namespace App\Enums;

/** PUR-03: a purchase request (demande d'achat) is open until every line is converted into a purchase order, or cancelled. */
enum PurchaseRequestStatus: string
{
    case Open = 'open';
    case Converted = 'converted';
    case Cancelled = 'cancelled';
}
