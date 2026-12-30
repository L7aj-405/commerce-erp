<?php

namespace App\Enums;

/**
 * Supplier purchase order (bon de commande fournisseur) lifecycle:
 *
 *   draft → [pending_approval →] ordered → partially_received → received
 *              ↘ cancelled (only while nothing has been received)
 *
 * PUR-03: above the organisation approval threshold a submitted draft waits in pending_approval until another user
 * approves it (→ ordered) or rejects it (→ draft, with the reason kept).
 *
 * The receipt statuses are derived from the lines' received quantities by
 * ReceiveProcurementAction (the canonical receipt of the procurement domain).
 */
enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Ordered = 'ordered';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Brouillon',
            self::PendingApproval => 'En attente d’approbation',
            self::Ordered => 'Commandée',
            self::PartiallyReceived => 'Partiellement réceptionnée',
            self::Received => 'Réceptionnée',
            self::Cancelled => 'Annulée',
        };
    }

    /** Its lines count as quantity committed to the supplier. */
    public function isActive(): bool
    {
        return $this !== self::Cancelled;
    }

    /** Lines, prices and quantities may still be edited. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** Goods may still be received against it. */
    public function isReceivable(): bool
    {
        return in_array($this, [self::Ordered, self::PartiallyReceived], true);
    }
}
