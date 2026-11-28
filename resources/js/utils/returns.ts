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
