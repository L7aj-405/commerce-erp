/**
 * Pure helpers of the unbilled sales register (FC-03.2). Presentation only: no amount, status, category or selection is
 * ever computed here — the server owns the register and every export.
 */

export const UNBILLED_CATEGORIES = ['finalized', 'to_collect', 'to_finalize', 'all'] as const;
export const UNBILLED_PAYMENTS = ['unpaid', 'partial', 'paid', 'fully_returned', 'zero_value'] as const;
export const UNBILLED_DELIVERIES = ['not_delivered', 'partial', 'in_transit', 'delivered', 'direct', 'unknown'] as const;
export const UNBILLED_DATE_TYPES = ['sale', 'delivery', 'settlement'] as const;
export const UNBILLED_AGES = ['0_7', '8_15', '16_30', '31_plus'] as const;

export type UnbilledFilters = {
    period: 'month' | 'all';
    category: (typeof UNBILLED_CATEGORIES)[number];
    search: string | null;
    payment: (typeof UNBILLED_PAYMENTS)[number] | null;
    delivery: (typeof UNBILLED_DELIVERIES)[number] | null;
    date_type: (typeof UNBILLED_DATE_TYPES)[number];
    date_from: string | null;
    date_to: string | null;
    age: (typeof UNBILLED_AGES)[number] | null;
};

/**
 * The register filters as `u_` query parameters, defaults omitted, so they never collide with the invoice filters of the
 * same page. A sale-date interval inside a monthly scope belongs to that month: it is dropped when the month changes.
 */
export function unbilledParams(filters: UnbilledFilters, monthChanged = false): Record<string, string> {
    const keepRange = !(monthChanged && filters.date_type === 'sale' && filters.period === 'month');
    const entries: [string, string | null][] = [
        ['u_period', filters.period === 'all' ? 'all' : null],
        ['u_category', filters.category === 'finalized' ? null : filters.category],
        ['u_search', filters.search],
        ['u_payment', filters.payment],
        ['u_delivery', filters.delivery],
        ['u_date_type', filters.date_type === 'sale' ? null : filters.date_type],
        ['u_date_from', keepRange ? filters.date_from : null],
        ['u_date_to', keepRange ? filters.date_to : null],
        ['u_age', filters.age],
    ];

    return Object.fromEntries(entries.filter((entry): entry is [string, string] => Boolean(entry[1])));
}

/** Whether anything narrows the register beyond its category. */
export function unbilledNarrowed(filters: UnbilledFilters): boolean {
    return Object.keys(unbilledParams(filters)).some((key) => key !== 'u_category' && key !== 'u_date_type');
}

/** The query of an export: exactly the scope the page displays. */
export function unbilledExportQuery(month: string, storeId: number | null, filters: UnbilledFilters): URLSearchParams {
    return new URLSearchParams({ month, ...(storeId ? { store_id: String(storeId) } : {}), ...unbilledParams(filters) });
}
