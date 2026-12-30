<?php

namespace App\Enums;

/** PUR-07 P7-3: return (returned goods), price (rebate on a PO line, revalues stock) or other (charge, never valued). */
enum SupplierCreditNoteLineKind: string
{
    case Return = 'return';
    case Price = 'price';
    case Other = 'other';
}
