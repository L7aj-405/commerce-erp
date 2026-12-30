/** Mirrors App\Services\Returns\ReturnableQuantities states. */
export type ReturnState = 'available' | 'all_returned' | 'pending_reception' | 'nothing_returnable';

export function returnStateKey(state: Exclude<ReturnState, 'available'>) {
    return `returns.state.${state}` as const;
}

/** One wording per ReturnPolicyService status, shared by every return screen. */
export function returnPolicyKey(status: string) {
    if (status === 'within_window') return 'returns.authorized' as const;
    if (status === 'disabled') return 'returns.disabled' as const;
    if (status === 'not_fulfilled') return 'returns.notDelivered' as const;
    return 'returns.deadlineExceeded' as const;
}

/** True when at least one line with something left to return has a positive quantity typed in. */
export function hasReturnSelection(
    selected: { sales_order_line_id: number; quantity: string }[],
    lines: { id: number; returnable: string }[],
): boolean {
    return selected.some(
        (row) => Number(row.quantity) > 0 && Number(lines.find((line) => line.id === row.sales_order_line_id)?.returnable ?? 0) > 0,
    );
}

export type InspectionProblem = 'empty' | 'invalid' | 'exceeds' | null;

/**
 * UAT-FIX-03 FIX-09: the inspection decision as typed (comma or dot decimals, at most 4). Compared in ten-thousandths so
 * 0.1 + 0.2 never "exceeds" 0.3. A screen guard only: ReturnConditionStock enforces the same bounds.
 */
export function parseInspection(held: string, release: string, writeOff: string) {
    const units = (value: string): number | null => {
        const text = value.trim().replace(',', '.');
        if (text === '') return 0;
        return /^(\d+(\.\d{0,4})?|\.\d{1,4})$/.test(text) ? Math.round(Number(text) * 10000) : null;
    };
    const available = Math.round(Number(held) * 10000);
    const released = units(release);
    const lost = units(writeOff);
    const decided = (released ?? 0) + (lost ?? 0);
    const problem: InspectionProblem =
        released === null || lost === null ? 'invalid' : decided > available ? 'exceeds' : decided <= 0 ? 'empty' : null;

    return {
        release: String((released ?? 0) / 10000),
        writeOff: String((lost ?? 0) / 10000),
        remaining: String(Math.max(0, available - decided) / 10000),
        problem,
    };
}

/**
 * P-30: how many returned lines choose their own disposition, per disposition. Lines without a choice follow the header
 * default and lines with no quantity are not submitted: neither is counted.
 */
export function lineDispositionSummary(lines: { quantity: string; disposition: string }[]) {
    return ['resalable', 'quarantine', 'damaged', 'no_return']
        .map((disposition) => ({
            disposition,
            count: lines.filter((line) => Number(line.quantity) > 0 && line.disposition === disposition).length,
        }))
        .filter((entry) => entry.count > 0);
}
