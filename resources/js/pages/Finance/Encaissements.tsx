import { withFinanceReturn } from '@/components/shell/FinanceReturnLink';
import { ParentTabs, useCurrentPath, useQueryParams, useSection } from '@/components/finance/FinanceClientsKit';
import FinanceFilters, { type FinancePosition, type FinanceStore } from '@/components/finance/FinanceFilters';
import { ChoiceFilter } from '@/components/ui/AdvancedFilterBar';
import PageHeader from '@/components/ui/PageHeader';
import EmptyState from '@/components/ui/EmptyState';
import DocBadge from '@/components/ui/DocBadge';
import { ComparisonLine, MoneyLines, SubTabs } from '@/components/finance/FinanceUi';
import { SegmentedBar } from '@/components/finance/FinanceUi';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { Button, ButtonLink } from '@/components/ui/Button';
import { formatBusinessDate, formatMoney, formatRoundingDifference } from '@/utils/format';
import { label, paymentMethodLabel } from '@/utils/labels';
import type { SharedPageProps } from '@/types/app';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

type Movement = {
    id: string; reference: string; date: string; type: 'collection' | 'advance'; type_label: string; customer: string; customer_id: number | null; payment_id: number;
    orders: { id: number; number: string }[]; invoices: { id: number; number: string }[]; method_label: string; account: string; incoming: string; currency_code: string;
    external_reference: string | null; unallocated: string | null; instrument_note: string | null;
    nature: 'order_payment' | 'customer_settlement' | null; allocation_state: 'allocated' | 'partial' | 'unallocated' | null; allocated: string | null; pre_invoice: boolean;
};
type Reversed = { id: number; reference: string; date: string; method_label: string; amount: string; currency_code: string; account: string; customer: string; customer_id: number | null; reversed_at: string | null; reason: string | null };
type RefundRow = {
    id: number;
    refund_number: string;
    refund_date: string;
    method: string;
    amount: string;
    currency_code?: string;
    reason: string;
    original_payment: { id: number; payment_number: string } | null;
    financial_account: { id: number; name: string; code: string; type: string } | null;
    order: { id: number; order_number: string; customer_name: string | null; customer_company: string | null } | null;
};
type Origin = { type: 'credit_note' | 'return' | 'exchange'; id: number; number: string | null; reason: string | null };
type Obligation = { invoice_id: number | null; invoice_number: string | null; sales_order_id: number; order_number: string; customer_id: number | null; customer: string; currency_code: string; amount: string; refundable: string; rounding_difference: string; origins: Origin[] };
type ObligationSplit = { owed: string; refundable: string; rounding_difference: string; rounding_documents: number };
type Flow = { gross: string; refunds: string; net: string };
type LinkData = { url: string | null; label: string; active: boolean };
type Paged<T> = { data: T[]; links: LinkData[]; total: number; from?: number | null; to?: number | null };
type RegisterFilters = { search?: string; method?: string; financial_account_id?: number; type?: string; status?: string };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    stores: FinanceStore[];
    register: Paged<Movement | Reversed> | null;
    registerFilters: RegisterFilters;
    registerTotals: { gross: string; gross_by_currency: Record<string, string>; count: number; advances: string; advances_by_currency: Record<string, string>; reversed_count: number } | null;
    flows: Record<string, Flow>;
    previousFlows: Record<string, Flow>;
    previousPeriodLabel: string;
    obligationsByCurrency: Record<string, string> | null;
    obligationsSplit: Record<string, ObligationSplit> | null;
    accounts: { id: number; name: string }[];
    methods: { value: string; label: string }[];
    refunds: Paged<RefundRow>;
    obligations: Paged<Obligation> | null;
    obligationsTotal: string | null;
    asOf: string;
    position: FinancePosition;
    summary: { gross: string; refunds: string; net: string; count: number };
    settlementCustomers: { id: number; display_name: string }[];
    can: { newSettlement: boolean; accounts: boolean };
};

/** Original nature (how the money arrived) and current allocation state (what it settles today) are two separate facts. */
function NatureCell({ m }: { m: Movement }) {
    const { t } = useI18n();
    const rest = Number(m.unallocated ?? 0) > 0 ? m.unallocated! : String(Math.max(0, Number(m.incoming) - Number(m.allocated ?? 0)).toFixed(4));
    const alloc = m.allocation_state === 'allocated' ? t('ux20.reg.alloc.allocated')
        : m.allocation_state === 'partial' ? t('ux20.reg.alloc.partial').replace('{amount}', formatMoney(rest, m.currency_code))
            : t('ux20.reg.alloc.unallocated').replace('{amount}', formatMoney(m.incoming, m.currency_code));
    const tone = m.allocation_state === 'allocated' ? 'positive' : m.allocation_state === 'partial' ? 'warning' : 'info';
    return (
        <div className="flex flex-col items-start gap-1">
            <DocBadge tone={tone}>{alloc}</DocBadge>
            <span className="text-[12px] text-ink-faint">{m.nature === 'customer_settlement' ? t('ux20.reg.type.advance') : t('ux20.reg.type.collection')}{m.pre_invoice ? ` · ${t('ux20.reg.preInvoice')}` : ''}</span>
        </div>
    );
}

/** One start action: pick the customer and land directly on the (already open) settlement form of their account. */
function NewPayment({ customers }: { customers: { id: number; display_name: string }[] }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [value, setValue] = useState('');
    const input = useRef<HTMLInputElement>(null);
    useEffect(() => { if (open) input.current?.focus(); }, [open]);
    const go = (name: string) => {
        setValue(name);
        const match = customers.find((c) => c.display_name === name);
        if (match) router.get(`/finance/clients/comptes/${match.id}`, { section: 'payments', new: '1' });
    };
    return (
        <div className="relative">
            <Button type="button" size="sm" onClick={() => setOpen((v) => !v)} aria-expanded={open} aria-haspopup="dialog">+ {t('ux20.new.payment')}</Button>
            {open && (
                <div role="dialog" aria-label={t('ux20.new.payment')} className="surface-card absolute end-0 z-30 mt-2 w-72 p-3 shadow-lg" onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}>
                    <label className="flex flex-col gap-1 text-[13px] text-ink-muted">{t('ux20.new.search')}
                        <input ref={input} list="ux20-customers" className="control-input h-9 px-2" value={value} placeholder={t('ux20.new.pickCustomer')} onChange={(e) => go(e.target.value)} autoComplete="off" />
                    </label>
                    <datalist id="ux20-customers">{customers.map((c) => <option key={c.id} value={c.display_name} />)}</datalist>
                </div>
            )}
        </div>
    );
}

const lines = (amounts: Record<string, string>) => Object.entries(amounts).map(([currency, value]) => ({ currency, value }));

/** Month flows of the whole period and store (never narrowed by the register filters), one block per currency. */
function FlowSummary({ flows, previous, previousLabel, periodLabel }: { flows: Record<string, Flow>; previous: Record<string, Flow>; previousLabel: string; periodLabel: string }) {
    const { t } = useI18n();
    const currencies = Object.keys(flows).length > 0 ? Object.keys(flows) : Object.keys(previous);
    const zero: Flow = { gross: '0.0000', refunds: '0.0000', net: '0.0000' };
    return (
        <section className="surface-card mb-4 p-4" aria-label={t('ux07.flows.title')}>
            <h2 className="text-sm font-semibold text-ink">{t('ux07.flows.title')} · {periodLabel}</h2>
            <p className="text-[12px] text-ink-muted">{t('ux07.flows.scope')}</p>
            {currencies.length === 0 && <p className="mt-3 text-[13px] text-ink-muted">{t('ux07.flows.none')}</p>}
            {currencies.map((currency) => {
                const flow = flows[currency] ?? zero;
                const before = previous[currency] ?? zero;
                return (
                    <div key={currency} className="mt-3 grid items-center gap-3 border-t border-line pt-3 md:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
                        <div>
                            <p className="text-[12px] text-ink-muted">{t('ux07.flows.net')} ({currency})</p>
                            <p className="metric-value text-2xl font-semibold text-ink" dir="ltr">{formatMoney(flow.net, currency)}</p>
                            <ComparisonLine current={flow.net} previous={before.net} previousLabel={previousLabel} />
                        </div>
                        {Number(flow.gross) > 0 && Number(flow.net) >= 0 ? (
                            <SegmentedBar currency={currency} label={t('ux07.flows.composition')} segments={[
                                { key: 'net', label: t('ux07.flows.net'), value: flow.net, tone: 'positive' },
                                { key: 'refunds', label: t('ux07.flows.refunds'), value: flow.refunds, tone: 'danger' },
                            ]} />
                        ) : (
                            <dl className="text-[13px]">
                                <div className="flex justify-between gap-3"><dt className="text-ink-muted">{t('ux07.flows.gross')}</dt><dd dir="ltr">{formatMoney(flow.gross, currency)}</dd></div>
                                <div className="flex justify-between gap-3"><dt className="text-ink-muted">{t('ux07.flows.refunds')}</dt><dd dir="ltr">{formatMoney(flow.refunds, currency)}</dd></div>
                            </dl>
                        )}
                    </div>
                );
            })}
        </section>
    );
}

export default function FinanceEncaissements({ organization, period, periodLabel, storeId, stores, register, registerFilters, registerTotals, accounts, methods, refunds, obligations, obligationsByCurrency, obligationsSplit, flows, previousFlows, previousPeriodLabel, asOf, position, settlementCustomers, can }: Props) {
    const { t } = useI18n();
    const path = useCurrentPath();
    const page = usePage<SharedPageProps>();
    const current = page.url;
    // Store-scoped cashier register: kept as an entry point (its own permission and store scope), not duplicated here.
    const canListPayments = page.props.tenant.permissions.includes('payments.view') && page.props.tenant.store !== null;
    // One authoritative register: the legacy "monthly" section is the same register and is shown as "settlements".
    const section = useSection(['settlements', 'monthly', 'refunds'] as const, 'settlements') === 'refunds' ? 'refunds' : 'settlements';
    const refundView = useQueryParams().get('view') === 'obligations' ? 'obligations' : 'done';
    const reversedView = registerFilters.status === 'reversed';
    const filtered = ['search', 'method', 'financial_account_id', 'type'].some((key) => Boolean(registerFilters[key as keyof RegisterFilters]));
    const [linked, setLinked] = useState(false);
    const scope = { section, month: period, store_id: storeId ? String(storeId) : '' };
    const apply = (next: Partial<Record<keyof RegisterFilters, string | undefined>>) => {
        const merged: Record<string, string | undefined> = { ...registerFilters, ...next } as Record<string, string | undefined>;
        const clean = Object.fromEntries(Object.entries(merged).filter(([, v]) => v !== undefined && v !== ''));
        router.get(path, { ...scope, ...clean }, { preserveState: true, preserveScroll: true });
    };
    const [search, setSearch] = useState(registerFilters.search ?? '');
    useEffect(() => {
        if (search === (registerFilters.search ?? '')) return;
        const timer = window.setTimeout(() => apply({ search: search.trim() || undefined }), 350);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);
    const customerLink = (name: string, id: number | null) => (id && can.accounts ? <Link href={withFinanceReturn(`/finance/clients/comptes/${id}?section=summary`, current)} className="hover:underline">{name}</Link> : <>{name}</>);
    const rows = (register?.data ?? []) as (Movement | Reversed)[];
    const filterExtra = { section, ...Object.fromEntries(Object.entries(registerFilters).filter(([, v]) => v !== undefined && v !== '')) } as Record<string, string | number>;

    return (
        <ApplicationShell wide>
            <Head title={`${t('nav.fin.payments')} — Finance`} />
            <PageHeader title={t('nav.fin.payments')} description={`${organization.name} · ${periodLabel}`} actions={<>{canListPayments && <ButtonLink href="/payments" size="sm" variant="outline">{t('nav.customerPayments')}</ButtonLink>}{can.newSettlement && <NewPayment customers={settlementCustomers} />}</>} />
            <ParentTabs group="collections" active={section} />
            <FinanceFilters path={path} extra={section === 'refunds' ? { section, ...(refundView === 'obligations' ? { view: 'obligations' } : {}) } : filterExtra} period={period} storeId={storeId} stores={stores}
                position={section === 'refunds' && refundView === 'obligations' ? position : undefined}>
                {section === 'settlements' && (
                    <>
                        <label className="flex min-w-[14rem] flex-1 flex-col gap-1 text-[12px] font-medium text-ink-muted">{t('common.search')}
                            <input type="search" className="control-input h-9 px-2 text-sm" value={search} placeholder={t('ux20.reg.search')} onChange={(e) => setSearch(e.target.value)} />
                        </label>
                        <ChoiceFilter label={t('finance.cash.filterMethod')} allLabel={t('finance.cash.allMethods')} options={methods.map((m) => ({ value: m.value, label: m.label }))} value={registerFilters.method} onChange={(v) => apply({ method: v })} />
                        <ChoiceFilter label={t('finance.cash.filterAccount')} allLabel={t('finance.cash.allAccounts')} options={accounts.map((a) => ({ value: String(a.id), label: a.name }))}
                            value={registerFilters.financial_account_id ? String(registerFilters.financial_account_id) : undefined} onChange={(v) => apply({ financial_account_id: v })} />
                        <ChoiceFilter label={t('ux20.reg.type')} allLabel={t('ux20.reg.allTypes')} options={[{ value: 'collection', label: t('ux20.reg.type.collection') }, { value: 'advance', label: t('ux20.reg.type.advance') }]}
                            value={registerFilters.type} onChange={(v) => apply({ type: v })} />
                        <ChoiceFilter label={t('ux20.reg.status')} allLabel={t('ux20.reg.status.posted')} options={[{ value: 'reversed', label: t('ux20.reg.status.reversed') }]} value={registerFilters.status} onChange={(v) => apply({ status: v })} />
                    </>
                )}
            </FinanceFilters>

            {section === 'settlements' && <FlowSummary flows={flows} previous={previousFlows} previousLabel={previousPeriodLabel} periodLabel={periodLabel} />}
            {section === 'settlements' && registerTotals && !reversedView && (
                <div className="mb-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 text-[13px]">
                    <p className="flex flex-wrap items-center gap-x-3 text-ink-muted" aria-live="polite">
                        <span>{(filtered ? t('ux07.reg.selection') : t('ux07.reg.all')).replace('{count}', String(registerTotals.count))}</span>
                        <MoneyLines amounts={lines(registerTotals.gross_by_currency)} strong />
                        {Object.keys(registerTotals.advances_by_currency).length > 0 && <span className="flex items-center gap-2">{t('ux07.reg.ofWhichAdvances')}<MoneyLines amounts={lines(registerTotals.advances_by_currency)} /></span>}
                    </p>
                    <div className="flex items-center gap-3">
                        {registerTotals.reversed_count > 0 && <Link className="text-warning underline underline-offset-4" href={`${path}?${new URLSearchParams({ ...scope, status: 'reversed' }).toString()}`}>{t('ux07.reg.reversedCount').replace('{count}', String(registerTotals.reversed_count))}</Link>}
                        <label className="hidden items-center gap-1.5 text-ink-muted md:flex"><input type="checkbox" checked={linked} onChange={(e) => setLinked(e.target.checked)} />{t('ux07.reg.linked')}</label>
                    </div>
                </div>
            )}

            {section === 'settlements' && reversedView && <p className="mb-3 rounded-field border border-warning/30 bg-warning-soft px-3 py-2 text-[13px] text-warning">{t('ux20.reg.reversedBanner')}</p>}
            {section === 'settlements' && (
                <>
                    <TableShell label={t('finance.collections.title')} state={rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('ux20.reg.noMatch')} className="hidden md:block"
                        footer={register && rows.length > 0 ? <TablePager links={register.links} from={register.from} to={register.to} total={register.total} /> : undefined}>
                        {reversedView ? (
                            <table className="erp-table min-w-[820px] text-sm">
                                <thead><tr><th className="px-3 py-2.5">{t('common.date')}</th><th className="px-3 py-2.5">{t('common.reference')}</th><th className="px-3 py-2.5">{t('common.customer')}</th><th className="px-3 py-2.5">{t('ux20.reg.reversedOn')}</th><th className="px-3 py-2.5">{t('ux20.reg.reason')}</th><th className="num px-3 py-2.5">{t('common.amount')}</th></tr></thead>
                                <tbody>{(rows as Reversed[]).map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-3 py-2 text-ink-muted">{formatBusinessDate(r.date)}</td>
                                        <td className="bidi-isolate px-3 py-2 font-medium" dir="ltr"><Link href={withFinanceReturn(`/payments/${r.id}`, current)}>{r.reference}</Link></td>
                                        <td className="px-3 py-2">{customerLink(r.customer, r.customer_id)}</td>
                                        <td className="px-3 py-2 text-ink-muted">{r.reversed_at ? formatBusinessDate(r.reversed_at) : '—'}</td>
                                        <td className="max-w-xs truncate px-3 py-2 text-ink-muted" title={r.reason ?? ''}>{r.reason ?? '—'}</td>
                                        <td className="num px-3 py-2 text-ink-faint line-through" dir="ltr">{formatMoney(r.amount, r.currency_code)}</td>
                                    </tr>))}</tbody>
                            </table>
                        ) : (
                            <table className="erp-table min-w-[900px] text-sm">
                                <thead><tr><th className="px-3 py-2.5">{t('common.reference')}</th><th className="px-3 py-2.5">{t('common.customer')}</th><th className="px-3 py-2.5">{t('common.date')}</th>
                                    <th className="px-3 py-2.5">{t('finance.collections.methodAccount')}</th><th className="px-3 py-2.5" title={t('ux20.reg.natureHelp')}>{t('ux20.reg.alloc')}</th>
                                    {linked && <th className="px-3 py-2.5">{t('ux07.reg.linked')}</th>}<th className="num px-3 py-2.5">{t('common.amount')}</th></tr></thead>
                                <tbody>{(rows as Movement[]).map((m) => (
                                    <tr key={m.id}>
                                        <td className="px-3 py-2"><Link className="bidi-isolate font-medium" dir="ltr" href={withFinanceReturn(`/payments/${m.payment_id}`, current)}>{m.reference}</Link>
                                            {m.external_reference && <p className="text-[12px] text-ink-faint" dir="ltr">{m.external_reference}</p>}
                                            {m.instrument_note && <p className="text-[12px] text-ink-faint">{m.instrument_note}</p>}</td>
                                        <td className="px-3 py-2">{customerLink(m.customer, m.customer_id)}</td>
                                        <td className="whitespace-nowrap px-3 py-2 text-ink-muted">{formatBusinessDate(m.date)}</td>
                                        <td className="px-3 py-2 text-ink-muted">{m.method_label}<span className="block text-[12px] text-ink-faint">{m.account}</span></td>
                                        <td className="px-3 py-2"><NatureCell m={m} /></td>
                                        {linked && <td className="px-3 py-2 text-[13px]">
                                            {m.orders.length === 0 && m.invoices.length === 0 ? <span className="text-ink-faint">—</span> : <>
                                                {m.orders.map((o) => <Link key={o.id} className="me-2 hover:underline" href={withFinanceReturn(`/sales/orders/${o.id}`, current)}>{o.number}</Link>)}
                                                {m.invoices.map((i) => <Link key={i.id} className="me-2 text-ink-muted hover:underline" href={withFinanceReturn(`/invoices/${i.id}`, current)}>{i.number}</Link>)}</>}
                                        </td>}
                                        <td className="num whitespace-nowrap px-3 py-2 font-medium" dir="ltr">{formatMoney(m.incoming, m.currency_code)}</td>
                                    </tr>))}</tbody>
                            </table>
                        )}
                    </TableShell>
                    <div className="space-y-3 md:hidden">
                        {rows.length === 0 ? <EmptyState compact title={t('ux20.reg.noMatch')} /> : (
                            <>
                                <ul className="space-y-2">{rows.map((r) => {
                                    const m = r as Movement;
                                    const rev = r as Reversed;
                                    return (
                                        <li key={reversedView ? rev.id : m.id} className="surface-card p-3">
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="min-w-0">
                                                    <Link href={withFinanceReturn(`/payments/${reversedView ? rev.id : m.payment_id}`, current)} className="block truncate text-sm font-semibold" dir="ltr">{r.reference}</Link>
                                                    <p className="truncate text-[13px] text-ink-muted">{customerLink(r.customer, r.customer_id)}</p>
                                                </div>
                                                <p className="metric-value shrink-0 text-sm font-semibold" dir="ltr">{formatMoney(reversedView ? rev.amount : m.incoming, r.currency_code)}</p>
                                            </div>
                                            <p className="mt-1 text-[12px] text-ink-muted">{formatBusinessDate(r.date)} · {r.method_label}{!reversedView && <> · {m.account}</>}</p>
                                            {!reversedView && <div className="mt-1"><NatureCell m={m} /></div>}
                                        </li>
                                    );
                                })}</ul>
                                {register && <TablePager links={register.links} from={register.from} to={register.to} total={register.total} />}
                            </>
                        )}
                    </div>
                </>
            )}

            {section === 'refunds' && (
                <>
                    <SubTabs label={t('finance.collections.refunds')} active={refundView} items={(['obligations', 'done'] as const).map((v) => ({
                        key: v, label: v === 'done' ? t('p3.ref.done') : t('p3.ref.obligations'),
                        href: `${path}?section=refunds&view=${v}&month=${period}${storeId ? `&store_id=${storeId}` : ''}`,
                    }))} />
                    <div className="mb-3 flex flex-wrap items-center gap-x-3 text-[13px] text-ink-muted">
                        <span>{refundView === 'done' ? `${t('ux20.ref.executed')} · ${periodLabel}` : t('p3.ref.total')}</span>
                        {(() => {
                            const amounts = refundView === 'done'
                                ? Object.entries(flows).filter(([, f]) => Number(f.refunds) !== 0).map(([currency, f]) => ({ currency, value: f.refunds }))
                                : lines(obligationsByCurrency ?? {});
                            return amounts.length === 0 ? <span className="font-semibold text-ink">{t('ux07.ref.none')}</span> : <MoneyLines strong amounts={amounts} />;
                        })()}
                        {refundView === 'obligations' && obligationsSplit && (() => {
                            // UAT-FIX-03: what can be paid out now vs sub-minor-unit rounding differences (kept, never written off).
                            const split = Object.entries(obligationsSplit);
                            const rounding = split.filter(([, v]) => Number(v.rounding_difference) !== 0);
                            return rounding.length === 0 ? null : (
                                <>
                                    <span className="flex items-center gap-2">{t('uat3.obl.refundable')}<MoneyLines amounts={split.map(([currency, v]) => ({ currency, value: v.refundable }))} /></span>
                                    <span className="flex items-center gap-2" title={t('uat3.obl.roundingHelp')}>{t('uat3.obl.rounding')}<bdi dir="ltr">{rounding.map(([currency, v]) => formatRoundingDifference(v.rounding_difference, currency)).join(' · ')}</bdi></span>
                                </>
                            );
                        })()}
                    </div>
                </>
            )}

            {section === 'refunds' && refundView === 'obligations' && (
                <section aria-labelledby="obl-title">
                    <h2 id="obl-title" className="sr-only">{t('p3.ref.obligations')}</h2>
                    <p className="mb-3 text-[13px] text-ink-muted">{t('p3.ref.obligationsHelp').replace('{date}', formatBusinessDate(asOf))}</p>
                    <TableShell label={t('p3.ref.obligations')} state={!obligations || obligations.data.length === 0 ? 'empty' : 'ready'} emptyTitle={t('p3.ref.empty')}
                        footer={obligations && obligations.data.length > 0 ? <TablePager links={obligations.links} from={obligations.from} to={obligations.to} total={obligations.total} /> : undefined}>
                        <table className="erp-table min-w-[820px]">
                            <thead><tr><th className="px-4 py-2.5">{t('common.customer')}</th><th className="px-4 py-2.5">{t('p3.ref.col.source')}</th><th className="px-4 py-2.5">{t('ux07.ref.origin')}</th><th className="num px-4 py-2.5">{t('common.amount')}</th><th className="px-4 py-2.5"><span className="sr-only">{t('common.actions')}</span></th></tr></thead>
                            <tbody>
                                {(obligations?.data ?? []).map((o) => (
                                    <tr key={o.sales_order_id}>
                                        <td className="px-4 py-2.5">{o.customer_id && can.accounts ? <Link href={withFinanceReturn(`/finance/clients/comptes/${o.customer_id}?section=summary`, current)}>{o.customer}</Link> : o.customer}</td>
                                        <td className="px-4 py-2.5">{o.invoice_id === null ? <span className="text-ink-muted">{t('fc.m.notInvoiced')}</span> : <Link href={withFinanceReturn(`/invoices/${o.invoice_id}`, current)}>{o.invoice_number}</Link>} · <Link href={withFinanceReturn(`/sales/orders/${o.sales_order_id}`, current)}>{o.order_number}</Link></td>
                                        <td className="px-4 py-2.5 text-[13px]">
                                            {o.origins.length === 0 ? <span className="text-ink-muted">{t('ux07.ref.originNone')}</span> : (
                                                <ul>{o.origins.map((origin) => (
                                                    <li key={`${origin.type}-${origin.id}`}>
                                                        <span className="text-ink-muted">{t(`ux07.ref.origin.${origin.type}`)}</span>{' '}
                                                        {origin.type === 'credit_note'
                                                            ? <Link className="hover:underline" href={withFinanceReturn(`/credit-notes/${origin.id}`, current)}><bdi dir="ltr">{origin.number}</bdi></Link>
                                                            : <bdi dir="ltr">{origin.number}</bdi>}
                                                        {origin.reason && <span className="block max-w-xs truncate text-[12px] text-ink-faint" title={origin.reason}>{origin.reason}</span>}
                                                    </li>))}</ul>
                                            )}
                                        </td>
                                        <td className="num px-4 py-2.5 font-medium">
                                            <span dir="ltr">{formatMoney(o.amount, o.currency_code)}</span>
                                            {Number(o.rounding_difference) !== 0 && (
                                                <span className="block text-[12px] font-normal text-ink-muted" title={t('uat3.obl.roundingHelp')}>
                                                    {t('uat3.obl.refundable')} <bdi dir="ltr">{formatMoney(o.refundable, o.currency_code)}</bdi> · {t('uat3.obl.rounding')} <bdi dir="ltr">{formatRoundingDifference(o.rounding_difference, o.currency_code)}</bdi>
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2.5 text-end"><Link className="text-[13px] underline" href={withFinanceReturn(`/sales/orders/${o.sales_order_id}`, current)}>{t('p3.ref.openOrder')}</Link></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </TableShell>
                </section>
            )}

            {section === 'refunds' && refundView === 'done' && (
            <section aria-labelledby="refunds-title">
                <h2 id="refunds-title" className="sr-only">{t('finance.collections.refunds')}</h2>
                <TableShell
                    label={t('finance.collections.refunds')}
                    state={refunds.data.length === 0 ? 'empty' : 'ready'}
                    emptyTitle={t('finance.collections.noRefund')}
                    footer={refunds.data.length === 0 ? undefined : <TablePager links={refunds.links} from={refunds.from} to={refunds.to} total={refunds.total} />}
                >
                    <table className="erp-table min-w-[820px]">
                            <thead>
                                <tr>
                                    <th className="px-4 py-2.5">{t('finance.collections.refundNumber')}</th>
                                    <th className="px-4 py-2.5">{t('common.date')}</th>
                                    <th className="px-4 py-2.5">{t('finance.collections.originalPayment')}</th>
                                    <th className="px-4 py-2.5">{t('finance.collections.methodAccount')}</th>
                                    <th className="px-4 py-2.5">{t('finance.collections.order')}</th>
                                    <th className="px-4 py-2.5">{t('finance.collections.reason')}</th>
                                    <th className="num px-4 py-2.5">{t('finance.collections.outflow')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {refunds.data.map((refund) => (
                                    <tr key={refund.id}>
                                        <td className="bidi-isolate px-4 py-2.5 font-medium text-ink" dir="ltr">{refund.refund_number}</td>
                                        <td className="px-4 py-2.5 text-ink-muted">{formatBusinessDate(refund.refund_date)}</td>
                                        <td className="px-4 py-2.5">{refund.original_payment ? <Link className="bidi-isolate hover:underline" dir="ltr" href={withFinanceReturn(`/payments/${refund.original_payment.id}`, current)}>{refund.original_payment.payment_number}</Link> : '—'}</td>
                                        <td className="px-4 py-2.5 text-ink-muted">{label(paymentMethodLabel, refund.method)} · {refund.financial_account?.name ?? '—'}</td>
                                        <td className="px-4 py-2.5">{refund.order ? <Link href={withFinanceReturn(`/sales/orders/${refund.order.id}`, current)}>{refund.order.order_number}</Link> : '—'}</td>
                                        <td className="px-4 py-2.5 text-ink-muted">{refund.reason}</td>
                                        <td className="num px-4 py-2.5 font-medium text-danger" dir="ltr">− {formatMoney(refund.amount, refund.currency_code)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                </TableShell>
            </section>
            )}
        </ApplicationShell>
    );
}
