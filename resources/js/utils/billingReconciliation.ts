type Measures = { ht: string; tva: string; ttc: string };
export type GapEntry = { id: string; side: 'gross' | 'credit'; kind: 'doc' | 'lines'; measure: 'ht' | 'tva' | 'ttc'; amount: number };

/**
 * UX-21 — every NON-ZERO discrepancy of the reconciliation, per side (gross invoicing / credit notes) and per measure. Sides are
 * checked independently: opposite gaps on invoices and on credit notes never cancel each other inside the net figure.
 * `doc` = HT + TVA ≠ TTC on the stored documents; `lines` = document total ≠ sum of its lines for that measure.
 */
export function reconciliationGaps(data: {
    gross: { gap: string };
    credit_notes: { gap: string };
    lines_gap_sides: { gross: Measures; credit_notes: Measures };
}): GapEntry[] {
    const out: GapEntry[] = [];
    const sides = [
        ['gross', data.gross.gap, data.lines_gap_sides.gross],
        ['credit', data.credit_notes.gap, data.lines_gap_sides.credit_notes],
    ] as const;
    for (const [side, docGap, lines] of sides) {
        if (Number(docGap) !== 0) {
            out.push({ id: `${side}-doc`, side, kind: 'doc', measure: 'ttc', amount: Number(docGap) });
        }
        for (const measure of ['ht', 'tva', 'ttc'] as const) {
            if (Number(lines[measure]) !== 0) {
                out.push({ id: `${side}-lines-${measure}`, side, kind: 'lines', measure, amount: Number(lines[measure]) });
            }
        }
    }

    return out;
}
