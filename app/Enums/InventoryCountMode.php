<?php

namespace App\Enums;

/** INV-01 C1-2: cut-off (operations continue, expected captured at each entry) or frozen (writes in scope refused). */
enum InventoryCountMode: string
{
    case CutOff = 'cut_off';
    case Frozen = 'frozen';
}
