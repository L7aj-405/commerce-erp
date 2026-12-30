import { Button } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

export type InvoiceQuantityRow = {
    sales_order_line_id: number;
    description: string;
    ordered: string;
    delivered: string;
    returned: string;
    invoiced: string;
    credited: string;
    available: string;
};

type Props = {
    orderId: number;
    customerId: number | null;
    rows: InvoiceQuantityRow[];
    modes: { partial: boolean; consolidated: boolean; source: string };
    deliveryNotes: { id: number; delivery_note_number: string | null; status: string }[];
    /** UAT-FIX-01: per issued note, delivered / invoiced through it / still invoiceable (server ledger, bounded by the order line). */
    noteInvoicing?: Record<number, { delivered: string; invoiced: string; remaining: string }>;
    canCreate: boolean;
    /** UAT-FIX-03 FIX-08: why the server would refuse a partial draft now (open exchange, invoicing timing). */
    blockedReason?: string | null;
};

const qty = (value: string) => String(Number(value));

/** CP-04: invoice what was delivered and not yet invoiced, by quantity or from issued delivery notes (server-side ledger). */
export default function PartialInvoicePanel({ orderId, customerId, rows, modes, deliveryNotes, noteInvoicing, canCreate, blockedReason }: Props) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [mode, setMode] = useState<'quantities' | 'delivery_notes'>('quantities');
    const [values, setValues] = useState<Record<number, string>>(() => Object.fromEntries(rows.map((r) => [r.sales_order_line_id, Number(r.available) > 0 ? qty(r.available) : '0'])));
    const [notes, setNotes] = useState<number[]>([]);
    const [processing, setProcessing] = useState(false);
    // Only notes with something still invoiceable through them; a fully invoiced note is not offered.
    const issued = deliveryNotes.filter((n) => n.status === 'issued' && (!noteInvoicing || Number(noteInvoicing[n.id]?.remaining ?? 0) > 0));
    const nothing = rows.every((r) => Number(r.available) <= 0);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (processing || blockedReason) return;
        router.post(`/sales/orders/${orderId}/partial-invoices`, mode === 'quantities'
            ? { mode, lines: rows.map((r) => ({ sales_order_line_id: r.sales_order_line_id, quantity: values[r.sales_order_line_id] ?? '0' })) }
            : { mode, delivery_note_ids: notes }, { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) });
    };
    const headers = ['ordered', 'delivered', 'returned', 'invoiced', 'credited', 'available'] as const;

    return (
        <form onSubmit={submit} className="surface-card overflow-hidden" aria-label={t('cp4.panel.title')}>
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 pt-4">
                <h2 className="text-base font-semibold text-ink">{t('cp4.panel.title')}</h2>
                <p className="text-[12px] text-ink-muted">{t('cp4.panel.help')}</p>
            </div>
            <div className="overflow-x-auto">
                <table className="erp-table mt-2 min-w-[720px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('deliveryNotes.item')}</th>
                            {headers.map((h) => <th key={h} className="num px-3 py-2.5">{t(`cp4.col.${h}`)}</th>)}
                            {canCreate && mode === 'quantities' && <th className="num px-3 py-2.5">{t('cp4.col.toInvoice')}</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.sales_order_line_id}>
                                <td className="px-4 py-2.5 font-medium text-ink">{r.description}</td>
                                {headers.map((h) => <td key={h} className="num px-3 py-2.5" dir="ltr">{qty(r[h])}</td>)}
                                {canCreate && mode === 'quantities' && (
                                    <td className="num px-3 py-2">
                                        <input aria-label={`${t('cp4.col.toInvoice')} — ${r.description}`} inputMode="decimal" dir="ltr" disabled={Number(r.available) <= 0}
                                            className="w-20 rounded-field border border-line bg-surface px-2 py-1 text-end"
                                            value={values[r.sales_order_line_id] ?? '0'} onChange={(e) => setValues({ ...values, [r.sales_order_line_id]: e.target.value })} />
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {canCreate && (
                <div className="space-y-3 px-4 pb-4 pt-2">
                    {issued.length > 0 && (
                        <fieldset className="flex flex-wrap gap-4 text-sm">
                            <legend className="sr-only">{t('cp4.mode')}</legend>
                            <label className="flex items-center gap-2"><input type="radio" checked={mode === 'quantities'} onChange={() => setMode('quantities')} />{t('cp4.mode.quantities')}</label>
                            <label className="flex items-center gap-2"><input type="radio" checked={mode === 'delivery_notes'} onChange={() => setMode('delivery_notes')} />{t('cp4.mode.notes')}</label>
                        </fieldset>
                    )}
                    {mode === 'delivery_notes' && (
                        <div className="flex flex-wrap gap-3 text-sm">
                            {issued.map((n) => (
                                <label key={n.id} className="flex items-center gap-2">
                                    <input type="checkbox" checked={notes.includes(n.id)} onChange={(e) => setNotes(e.target.checked ? [...notes, n.id] : notes.filter((id) => id !== n.id))} />
                                    {n.delivery_note_number}
                                    {noteInvoicing?.[n.id] && (
                                        <span className="text-[12px] text-ink-muted">
                                            {t('cp4.notes.figures').replace('{delivered}', qty(noteInvoicing[n.id].delivered)).replace('{invoiced}', qty(noteInvoicing[n.id].invoiced)).replace('{remaining}', qty(noteInvoicing[n.id].remaining))}
                                        </span>
                                    )}
                                </label>
                            ))}
                        </div>
                    )}
                    {(errors.lines || errors.order || errors.delivery_note_ids) && <p role="alert" className="text-[13px] text-danger">{errors.lines ?? errors.order ?? errors.delivery_note_ids}</p>}
                    {blockedReason && <p role="note" className="text-[13px] text-warning">{blockedReason}</p>}
                    <div className="flex flex-wrap items-center gap-3">
                        <Button type="submit" size="sm" loading={processing} loadingText={t('common.creating')} disabled={Boolean(blockedReason) || (nothing && mode === 'quantities')}>{t('cp4.submit')}</Button>
                        {modes.consolidated && customerId && (
                            <a href={`/customers/${customerId}/consolidated-invoice`} className="text-sm underline">{t('cp4.consolidate')}</a>
                        )}
                    </div>
                    {nothing && <p className="text-[12px] text-ink-muted">{t('cp4.nothing')}</p>}
                </div>
            )}
        </form>
    );
}
