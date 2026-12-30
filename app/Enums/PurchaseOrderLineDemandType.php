<?php

namespace App\Enums;

/**
 * PUR-03 (P-02): why a purchase-order line is bought.
 *
 * - sales_order: for one sales order line through its requirement (the historical path; receipt reserves for the order);
 * - stock: free stock (manual, reorder proposal or out-of-stock request); receipt reserves nothing;
 * - new_product: a draft variant created for this line; receivable only once the variant is validated, then like stock.
 */
enum PurchaseOrderLineDemandType: string
{
    case SalesOrder = 'sales_order';
    case Stock = 'stock';
    case NewProduct = 'new_product';

    public function label(): string
    {
        return match ($this) {
            self::SalesOrder => 'Commande client',
            self::Stock => 'Stock',
            self::NewProduct => 'Nouvel article',
        };
    }

    /** A receipt for this line reserves the goods for a sales order. */
    public function reserves(): bool
    {
        return $this === self::SalesOrder;
    }
}
