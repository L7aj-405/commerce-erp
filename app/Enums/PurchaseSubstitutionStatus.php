<?php

namespace App\Enums;

/** PUR-05: decision on a substitute article proposed for a purchase-order line. */
enum PurchaseSubstitutionStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
