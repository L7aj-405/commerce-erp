<?php

namespace App\Enums;

/** Stored lifecycle. "Scheduled" and "expired" are derived from the dates (see Promotion::lifecycle()). */
enum PromotionStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Paused = 'paused';
    case Archived = 'archived';
}
