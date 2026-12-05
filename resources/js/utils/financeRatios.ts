// Pure presentation ratios for financial visuals (no JSX: unit-tested by tests/Frontend/finance-ratios.test.ts).
// Inputs are authoritative decimal strings; null/undefined = unavailable or restricted and is never treated as zero.

export const num = (value: string | null | undefined): number | null => (value === null || value === undefined || value === '' || Number.isNaN(Number(value)) ? null : Number(value));

/** Percentage (0–100, 1 decimal) of part/whole, or null when the relationship is not a valid share. */
export function validShare(part: string | null | undefined, whole: string | null | undefined): number | null {
    const p = num(part);
    const w = num(whole);
    if (p === null || w === null || w <= 0 || p < 0 || p > w) return null;
    return Math.round((p / w) * 1000) / 10;
}

/** True when the parts add up exactly (to the cent) to the whole: the only case where a composition bar is honest. */
export function partsEqualWhole(parts: (string | null | undefined)[], whole: string | null | undefined): boolean {
    const w = num(whole);
    if (w === null || parts.some((p) => num(p) === null)) return false;
    const sum = parts.reduce<number>((acc, p) => acc + (num(p) ?? 0), 0);
    return Math.abs(sum - w) < 0.005;
}

