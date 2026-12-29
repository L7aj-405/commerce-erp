<?php

namespace App\Enums;

/** PUR-04: supplier quotation status; a correction supersedes, it never rewrites. */
enum SupplierQuotationStatus: string
{
    case Recorded = 'recorded';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Superseded = 'superseded';

    public function isLive(): bool
    {
        return $this === self::Recorded || $this === self::Accepted;
    }
}
