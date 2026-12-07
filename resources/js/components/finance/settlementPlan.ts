/*
 * Live validation of a customer settlement (UX-58). Display-only: exact BigInt decimals (scale 4), no floats.
 * RecordCustomerSettlementAction stays the authority and re-checks every limit on the locked rows.
 */
import { formatScaled, parseScaled } from './supplier-invoices/math.ts';

export type PlanOrder = { id: number; remaining: string; currency_code: string };
export type RowProblem = 'invalid' | 'exceeds';
export type PlanProblem = 'amount' | 'rows' | 'overAllocated' | null;

export interface SettlementPlan {
    /** Orders payable by this account: same currency only (an allocation never crosses currencies). */
    eligible: number[];
    amount: string | null;
    allocated: string;
    /** amount - allocated: the advance that would be created; negative when over-allocating; null without a valid amount. */
    advance: string | null;
    /** Open balance of the eligible orders before / after this payment (null "after" while the entry is invalid). */
    before: string;
    after: string | null;
    rows: Record<number, RowProblem>;
    allocations: { sales_order_id: number; amount: string }[];
    problem: PlanProblem;
    createsAdvance: boolean;
}

export function planSettlement(orders: PlanOrder[], currency: string, enteredAmount: string, entries: Record<number, string>): SettlementPlan {
    const eligible = orders.filter((o) => o.currency_code === currency);
    const parsed = parseScaled(enteredAmount);
    const amount = parsed !== null && parsed > 0n ? parsed : null;
    const rows: Record<number, RowProblem> = {};
    const allocations: SettlementPlan['allocations'] = [];
    let allocated = 0n;
    let before = 0n;
    for (const order of eligible) {
        const remaining = parseScaled(order.remaining) ?? 0n;
        before += remaining;
        const entry = (entries[order.id] ?? '').trim();
        if (entry === '') continue;
        const value = parseScaled(entry);
        if (value === null || value < 0n) {
            rows[order.id] = 'invalid';
            continue;
        }
        if (value === 0n) continue;
        if (value > remaining) rows[order.id] = 'exceeds';
        allocated += value;
        allocations.push({ sales_order_id: order.id, amount: formatScaled(value) });
    }
    const problem: PlanProblem = amount === null ? 'amount' : Object.keys(rows).length > 0 ? 'rows' : allocated > amount ? 'overAllocated' : null;

    return {
        eligible: eligible.map((o) => o.id),
        amount: amount === null ? null : formatScaled(amount),
        allocated: formatScaled(allocated),
        advance: amount === null ? null : formatScaled(amount - allocated),
        before: formatScaled(before),
        after: problem === null ? formatScaled(before - allocated) : null,
        rows,
        allocations,
        problem,
        createsAdvance: problem === null && amount !== null && amount > allocated,
    };
}
