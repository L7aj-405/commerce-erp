import { Button } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import SalesLayout from '@/layouts/SalesLayout';
import { formatDate } from '@/utils/format';
import { invoicePolicyRefusalText } from '@/utils/invoicePolicyRefusal';
import type { InvoicePolicyRefusal } from '@/utils/invoicePolicyRefusal';
import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Note = {
    id: number; delivery_note_number: string; delivery_date: string; order_id: number; order_number: string; currency_code: string; store_id: number;
    /** UAT-FIX-01: documented on the note, invoiced through it, delivered but taken by another invoice or a return, still invoiceable. */
    delivered: string; invoiced: string; unavailable: string; remaining: string;
    /** The order's own invoicing condition at issuance: the consolidated invoice is issued only when every order meets it. */
    policy_refusal: InvoicePolicyRefusal | null; policy_message: string | null;
};

const qty = (value: string) => String(Number(value));
type Props = { customer: { id: number; display_name: string }; modes: { partial: boolean; consolidated: boolean; source: string }; notes: Note[] };

/** CP-04: one invoice for several issued delivery notes of one customer (same currency and store, checked by the server). */
export default function ConsolidatedInvoice({ customer, modes, notes }: Props) {
    const { t } = useI18n();
    const form = useForm<{ delivery_note_ids: number[]; notes: string }>({ delivery_note_ids: [], notes: '' });
    const toggle = (id: number, on: boolean) => form.setData('delivery_note_ids', on ? [...form.data.delivery_note_ids, id] : form.data.delivery_note_ids.filter((x) => x !== id));
    const submit = (e: FormEvent) => { e.preventDefault(); form.post(`/customers/${customer.id}/consolidated-invoice`); };
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <SalesLayout>
            <Head title={t('cp4.consolidated.title')} />
            <div className="space-y-4">
                <PageHeader title={t('cp4.consolidated.title')} description={`${customer.display_name} — ${t('cp4.consolidated.help')}`} />
                {!modes.consolidated ? (
                    <p role="note" className="surface-card p-5 text-sm text-ink-muted">{t('cp4.consolidated.disabled')}</p>
                ) : notes.length === 0 ? (
                    <p className="surface-card p-5 text-sm text-ink-muted">{t('cp4.consolidated.empty')}</p>
                ) : (
                    <form onSubmit={submit} className="surface-card space-y-4 p-5">
                        <div className="overflow-x-auto">
                            <table className="erp-table min-w-[760px] text-sm">
                                <thead><tr><th className="px-3 py-2"><span className="sr-only">{t('cp4.consolidated.select')}</span></th><th className="px-3 py-2">{t('cp5.notes')}</th><th className="px-3 py-2">{t('cp5.order')}</th><th className="px-3 py-2">{t('cp4.consolidated.date')}</th><th className="px-3 py-2">{t('cp4.consolidated.currency')}</th><th className="px-3 py-2 text-end">{t('cp4.consolidated.delivered')}</th><th className="px-3 py-2 text-end">{t('cp4.consolidated.invoiced')}</th><th className="px-3 py-2 text-end">{t('cp4.consolidated.remaining')}</th></tr></thead>
                                <tbody>
                                    {notes.map((n) => (
                                        <tr key={n.id}>
                                            <td className="px-3 py-2 align-top"><input type="checkbox" aria-label={n.delivery_note_number} checked={form.data.delivery_note_ids.includes(n.id)} onChange={(e) => toggle(n.id, e.target.checked)} /></td>
                                            <td className="px-3 py-2 align-top">{n.delivery_note_number}</td>
                                            <td className="px-3 py-2 align-top">
                                                {n.order_number}
                                                {n.policy_refusal && (
                                                    <p role="note" className="mt-1 max-w-sm text-[12px] text-warning">
                                                        {t('cp4.consolidated.orderBlocked')} {invoicePolicyRefusalText(t, n.policy_refusal, n.policy_message)}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 align-top">{formatDate(n.delivery_date)}</td>
                                            <td className="px-3 py-2 align-top">{n.currency_code}</td>
                                            <td className="px-3 py-2 text-end tabular-nums align-top">{qty(n.delivered)}</td>
                                            <td className="px-3 py-2 text-end tabular-nums align-top">
                                                {qty(n.invoiced)}
                                                {Number(n.unavailable) > 0 && <p className="text-[12px] text-ink-muted">{t('cp4.consolidated.unavailable').replace('{quantity}', qty(n.unavailable))}</p>}
                                            </td>
                                            <td className="px-3 py-2 text-end font-medium tabular-nums align-top">{qty(n.remaining)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        {(errors.order || errors.lines || errors.delivery_note_ids) && <p role="alert" className="text-[13px] text-danger">{errors.order ?? errors.lines ?? errors.delivery_note_ids}</p>}
                        <Button type="submit" disabled={form.processing || form.data.delivery_note_ids.length === 0}>{t('cp4.consolidated.submit')}</Button>
                    </form>
                )}
            </div>
        </SalesLayout>
    );
}
