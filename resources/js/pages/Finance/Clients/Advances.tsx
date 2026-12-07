import { AdvanceAllocator, type OpenOrder, type OpeningTarget } from '@/components/finance/CustomerAccountForms';
import { ParentTabs } from '@/components/finance/FinanceClientsKit';
import { Disclosure, MoneyLines } from '@/components/finance/FinanceUi';
import EmptyState from '@/components/ui/EmptyState';
import { ProgressBar } from '@/components/ui/FinanceVisuals';
import { Badge, type StatusVariant } from '@/components/ui/StatusBadge';
import { Button, ButtonLink } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate as formatDate, formatMoney } from '@/utils/format';
import { label, paymentMethodLabel } from '@/utils/labels';
import { withFinanceReturn } from '@/components/shell/FinanceReturnLink';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import type { FormEvent } from 'react';

type State = 'available' | 'partial' | 'allocated' | 'reversed';
type Advance = {
    id: number; payment_number: string; payment_date: string; method: string; amount: string; allocated: string; opening_settled: string; remaining: string; currency_code: string; state: State;
    customer_id: number; customer_name: string; account_name: string; store_id: number; store_name: string;
    allocations: { order_id: number; order_number: string; amount: string; effective_date: string }[];
    releases: { order_number: string; amount: string; effective_date: string; released_date: string; reason: string }[];
    openings: { id: number; reference: string | null; amount: string; effective_date: string; released_date: string | null; reason: string | null }[];
};
type Filters = { q: string; customer_id: number | null; store_id: number | null; from: string | null; to: string | null; status: string | null };
type PageLink = { url: string | null; label: string; active: boolean };
type Props = {
    organization: { id: number; name: string };
    advances: { data: Advance[]; links: PageLink[]; total: number; from: number | null; to: number | null };
    available: { currency_code: string; total: string; count: number }[];
    helpers: Record<string, { orders: OpenOrder[]; openings: OpeningTarget[] }>;
    filters: Filters;
    statuses: State[];
    stores: { id: number; name: string; code: string }[];
    activeStoreId: number | null;
    can: { allocate: boolean; accounts: boolean; export: boolean; payments: boolean };
};

const TONE: Record<State, StatusVariant> = { available: 'success', partial: 'info', allocated: 'neutral', reversed: 'danger' };

/** Customer advances register: derived, read-only figures; allocation reuses the account's allocator (ManageCustomerAdvanceAction). */
export default function FinanceClientsAdvances({ organization, advances, available, helpers, filters, statuses, stores, activeStoreId, can }: Props) {
    const { t } = useI18n();
    const current = usePage().url;
    const [open, setOpen] = useState<number | null>(null);
    const [form, setForm] = useState({ q: filters.q ?? '', status: filters.status ?? '', store_id: filters.store_id ? String(filters.store_id) : '', from: filters.from ?? '', to: filters.to ?? '', customer_id: filters.customer_id ? String(filters.customer_id) : '' });
    const apply = (event: FormEvent) => {
        event.preventDefault();
        const query = Object.fromEntries(Object.entries(form).filter(([, v]) => v !== ''));
        router.get('/finance/clients/avances', query, { preserveState: true, preserveScroll: true });
    };
    const exportQuery = new URLSearchParams(Object.entries(form).filter(([, v]) => v !== '') as [string, string][]).toString();
    const stateLabel = (state: State) => t(`p3.adv.state.${state}` as TranslationKey);
    const used = (a: Advance) => String(Number(a.allocated) + Number(a.opening_settled));
    const progress = (a: Advance) => a.state === 'reversed'
        ? <span className="text-[12px] text-ink-faint">—</span>
        : <ProgressBar value={used(a)} max={a.amount} label={t('ux07.adv.used')} tone="info" caption={`${formatMoney(used(a), a.currency_code)} / ${formatMoney(a.amount, a.currency_code)}`} />;
    const details = (a: Advance) => {
        const helper = helpers[String(a.customer_id)];
        return (
            <>
                <p className="mb-3 text-[13px] text-ink-muted">{a.account_name} · {label(paymentMethodLabel, a.method)} · {a.store_name} · {t('p3.adv.col.received')} {formatDate(a.payment_date)}</p>
                <div className="grid gap-4 md:grid-cols-3">
                    <HistoryBlock title={t('p3.adv.allocations')} empty={t('p3.adv.noHistory')} rows={a.allocations.map((x) => `${x.order_number} · ${formatMoney(x.amount, a.currency_code)} · ${t('p3.adv.effective')} ${formatDate(x.effective_date)}`)} />
                    <HistoryBlock title={t('p3.adv.openings')} empty={t('p3.adv.noHistory')} rows={a.openings.map((x) => `${x.reference ?? '—'} · ${formatMoney(x.amount, a.currency_code)} · ${t('p3.adv.effective')} ${formatDate(x.effective_date)}${x.released_date ? ` · ${t('p3.adv.releasedOn')} ${formatDate(x.released_date)}` : ''}`)} />
                    <HistoryBlock title={t('p3.adv.releases')} empty={t('p3.adv.noHistory')} rows={a.releases.map((x) => `${x.order_number} · ${formatMoney(x.amount, a.currency_code)} · ${formatDate(x.effective_date)} → ${formatDate(x.released_date)} · ${x.reason}`)} />
                </div>
                <div className="mt-3 flex flex-wrap items-start gap-3">
                    {can.payments && <ButtonLink href={withFinanceReturn(`/payments/${a.id}`, current)} variant="outline" size="sm">{t('p3.adv.originPayment')}</ButtonLink>}
                    {can.accounts && <ButtonLink href={`/finance/clients/comptes/${a.customer_id}?section=payments`} variant="outline" size="sm">{t('p3.adv.customerAccount')}</ButtonLink>}
                    {(a.state === 'available' || a.state === 'partial') && (can.allocate && helper && a.store_id === activeStoreId
                        ? <AdvanceAllocator customerId={a.customer_id} paymentId={a.id} left={a.remaining} orders={helper.orders.filter((o) => o.currency_code === a.currency_code)} currency={a.currency_code} openings={helper.openings} />
                        : <p className="text-[13px] text-ink-muted">{t('p3.adv.cannotAllocate')}</p>)}
                </div>
                {(a.allocations.length > 0 || a.openings.some((x) => !x.released_date)) && <p className="mt-2 text-[13px] text-ink-muted">{t('p3.adv.manageOnAccount')}</p>}
            </>
        );
    };
    const moreFilters = [form.store_id, form.from, form.to].filter(Boolean).length;

    return (
        <ApplicationShell wide>
            <Head title={`${t('p3.adv.title')} — Finance`} />
            <PageHeader
                title={t('p3.adv.title')}
                description={organization.name}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {can.export && (
                            <>
                                <ButtonLink href={`/finance/clients/avances/export/csv${exportQuery ? `?${exportQuery}` : ''}`} variant="outline" size="sm">{t('p3.adv.exportCsv')}</ButtonLink>
                                <ButtonLink href={`/finance/clients/avances/export/xlsx${exportQuery ? `?${exportQuery}` : ''}`} variant="outline" size="sm">{t('p3.adv.exportXlsx')}</ButtonLink>
                            </>
                        )}
                    </div>
                }
            />
            <ParentTabs group="collections" active="advances" />

            <section className="surface-card mb-4 flex flex-wrap items-center justify-between gap-3 p-4">
                <div>
                    <h2 className="text-sm font-semibold text-ink">{t('ux07.adv.available')}</h2>
                    <p className="text-[13px] text-ink-muted">{t('ux07.adv.meaning')}</p>
                </div>
                {available.length === 0
                    ? <span className="text-sm font-semibold text-ink">{t('ux07.ref.none')}</span>
                    : <MoneyLines strong amounts={available.map((x) => ({ currency: x.currency_code, value: x.total }))} />}
            </section>

            <form onSubmit={apply} className="surface-card mb-4 flex flex-wrap items-end gap-3 p-3" role="search">
                <label className="flex min-w-[12rem] flex-1 flex-col gap-1 text-[13px] text-ink-muted">{t('common.search')}
                    <input className="control-input h-9 px-2" value={form.q} placeholder={t('p3.adv.search')} onChange={(e) => setForm({ ...form, q: e.target.value })} />
                </label>
                <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('common.status')}
                    <select className="control-input h-9 px-2" value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })}>
                        <option value="">{t('p3.adv.allStatuses')}</option>
                        {statuses.map((s) => <option key={s} value={s}>{stateLabel(s)}</option>)}
                    </select>
                </label>
                <Button type="submit" size="sm">{t('p3.adv.apply')}</Button>
                <details className="w-full" open={moreFilters > 0}>
                    <summary className="cursor-pointer text-[13px] text-ink-muted">{t('ux07.filters.more')}{moreFilters > 0 ? ` (${moreFilters})` : ''}</summary>
                    <div className="mt-2 flex flex-wrap items-end gap-3">
                        <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('common.store')}
                            <select className="control-input h-9 px-2" value={form.store_id} onChange={(e) => setForm({ ...form, store_id: e.target.value })}>
                                <option value="">{t('p3.adv.allStores')}</option>
                                {stores.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('p3.adv.from')}
                            <input type="date" className="control-input h-9 px-2" value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} />
                        </label>
                        <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('p3.adv.to')}
                            <input type="date" className="control-input h-9 px-2" value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} />
                        </label>
                    </div>
                </details>
            </form>

            <TableShell
                label={t('p3.adv.title')}
                className="hidden md:block"
                state={advances.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={t('p3.adv.empty')}
                footer={advances.data.length === 0 ? undefined : <TablePager links={advances.links} from={advances.from} to={advances.to} total={advances.total} />}
            >
                <table className="erp-table min-w-[760px]">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('p3.adv.col.reference')}</th>
                            <th className="px-4 py-2.5">{t('p3.adv.col.customer')}</th>
                            <th className="w-64 px-4 py-2.5">{t('ux07.adv.used')}</th>
                            <th className="num px-4 py-2.5">{t('p3.adv.col.remaining')}</th>
                            <th className="px-4 py-2.5">{t('p3.adv.col.status')}</th>
                            <th className="px-4 py-2.5"><span className="sr-only">{t('common.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {advances.data.map((a) => {
                            const expanded = open === a.id;
                            return (
                                <Fragment key={a.id}>
                                    <tr>
                                        <td className="px-4 py-2.5"><span className="bidi-isolate font-medium text-ink" dir="ltr">{a.payment_number}</span><span className="block text-[12px] text-ink-muted">{formatDate(a.payment_date)}</span></td>
                                        <td className="px-4 py-2.5">{can.accounts ? <Link href={`/finance/clients/comptes/${a.customer_id}?section=payments`}>{a.customer_name}</Link> : a.customer_name}</td>
                                        <td className="px-4 py-2.5">{progress(a)}</td>
                                        <td className="num px-4 py-2.5 font-semibold" dir="ltr">{formatMoney(a.remaining, a.currency_code)}</td>
                                        <td className="px-4 py-2.5"><Badge variant={TONE[a.state]}>{stateLabel(a.state)}</Badge></td>
                                        <td className="px-4 py-2.5 text-end">
                                            <Button size="sm" variant="secondary" aria-expanded={expanded} onClick={() => setOpen(expanded ? null : a.id)}>{expanded ? t('p3.adv.hide') : t('p3.adv.details')}</Button>
                                        </td>
                                    </tr>
                                    {expanded && <tr><td colSpan={6} className="bg-sage/40 px-4 py-3">{details(a)}</td></tr>}
                                </Fragment>
                            );
                        })}
                    </tbody>
                </table>
            </TableShell>
            <div className="space-y-2 md:hidden">
                {advances.data.length === 0 ? <EmptyState compact title={t('p3.adv.empty')} /> : (
                    <>
                        {advances.data.map((a) => (
                            <article key={a.id} className="surface-card p-3">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-semibold text-ink">{a.customer_name}</p>
                                        <p className="text-[12px] text-ink-muted"><bdi dir="ltr">{a.payment_number}</bdi> · {formatDate(a.payment_date)}</p>
                                    </div>
                                    <Badge variant={TONE[a.state]}>{stateLabel(a.state)}</Badge>
                                </div>
                                <p className="mt-2 flex justify-between text-sm"><span className="text-ink-muted">{t('p3.adv.col.remaining')}</span><strong dir="ltr">{formatMoney(a.remaining, a.currency_code)}</strong></p>
                                <div className="mt-1">{progress(a)}</div>
                                <Button size="sm" variant="secondary" className="mt-2 w-full" aria-expanded={open === a.id} onClick={() => setOpen(open === a.id ? null : a.id)}>{open === a.id ? t('p3.adv.hide') : t('p3.adv.details')}</Button>
                                {open === a.id && <div className="mt-3">{details(a)}</div>}
                            </article>
                        ))}
                        <TablePager links={advances.links} from={advances.from} to={advances.to} total={advances.total} />
                    </>
                )}
            </div>
            <div className="mt-3">
                <Disclosure summary={t('ux20.adv.legendTitle')}>
                    <ul className="mt-2 list-disc space-y-1 ps-5 text-[13px] text-ink-muted">
                        <li>{t('ux20.adv.scope')}</li>
                        <li>{t('ux20.adv.legendAdvance')}</li>
                        <li>{t('ux20.adv.legendAllocated')}</li>
                        <li>{t('ux20.adv.legendPreInvoice')}</li>
                        <li>{t('p3.adv.note')}</li>
                    </ul>
                </Disclosure>
            </div>
        </ApplicationShell>
    );
}

function HistoryBlock({ title, rows, empty }: { title: string; rows: string[]; empty: string }) {
    return (
        <section>
            <h3 className="mb-1 text-[13px] font-semibold text-ink">{title}</h3>
            {rows.length === 0 ? <p className="text-[13px] text-ink-muted">{empty}</p> : <ul className="space-y-1 text-[13px] text-ink-muted">{rows.map((r, i) => <li key={i} dir="auto">{r}</li>)}</ul>}
        </section>
    );
}
