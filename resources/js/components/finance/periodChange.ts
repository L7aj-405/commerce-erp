/** Percentage change against a positive previous value; null when there is no meaningful base. Display only. */
export function periodChange(current: string, previous: string): number | null {
    const now = Number(current);
    const before = Number(previous);
    if (!Number.isFinite(now) || !Number.isFinite(before) || before <= 0) return null;
    return Math.round(((now - before) / before) * 1000) / 10;
}
