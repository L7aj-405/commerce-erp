<?php

namespace App\Enums;

/** PUR-07: supplier credit note life cycle; allocation state is derived from allocations. */
enum SupplierCreditNoteStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Void = 'void';
}
