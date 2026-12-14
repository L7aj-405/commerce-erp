import { Button } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

export type DeliveryQuantityRow = {
    sales_order_line_id: number;
    description: string;
    sku: string | null;
    unit_label: string | null;
    ordered: string;
    prepared: string | null;
    shipped: string | null;
    delivered: string | null;
    documented: string;
    remaining: string;
};

type Props = {
    rows: DeliveryQuantityRow[];
    /** When set, the draft's own quantities become editable (CP-03 partial delivery notes). */
    draft?: { id: number; deliveryDate: string; quantities: Record<number, string> } | null;
};

const qty = (value: string | null) => (value === null ? '—' : String(Number(value)));

/** CP-03: ordered / prepared / shipped / delivered / documented / remaining per order line, from the server ledger. */
export default function DeliveryQuantities({ rows, draft }: Props) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [values, setValues] = useState<Record<number, string>>(() => Object.fromEntries(rows.map((r) => [r.sales_order_line_id, draft?.quantities[r.sales_order_line_id] ?? '0'])));
    const save = (event: FormEvent) => {
        event.preventDefault();
        if (!draft) return;
        router.patch(`/delivery-notes/${draft.id}`, { delivery_date: draft.deliveryDate, lines: values }, { preserveScroll: true });
    };
    const headers = ['ordered', 'prepared', 'shipped', 'delivered', 'documented', 'remaining'] as const;

    return (
        <form onSubmit={save} className="surface-card overflow-hidden" aria-label={t('cp3.quantities.title')}>
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 pt-4">
                <h2 className="text-base font-semibold text-ink">{t('cp3.quantities.title')}</h2>
                <p className="text-[12px] text-ink-muted">{t('cp3.quantities.help')}</p>
            </div>
            <div className="overflow-x-auto">
                <table className="erp-table mt-2 min-w-[720px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('deliveryNotes.item')}</th>
                            {headers.map((h) => (
                                <th key={h} className="num px-3 py-2.5">{t(`cp3.quantities.${h}`)}</th>
                            ))}
                            {draft && <th className="num px-3 py-2.5">{t('cp3.quantities.thisNote')}</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.sales_order_line_id}>
                                <td className="px-4 py-2.5">
                                    <span className="font-medium text-ink">{r.description}</span>
                                    {r.sku && <span className="block text-[12px] text-ink-muted">{r.sku}</span>}
                                </td>
                                {headers.map((h) => (
                                    <td key={h} className="num px-3 py-2.5" dir="ltr">{qty(r[h])}</td>
                                ))}
                                {draft && (
                                    <td className="num px-3 py-2">
                                        <input
                                            aria-label={`${t('cp3.quantities.thisNote')} — ${r.description}`}
                                            inputMode="decimal"
                                            className="w-20 rounded-field border border-line bg-surface px-2 py-1 text-end"
                                            value={values[r.sales_order_line_id] ?? '0'}
                                            onChange={(e) => setValues({ ...values, [r.sales_order_line_id]: e.target.value })}
                                        />
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {errors.lines && <p role="alert" className="px-4 pt-2 text-[13px] text-danger">{errors.lines}</p>}
            {draft && (
                <div className="p-4">
                    <Button type="submit" size="sm">{t('cp3.quantities.save')}</Button>
                </div>
            )}
        </form>
    );
}
