<?php

namespace App\Enums;

/** PUR-04: supplier consultation (RFQ) life cycle. */
enum SupplierConsultationStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return $this === self::Draft || $this === self::Sent;
    }
}
