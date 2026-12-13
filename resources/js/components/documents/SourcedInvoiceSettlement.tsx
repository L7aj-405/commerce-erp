import { Button } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatDate, formatMoney } from '@/utils/format';
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

export type SourcedInvoiceInfo = {
    scope: 'partial' | 'consolidated';
    position: { total: string; credited: string; settled: string; outstanding: string };
    orders: { id: number; order_number: string; quantity: string; amount: string; delivery_notes: string | null }[];
    settlements: { id: number; payment_number: string; payment_status: string; amount: string; effective_date: string; kind: string; reason: string | null }[];
    payments: { id: number; payment_number: string; payment_date: string; amount: string; method: string }[];
    canSettle: boolean;
};

/** CP-04/05: sources of a partial / consolidated invoice and its own settlement (payments attributed to THIS invoice). */
export default function SourcedInvoiceSettlement({ invoiceId, currency, info }: { invoiceId: number; currency: string; info: SourcedInvoiceInfo }) {
    const { t } = useI18n();
    const form = useForm({ payment_id: info.payments[0]?.id ?? '', amount: '', reason: '' });
    const submit = (e: FormEvent) => { e.preventDefault(); form.post(`/invoices/${invoiceId}/settlements`, { preserveScroll: true, onSuccess: () => form.reset('amount', 'reason') }); };
    const money = (v: string) => formatMoney(v, currency);

    return (
        <section className="surface-card space-y-4 p-5" aria-label={t('cp5.title')}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold text-ink">{t(`cp5.scope.${info.scope}` as TranslationKey)}</h2>
                <p className="text-[12px] text-ink-muted">{t('cp5.help')}</p>
            </div>
            <dl className="grid gap-3 text-sm sm:grid-cols-4">
                {(['total', 'credited', 'settled', 'outstanding'] as const).map((k) => (
                    <div key={k} className="rounded-field border border-line p-3">
                        <dt className="text-[12px] text-ink-muted">{t(`cp5.${k}` as TranslationKey)}</dt>
                        <dd className="mt-1 font-semibold tabular-nums" dir="ltr">{money(info.position[k])}</dd>
                    </div>
                ))}
            </dl>
            <div className="overflow-x-auto">
                <table className="erp-table min-w-[520px] text-sm">
                    <thead><tr><th className="px-3 py-2">{t('cp5.order')}</th><th className="px-3 py-2">{t('cp5.notes')}</th><th className="num px-3 py-2">{t('cp5.quantity')}</th><th className="num px-3 py-2">{t('cp5.amount')}</th></tr></thead>
                    <tbody>
                        {info.orders.map((o) => (
                            <tr key={o.id}>
                                <td className="px-3 py-2"><Link className="underline" href={`/sales/orders/${o.id}`}>{o.order_number}</Link></td>
                                <td className="px-3 py-2">{o.delivery_notes ?? '—'}</td>
                                <td className="num px-3 py-2" dir="ltr">{Number(o.quantity)}</td>
                                <td className="num px-3 py-2" dir="ltr">{money(o.amount)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {info.settlements.length > 0 && (
                <ul className="space-y-1 text-[13px]">
                    {info.settlements.map((s) => (
                        <li key={s.id} className="flex flex-wrap justify-between gap-2 border-t border-line pt-1">
                            <span>{s.payment_number} · {t(`cp5.kind.${s.kind}` as TranslationKey)} · {formatDate(s.effective_date)}{s.payment_status !== 'posted' ? ` · ${t('cp5.reversed')}` : ''}</span>
                            <span className="tabular-nums" dir="ltr">{money(s.amount)}</span>
                        </li>
                    ))}
                </ul>
            )}
            {info.canSettle && info.payments.length > 0 && Number(info.position.outstanding) > 0 && (
                <form onSubmit={submit} className="flex flex-wrap items-end gap-3" aria-label={t('cp5.assign')}>
                    <label className="text-sm">{t('cp5.payment')}
                        <select className="control-select ms-2 min-w-48" value={form.data.payment_id} onChange={(e) => form.setData('payment_id', Number(e.target.value))}>
                            {info.payments.map((p) => <option key={p.id} value={p.id}>{p.payment_number} — {money(p.amount)} — {formatDate(p.payment_date)}</option>)}
                        </select>
                    </label>
                    <label className="text-sm">{t('cp5.amount')}
                        <input className="control-input ms-2 h-9 w-32 text-end" inputMode="decimal" dir="ltr" value={form.data.amount} onChange={(e) => form.setData('amount', e.target.value)} required />
                    </label>
                    <label className="text-sm">{t('cp5.reason')}
                        <input className="control-input ms-2 h-9 w-56" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                    </label>
                    <Button type="submit" size="sm" disabled={form.processing}>{t('cp5.assign')}</Button>
                    {((form.errors as Record<string, string | undefined>).amount || (form.errors as Record<string, string | undefined>).payment || (form.errors as Record<string, string | undefined>).invoice) && <p role="alert" className="w-full text-[13px] text-danger">{(form.errors as Record<string, string | undefined>).amount ?? (form.errors as Record<string, string | undefined>).payment ?? (form.errors as Record<string, string | undefined>).invoice}</p>}
                </form>
            )}
        </section>
    );
}
