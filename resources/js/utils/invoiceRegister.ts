/**
 * Pure helpers of the Finance invoice register filters and exports (FC-03.1). Presentation only: no amount, status or
 * selection is ever computed here — the server owns the register and every export.
 */

export type RegisterFilters = {
    search: string | null;
    date_type: 'invoice' | 'due';
    date_from: string | null;
    date_to: string | null;
    status: string | null;
};

export const SETTLEMENT_STATUSES = ['paid', 'partial', 'unpaid', 'settled_by_credit_note', 'settled_mixed'] as const;

export type PdfOrientation = 'landscape' | 'portrait';
export type PdfLayout = {
    columns: { key: string; width: number; default: boolean }[];
    pageWidths: Record<PdfOrientation, number>;
    /** Share (%) of the widths a report may print at, in smaller type, when the normal size does not fit. */
    dense?: number;
};

/** The chosen column keys, always in register order and without unknown keys. */
export function orderedColumns(layout: PdfLayout, selected: Iterable<string>): string[] {
    const chosen = new Set(selected);

    return layout.columns.map((column) => column.key).filter((key) => chosen.has(key));
}

/**
 * Whether the chosen columns stay legible on the page, from the same minimum widths the server applies (which may still
 * refuse unusually long values). `tight` warns before the limit is reached.
 */
export function columnFit(layout: PdfLayout, selected: Iterable<string>, orientation: PdfOrientation): { fits: boolean; tight: boolean; fitsLandscape: boolean } {
    const chosen = new Set(selected);
    const picked = layout.columns.filter((column) => chosen.has(column.key));
    const needed = picked.reduce((sum, column) => sum + column.width, 0);
    // The narrowest the report can print the selection.
    const minimum = layout.dense ? picked.reduce((sum, column) => sum + Math.floor((column.width * layout.dense!) / 100), 0) : needed;
    const available = layout.pageWidths[orientation];

    return { fits: minimum <= available, tight: needed > available * 0.9, fitsLandscape: minimum <= layout.pageWidths.landscape };
}

export type DayRange = { from: string; to: string };

/**
 * Two clicks pick an interval: the first sets the start, the second the end (swapped when earlier; the same day twice is a
 * single day). A click on a complete interval starts a new one.
 */
export function pickDay(draft: DayRange, day: string): DayRange {
    if (!draft.from || draft.to) return { from: day, to: '' };

    return day < draft.from ? { from: day, to: draft.from } : { from: draft.from, to: day };
}

/** `2026-11-05` → `05/11/2026` (a calendar day: no time zone involved). */
export function displayDay(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

export function rangeText(from: string | null, to: string | null): string {
    if (from && to) return `${displayDay(from)} — ${displayDay(to)}`;
    if (from) return `${displayDay(from)} — …`;

    return to ? `… — ${displayDay(to)}` : '';
}

/** First and last day of a `YYYY-MM` month. */
export function monthBounds(month: string): DayRange {
    const [year, m] = month.split('-').map(Number);
    const last = new Date(Date.UTC(year!, m!, 0)).getUTCDate();

    return { from: `${month}-01`, to: `${month}-${String(last).padStart(2, '0')}` };
}

/**
 * The additional filters as query parameters (defaults omitted). When the issuance month changes, an invoice-date interval
 * belongs to the previous month and is dropped; a due-date interval is independent and kept.
 */
export function filterParams(filters: RegisterFilters, monthChanged = false): Record<string, string> {
    const keepRange = !(monthChanged && filters.date_type === 'invoice');
    const entries: [string, string | null][] = [
        ['search', filters.search],
        ['date_type', filters.date_type === 'due' ? 'due' : null],
        ['date_from', keepRange ? filters.date_from : null],
        ['date_to', keepRange ? filters.date_to : null],
        ['status', filters.status],
    ];

    return Object.fromEntries(entries.filter((entry): entry is [string, string] => Boolean(entry[1])));
}

/** The query of an export: exactly the scope the page displays. */
export function exportQuery(month: string, storeId: number | null, filters: RegisterFilters): URLSearchParams {
    return new URLSearchParams({ month, ...(storeId ? { store_id: String(storeId) } : {}), ...filterParams(filters) });
}

/** The server-chosen filename of a download, or the fallback. Path separators are never accepted. */
export function downloadName(disposition: string | null, fallback: string): string {
    const match = /filename="?([^";]+)"?/iu.exec(disposition ?? '');
    const name = match?.[1]?.trim();

    return name && !/[/\\]/u.test(name) ? name : fallback;
}
