<?php

namespace App\Services\Inventory\Valuation;

use App\Models\PurchaseOrderLine;

/**
 * PUR-06: how a movement is valued (§2.3 of the PUR-06 specification). Built by each movement writer and handed to
 * InventoryCostEngine::recordMovement(); the engine alone turns it into a ledger entry.
 */
final class CostBasis
{
    public const PURCHASE = 'purchase';

    public const AVERAGE = 'average';

    public const DECLARED = 'declared';

    public const REVERSAL = 'reversal';

    public const UNVALUED = 'unvalued';

    private function __construct(
        public readonly string $kind,
        public readonly ?PurchaseOrderLine $purchaseOrderLine = null,
        public readonly ?string $unitCost = null,
        public readonly bool $zeroDeclared = false,
        public readonly ?string $unvaluedReason = null,
    ) {}

    /** Inbound purchase at the PO line net price and rate snapshot; no line → unvalued (missing_price). */
    public static function purchase(?PurchaseOrderLine $line): self
    {
        return $line === null ? self::unvalued('missing_price') : new self(self::PURCHASE, $line);
    }

    /** Inbound or outbound at the current weighted average (P6-1, P6-2). */
    public static function average(): self
    {
        return new self(self::AVERAGE);
    }

    /** Opening stock with an explicitly declared unit cost; null → unvalued legacy (D-C4). Zero only when declared. */
    public static function declared(?string $unitCost, bool $zeroDeclared = false): self
    {
        if ($unitCost === null || $unitCost === '') {
            return self::unvalued('legacy');
        }

        return new self(self::DECLARED, unitCost: $unitCost, zeroDeclared: $zeroDeclared);
    }

    /** Outbound reversal of a purchase receipt: at the average, variance against the line's receipt cost (D-C3). */
    public static function reversalOf(?PurchaseOrderLine $line): self
    {
        return new self(self::REVERSAL, $line);
    }

    public static function unvalued(string $reason): self
    {
        return new self(self::UNVALUED, unvaluedReason: $reason);
    }
}
