<?php

namespace App\Enums;

enum InventoryMovementType: string
{
    case Opening = 'opening';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case ReservationConsumed = 'reservation_consumed';
    case CustomerReturn = 'customer_return';

    /** Goods received against a supplier special-order (earmarked, never free stock). */
    case SupplierReceipt = 'supplier_receipt';

    /** PUR-05: compensating outbound movement of a reversed supplier receipt. */
    case SupplierReceiptReversal = 'supplier_receipt_reversal';
}
