// Display/prefill only: the sourcing gate and the request default are decided server-side.

/** Shortage not yet covered by confirmed quantities, never negative. */
export function remainingToCover(shortage: string, covered: string): number {
    return Math.max(0, Math.round((Number(shortage) - Number(covered)) * 10000) / 10000);
}

/**
 * Same default as SupplierAvailabilityRequestRules: the remainder, or the whole shortage when partial
 * answers already add up to it (a full confirmation is still needed and zero cannot be requested).
 */
export function defaultRequestQuantity(shortage: string, covered: string): string {
    const remaining = remainingToCover(shortage, covered);

    return remaining > 0 ? String(remaining) : shortage;
}
