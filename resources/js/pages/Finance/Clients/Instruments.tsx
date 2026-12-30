import { ParentTabs, UNAVAILABLE, useQueryParams, useSection } from '@/components/finance/FinanceClientsKit';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import { BanknoteIcon, ClockAlertIcon, ShieldCheckIcon, TriangleAlertIcon, UndoIcon, WalletIcon } from '@/components/ui/icons';
import DocBadge from '@/components/ui/DocBadge';
import { SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import { localizeFlash } from '@/i18n/flashMessages';
import type { TranslationKey } from '@/i18n/translations';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate, formatMoney } from '@/utils/format';
import { useBusinessToday } from '@/utils/businessDate';
import { newOperationId } from '@/utils/uuid';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import type { FormEvent } from 'react';

type Instrument = {
    id: number; type: string; instrument_number: string; customer_reference: string | null; issuing_bank: string | null; amount: string; currency_code: string; received_date: string;
    expected_collection_date: string | null; maturity_date: string | null; state: string; customer_id: number; sales_order_id: number | null; cleared_payment_id: number | null; customer: string;
};
type PageLink = { url: string | null; label: string; active: boolean };
type Props = {
    organization: { id: number; name: string };
    instruments: { data: Instrument[]; links: PageLink[]; from?: number | null; to?: number | null; total?: number };
    filters: { state?: string; search?: string; from?: string; to?: string };
    totals: { state: string; currency_code: string; total: string; count: number }[];
    lifecycle: { state: string; currency_code: string; total: string; count: number }[];
    events: { instrument_id: number; from_state: string | null; to_state: string; event_date: string; note: string | null }[];
    customers: { id: number; display_name: string }[];
    accounts: { id: number; name: string; currency_code: string; accepted_methods: string[] | null }[];
    instrumentMethods: Record<string, string>;
    can: { manage: boolean; export?: boolean };
};

const SECTIONS = ['portfolio', 'deposits', 'cashed', 'rejected', 'dues'] as const;
const LABEL: Record<(typeof SECTIONS)[number], TranslationKey> = { portfolio: 'fc.inst.s.portfolio', deposits: 'fc.inst.s.deposits', cashed: 'fc.inst.s.cashed', rejected: 'fc.inst.s.rejected', dues: 'fc.inst.s.dues' };
const NEXT: Record<string, string[]> = { received: ['in_portfolio', 'submitted', 'cancelled'], in_portfolio: ['submitted', 'cancelled'], submitted: ['cleared', 'rejected', 'cancelled'], cleared: ['rejected'] };
const TONE: Record<string, 'neutral' | 'info' | 'warning' | 'positive' | 'danger'> = { received: 'info', in_portfolio: 'info', submitted: 'warning', cleared: 'positive', rejected: 'danger', cancelled: 'neutral' };

/** Lifecycle as one strip: each stage shows its count and amount per currency and filters the register. Only "cashed" is money received. */
function LifecycleStrip({ lifecycle, active, query }: { lifecycle: Props['lifecycle']; active: string; query: string }) {
    const { t } = useI18n();
    const stages = [
        { key: 'portfolio', states: ['received', 'in_portfolio'], label: t('ux20.inst.group.pending'), Icon: WalletIcon, href: 'section=portfolio' },
        { key: 'deposits', states: ['submitted'], label: t('ux20.inst.group.deposited'), Icon: ClockAlertIcon, href: 'section=deposits' },
        { key: 'cashed', states: ['cleared'], label: t('ux20.inst.group.collected'), Icon: ShieldCheckIcon, href: 'section=cashed' },
        { key: 'rejected', states: ['rejected'], label: t('ux20.inst.group.rejected'), Icon: TriangleAlertIcon, href: 'section=rejected&state=rejected' },
        { key: 'cancelled', states: ['cancelled'], label: t('ux20.inst.group.cancelled'), Icon: UndoIcon, href: 'section=rejected&state=cancelled' },
        { key: 'dues', states: ['received', 'in_portfolio', 'submitted'], label: t('fc.inst.s.dues'), Icon: BanknoteIcon, href: 'section=dues' },
    ];
    return (
        <nav aria-label={t('fc.inst.title')} className="mb-4 grid grid-cols-2 gap-2 md:grid-cols-3 xl:grid-cols-6">
            {stages.map(({ key, states, label: title, Icon, href }) => {
                const rows = lifecycle.filter((x) => states.includes(x.state));
                const count = rows.reduce((sum, x) => sum + x.count, 0);
                const byCurrency = rows.reduce<Record<string, number>>((out, x) => ({ ...out, [x.currency_code]: (out[x.currency_code] ?? 0) + Number(x.total) }), {});
                return (
                    <Link key={key} href={`/finance/clients/instruments?${href}${query ? `&${query}` : ''}`} aria-current={active === key ? 'page' : undefined}
                        className={`surface-card block p-3 ${active === key ? 'ring-2 ring-ink' : ''}`}>
                        <span className="flex items-center gap-1.5 text-[13px] text-ink-muted"><Icon size={14} aria-hidden="true" />{title}</span>
                        <span className="mt-1 block text-lg font-semibold text-ink">{count}</span>
                        {Object.entries(byCurrency).map(([currency, total]) => <span key={currency} className="block text-[12px] text-ink-muted" dir="ltr">{formatMoney(total.toFixed(4), currency)}</span>)}
                    </Link>
                );
            })}
        </nav>
    );
}

/** FC-07 — incoming customer cheques and effects. Receiving or holding one moves no money; only clearance posts the (single) payment. */
export default function FinanceClientsInstruments({ organization, instruments, filters, lifecycle, events, customers, accounts, instrumentMethods, can }: Props) {
    const { t } = useI18n();
    const today = useBusinessToday();
    const section = useSection(SECTIONS, 'portfolio');
    const stateParam = useQueryParams().get('state');
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [key, setKey] = useState(newOperationId);
    const [form, setForm] = useState({ customer_id: '', type: 'cheque', instrument_number: '', issuing_bank: '', customer_reference: '', amount: '', received_date: today, expected_collection_date: '', maturity_date: '', financial_account_id: '', notes: '' });
    const [busy, setBusy] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const compatibleAccounts = accounts.filter((a) => (a.accepted_methods ?? []).includes(instrumentMethods[form.type] ?? ''));
    // Server-side: the register, its totals, its pagination and its export all use the same filtered dataset.
    const rows = instruments.data;
    const exportQuery = new URLSearchParams({ section, ...(filters.search ? { search: filters.search } : {}), ...(filters.from ? { from: filters.from } : {}), ...(filters.to ? { to: filters.to } : {}) }).toString();
    const [q, setQ] = useState({ search: filters.search ?? '', from: filters.from ?? '', to: filters.to ?? '' });
    const applyFilters = (e: FormEvent) => {
        e.preventDefault();
        router.get('/finance/clients/instruments', { section, ...Object.fromEntries(Object.entries(q).filter(([, v]) => v !== '')) }, { preserveState: true, preserveScroll: true });
    };
    const state = (s: string) => t(`fc4.inst.state.${s}` as TranslationKey);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post('/finance/clients/instruments', { ...form, idempotency_key: key }, { preserveScroll: true, onSuccess: () => { setKey(newOperationId()); setShowForm(false); setForm({ ...form, instrument_number: '', amount: '', customer_reference: '', notes: '' }); }, onFinish: () => setBusy(false) });
    };
    // UAT-FIX-02 FIX-03: a refused transition (e.g. clearance on an account that does not accept the instrument's method, another
    // store, a date out of range) used to come back as session errors this page never displayed: the click looked ignored.
    const [moving, setMoving] = useState<number | null>(null);
    const [moveError, setMoveError] = useState<{ number: string; target: string; messages: string[] } | null>(null);
    const move = (i: Instrument, to: string) => {
        const note = to === 'rejected' || to === 'cancelled' ? window.prompt(t('fc4.inst.reasonPrompt')) : null;
        if ((to === 'rejected' || to === 'cancelled') && !note) return;
        setMoveError(null);
        setMoving(i.id);
        router.post(`/finance/clients/instruments/${i.id}/etat`, { to, date: today, note }, {
            preserveScroll: true,
            onError: (errs) => setMoveError({ number: i.instrument_number, target: to, messages: Object.values(errs).filter(Boolean).map((m) => localizeFlash(t, String(m))) }),
            onFinish: () => setMoving(null),
        });
    };

    return (
        <ApplicationShell wide>
            <Head title={`${t('fc.inst.title')} — Finance`} />
            <PageHeader title={t('fc.inst.title')} description={organization.name} actions={<div className="flex flex-wrap gap-2">{can.export && <><ButtonLink href={`/finance/clients/instruments/export/csv?${exportQuery}`} variant="outline" size="sm">{t('p3.adv.exportCsv')}</ButtonLink><ButtonLink href={`/finance/clients/instruments/export/xlsx?${exportQuery}`} variant="outline" size="sm">{t('p3.adv.exportXlsx')}</ButtonLink></>}{can.manage && <Button size="sm" onClick={() => setShowForm((v) => !v)} aria-expanded={showForm}>{t('p3.inst.new')}</Button>}</div>} />
            <ParentTabs group="collections" active="instruments" />
            {can.manage && showForm && (
                <form onSubmit={submit} className="surface-card mb-5 p-4" aria-label={t('fc4.inst.new')}>
                    <h3 className="mb-3 text-base font-semibold text-ink">{t('fc4.inst.new')}</h3>
                    <div className="grid gap-3 md:grid-cols-4">
                        <SelectField label={t('common.customer')} value={form.customer_id} onChange={(e) => setForm({ ...form, customer_id: e.target.value })} error={errors.customer_id} required><option value="">—</option>{customers.map((c) => <option key={c.id} value={c.id}>{c.display_name}</option>)}</SelectField>
                        <SelectField label={t('fc2.col.type')} value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value, financial_account_id: '' })}><option value="cheque">{t('fc2.inst.cheque')}</option><option value="effet">{t('fc2.inst.effet')}</option></SelectField>
                        <TextField label={t('fc4.inst.number')} value={form.instrument_number} onChange={(e) => setForm({ ...form, instrument_number: e.target.value })} error={errors.instrument_number} required />
                        <TextField label={t('fc4.inst.bank')} value={form.issuing_bank} onChange={(e) => setForm({ ...form, issuing_bank: e.target.value })} />
                        <TextField label={t('common.amount')} inputMode="decimal" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} error={errors.amount} required />
                        <TextField type="date" label={t('fc4.inst.received')} value={form.received_date} onChange={(e) => setForm({ ...form, received_date: e.target.value })} error={errors.received_date} required />
                        <TextField type="date" label={t('fc3.inst.expected')} value={form.expected_collection_date} onChange={(e) => setForm({ ...form, expected_collection_date: e.target.value })} />
                        <TextField type="date" label={t('fc4.inst.maturity')} value={form.maturity_date} onChange={(e) => setForm({ ...form, maturity_date: e.target.value })} />
                        <SelectField label={t('fc2.settle.account')} value={form.financial_account_id} onChange={(e) => setForm({ ...form, financial_account_id: e.target.value })} error={errors.financial_account_id ? localizeFlash(t, errors.financial_account_id) : undefined} required><option value="">—</option>{compatibleAccounts.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.currency_code})</option>)}</SelectField>
                        <TextField label={t('fc4.inst.customerRef')} value={form.customer_reference} onChange={(e) => setForm({ ...form, customer_reference: e.target.value })} />
                        <TextAreaField label={t('fc2.settle.notes')} value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} rows={1} className="md:col-span-2" />
                    </div>
                    {compatibleAccounts.length === 0 && <Alert tone="warning" className="mt-3">{t(form.type === 'effet' ? 'uat3.inst.noAccountEffet' : 'uat3.inst.noAccountCheque')}</Alert>}
                    <div className="mt-3 flex gap-2"><Button type="submit" loading={busy}>{t('fc4.inst.submit')}</Button><Button type="button" variant="secondary" onClick={() => setShowForm(false)}>{t('common.cancel')}</Button></div>
                </form>
            )}
            {moveError && (
                <Alert tone="danger" className="mb-4" title={t('fc4.inst.moveFailed').replace('{number}', moveError.number).replace('{state}', state(moveError.target))} onDismiss={() => setMoveError(null)}>
                    <ul className="list-disc ps-5">{moveError.messages.map((m) => <li key={m}>{m}</li>)}</ul>
                </Alert>
            )}
            <LifecycleStrip lifecycle={lifecycle} active={section === 'rejected' ? (stateParam === 'cancelled' ? 'cancelled' : 'rejected') : section}
                query={new URLSearchParams(Object.entries(q).filter(([, v]) => v !== '') as [string, string][]).toString()} />
            <p className="mb-3 text-[13px] text-ink-muted">{t('ux20.inst.pendingNote')}</p>
            <form onSubmit={applyFilters} className="surface-card mb-3 flex flex-wrap items-end gap-3 p-3" role="search">
                <label className="flex min-w-[12rem] flex-1 flex-col gap-1 text-[13px] text-ink-muted">{t('common.search')}<input className="control-input h-9 px-2" value={q.search} onChange={(e) => setQ({ ...q, search: e.target.value })} /></label>
                <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('p3.adv.from')}<input type="date" className="control-input h-9 px-2" value={q.from} onChange={(e) => setQ({ ...q, from: e.target.value })} /></label>
                <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('p3.adv.to')}<input type="date" className="control-input h-9 px-2" value={q.to} onChange={(e) => setQ({ ...q, to: e.target.value })} /></label>
                <Button type="submit" size="sm">{t('p3.adv.apply')}</Button>
            </form>
            <TableShell label={t(LABEL[section])} className="hidden md:block" state={rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc4.inst.empty')} footer={<TablePager links={instruments.links} from={instruments.from} to={instruments.to} total={instruments.total} />}>
                <table className="erp-table min-w-[900px] text-sm">
                    <thead><tr><th className="px-3 py-2.5">{t('common.customer')}</th><th className="px-3 py-2.5">{t('fc2.col.type')}</th><th className="px-3 py-2.5">{t('fc4.inst.maturity')}</th>
                        <th className="num px-3 py-2.5">{t('common.amount')}</th><th className="px-3 py-2.5">{t('common.status')}</th><th className="px-3 py-2.5"><span className="sr-only">{t('common.actions')}</span></th></tr></thead>
                    <tbody>
                        {[
                            { key: 'dated', title: t('ux20.inst.dated'), list: rows.filter((i) => i.maturity_date !== null) },
                            { key: 'undated', title: t('ux20.inst.undated'), list: rows.filter((i) => i.maturity_date === null) },
                        ].filter((g) => g.list.length > 0).map((g, _n, all) => (
                            <Fragment key={g.key}>
                                {all.length > 1 && <tr className="bg-raised/50"><th colSpan={6} className="px-3 py-1.5 text-start text-[12px] font-semibold text-ink-muted">{g.title} · {g.list.length}</th></tr>}
                                {g.list.map((i) => {
                                    const history = events.filter((e) => e.instrument_id === i.id);
                                    return (
                                        <tr key={i.id}>
                                            <td className="px-3 py-2"><Link href={`/finance/clients/comptes/${i.customer_id}`} className="hover:underline">{i.customer}</Link></td>
                                            <td className="px-3 py-2"><span className="font-medium" dir="ltr">{i.instrument_number}</span>
                                                <p className="text-[12px] text-ink-muted">{i.type === 'cheque' ? t('fc2.inst.cheque') : t('fc2.inst.effet')}{i.issuing_bank ? ` · ${i.issuing_bank}` : ''}</p></td>
                                            <td className="whitespace-nowrap px-3 py-2">{i.maturity_date ? formatBusinessDate(i.maturity_date) : <span className="text-ink-faint">{i.expected_collection_date ? `${t('fc3.inst.expected')} ${formatBusinessDate(i.expected_collection_date)}` : UNAVAILABLE}</span>}</td>
                                            <td className="num whitespace-nowrap px-3 py-2 font-medium" dir="ltr">{formatMoney(i.amount, i.currency_code)}</td>
                                            <td className="px-3 py-2"><DocBadge tone={TONE[i.state] ?? 'neutral'}>{state(i.state)}</DocBadge>
                                                <History events={history} />
                                            </td>
                                            <td className="px-3 py-2 text-end">{can.manage && (NEXT[i.state] ?? []).map((to) => <Button key={to} size="sm" variant="outline" className="ms-1" disabled={moving !== null} loading={moving === i.id} onClick={() => move(i, to)}>{state(to)}</Button>)}</td>
                                        </tr>
                                    );
                                })}
                            </Fragment>
                        ))}
                    </tbody>
                </table>
            </TableShell>
            <div className="space-y-2 md:hidden">
                {rows.length === 0 ? <EmptyState compact title={t('fc4.inst.empty')} /> : (
                    <>
                        {rows.map((i) => (
                            <article key={i.id} className="surface-card p-3">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <Link href={`/finance/clients/comptes/${i.customer_id}`} className="block truncate text-sm font-semibold text-ink">{i.customer}</Link>
                                        <p className="text-[12px] text-ink-muted"><bdi dir="ltr">{i.instrument_number}</bdi>{i.issuing_bank ? ` · ${i.issuing_bank}` : ''}</p>
                                    </div>
                                    <DocBadge tone={TONE[i.state] ?? 'neutral'}>{state(i.state)}</DocBadge>
                                </div>
                                <p className="mt-2 flex justify-between text-sm">
                                    <span className="text-ink-muted">{i.maturity_date ? `${t('fc4.inst.maturity')} ${formatBusinessDate(i.maturity_date)}` : i.expected_collection_date ? `${t('fc3.inst.expected')} ${formatBusinessDate(i.expected_collection_date)}` : t('ux20.inst.undated')}</span>
                                    <strong dir="ltr">{formatMoney(i.amount, i.currency_code)}</strong>
                                </p>
                                <History events={events.filter((e) => e.instrument_id === i.id)} />
                                {can.manage && (NEXT[i.state] ?? []).length > 0 && (
                                    <div className="mt-2 flex flex-wrap gap-2">{(NEXT[i.state] ?? []).map((to) => <Button key={to} size="sm" variant="outline" disabled={moving !== null} loading={moving === i.id} onClick={() => move(i, to)}>{state(to)}</Button>)}</div>
                                )}
                            </article>
                        ))}
                        <TablePager links={instruments.links} from={instruments.from} to={instruments.to} total={instruments.total} />
                    </>
                )}
            </div>
        </ApplicationShell>
    );
}

/** Recorded lifecycle events as a compact timeline (nothing is inferred). */
function History({ events }: { events: Props['events'] }) {
    const { t } = useI18n();
    if (events.length === 0) return null;
    return (
        <details className="mt-1 text-[12px] text-ink-muted">
            <summary className="cursor-pointer select-none hover:text-ink">{t('ux20.inst.history')} ({events.length})</summary>
            <ol className="mt-1 space-y-1 border-s border-line ps-3">
                {events.map((e, n) => <li key={n}>{formatBusinessDate(e.event_date)} · {t(`fc4.inst.state.${e.to_state}` as TranslationKey)}{e.note ? ` (${e.note})` : ''}</li>)}
            </ol>
        </details>
    );
}
