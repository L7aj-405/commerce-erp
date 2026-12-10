<?php

namespace App\Services\Promotions;

use App\Support\Decimal;

/**
 * The result of pricing ONE line against the live promotions. Immutable.
 *
 * `baseUnitExclTax` is the line's original unit price (HT). It differs from the price the caller
 * passed in only when a "best offer" campaign replaces an imported promotion, in which case the
 * base becomes the regular catalogue price so the discount is shown against the true original.
 */
final class PromotionOutcome
{
    /**
     * @param  list<array<string, mixed>>  $applied
     * @param  list<array<string, mixed>>  $excluded
     */
    public function __construct(
        public readonly string $baseUnitExclTax,
        public readonly string $discountAmount,
        public readonly string $netUnitExclTax,
        public readonly array $applied,
        public readonly array $excluded,
        public readonly bool $replacedImported,
        public readonly string $evaluatedAt,
    ) {}

    public static function none(string $unitExclTax, string $evaluatedAt): self
    {
        return new self($unitExclTax, '0.0000', $unitExclTax, [], [], false, $evaluatedAt);
    }

    /** Rebuilds an outcome from a stored snapshot (a Devis line carried to its order). */
    public static function fromSnapshot(array $snapshot): self
    {
        return new self(
            (string) $snapshot['base_unit_excl_tax'],
            (string) $snapshot['discount_amount'],
            (string) $snapshot['net_unit_excl_tax'],
            $snapshot['applied'] ?? [],
            $snapshot['excluded'] ?? [],
            (bool) ($snapshot['replaced_imported_promotion'] ?? false),
            (string) ($snapshot['evaluated_at'] ?? ''),
        );
    }

    public function hasDiscount(): bool
    {
        return Decimal::compare($this->discountAmount, '0.0000') > 0;
    }

    /** The applied campaign that gave the largest discount; what the line is labelled with. */
    public function primary(): ?array
    {
        $best = null;
        foreach ($this->applied as $item) {
            if ($best === null || Decimal::compare($item['discount_amount'], $best['discount_amount']) > 0) {
                $best = $item;
            }
        }

        return $best;
    }

    /** The immutable record stored on the document line. */
    public function snapshot(): array
    {
        return [
            'version' => 1,
            'evaluated_at' => $this->evaluatedAt,
            'base_unit_excl_tax' => $this->baseUnitExclTax,
            'discount_amount' => $this->discountAmount,
            'net_unit_excl_tax' => $this->netUnitExclTax,
            'replaced_imported_promotion' => $this->replacedImported,
            'applied' => $this->applied,
            'excluded' => $this->excluded,
        ];
    }
}
