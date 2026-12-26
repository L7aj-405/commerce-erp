<?php

namespace App\Enums;

/** PUR-07: supplier return (RF-) life cycle. */
enum SupplierReturnStatus: string
{
    case Draft = 'draft';
    case Shipped = 'shipped';
    case Cancelled = 'cancelled';
}
