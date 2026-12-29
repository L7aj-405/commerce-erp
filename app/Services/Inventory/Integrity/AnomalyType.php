<?php

namespace App\Services\Inventory\Integrity;

/**
 * What the Inventory Integrity Center can detect. Only reserved balances above
 * their holds and proven orphan reservations have a safe correction; everything
 * else is reported for investigation.
 */
enum AnomalyType: string
{
    case ReservedWithoutHolds = 'reserved_without_holds';
    case ReservedMismatch = 'reserved_mismatch';
    case OrphanReservation = 'orphan_reservation';
    case ClosedOrderReservation = 'closed_order_reservation';
    case UnverifiedReservation = 'unverified_reservation';
    case OpenOrderMissingHold = 'open_order_missing_hold';
    case HoldWithoutBalance = 'hold_without_balance';
    case ReturnWithoutMovement = 'return_without_movement';
    case DuplicateMovement = 'duplicate_movement';
    case LedgerMismatch = 'ledger_mismatch';
    case MovementChainBreak = 'movement_chain_break';
    case ImpossibleQuantity = 'impossible_quantity';

    /** @return list<string> the anomalies that concern what is held on a product */
    public static function reservationTypes(): array
    {
        return array_column([
            self::ReservedWithoutHolds, self::ReservedMismatch, self::OrphanReservation, self::ClosedOrderReservation,
            self::UnverifiedReservation, self::OpenOrderMissingHold, self::HoldWithoutBalance, self::ImpossibleQuantity,
        ], 'value');
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
