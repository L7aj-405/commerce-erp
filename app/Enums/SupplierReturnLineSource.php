<?php

namespace App\Enums;

/** PUR-07: where returned goods leave from: sellable stock or supplier quarantine. */
enum SupplierReturnLineSource: string
{
    case Stock = 'stock';
    case Quarantine = 'quarantine';
}
