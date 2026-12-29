<?php

namespace App\Enums;

enum InventoryCountLineStatus: string
{
    case Pending = 'pending';
    case Counted = 'counted';
    case RecountRequested = 'recount_requested';
    case Approved = 'approved';
    case Posted = 'posted';
}
