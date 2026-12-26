<?php

namespace App\Enums;

/** INV-01: count session lifecycle draft → counting → review → approved → posted → closed | cancelled. */
enum InventoryCountStatus: string
{
    case Draft = 'draft';
    case Counting = 'counting';
    case Review = 'review';
    case Approved = 'approved';
    case Posted = 'posted';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    /** Posted, closed and cancelled sessions are immutable (D-C7e). */
    public function isFinal(): bool
    {
        return in_array($this, [self::Posted, self::Closed, self::Cancelled], true);
    }

    /** States whose frozen-mode marker is set on the balances in scope. */
    public function holdsFreeze(): bool
    {
        return in_array($this, [self::Counting, self::Review, self::Approved], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Brouillon',
            self::Counting => 'Comptage',
            self::Review => 'Revue des écarts',
            self::Approved => 'Approuvé',
            self::Posted => 'Comptabilisé',
            self::Closed => 'Clôturé',
            self::Cancelled => 'Annulé',
        };
    }
}
