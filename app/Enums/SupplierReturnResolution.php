<?php

namespace App\Enums;

/** PUR-07 P7-1: credit (PO line stays received, a credit note is expected) or replacement (PO line reopened). */
enum SupplierReturnResolution: string
{
    case Credit = 'credit';
    case Replacement = 'replacement';
}
