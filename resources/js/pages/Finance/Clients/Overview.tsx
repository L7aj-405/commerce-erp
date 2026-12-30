import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import { Amount, Disclosure, FinancePageHeader, Kpi, KpiGroup, MiniBars, MoneyLines, SegmentedBar } from '@/components/finance/FinanceUi';
import type { CurrencyAmount } from '@/components/finance/FinanceUi';
import FinanceFilters, { type FinancePosition, type FinanceStore } from '@/components/finance/FinanceFilters';
import { Alert } from '@/components/ui/Alert';
import { ArrowRightIcon, CircleAlertIcon, ClockAlertIcon, FileTextIcon, HistoryIcon, LandmarkIcon, ShieldCheckIcon, UndoIcon, WalletIcon } from '@/components/ui/icons';
import { SkeletonText } from '@/components/ui/Skeleton';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate, formatMoney, isMoneyPositive, type MoneyValue } from '@/utils/format';
import { Deferred, Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

type Balance = { receivable: string; unbilled: string; overdue: string; upcoming: string; undated: string; total: string; customer_total: string; anonymous_total: string; customer_overdue: string; customer_undated: string };
type WorkCustomer = { customer_id: number; customer: string; overdue: string; total: string };
type Dashboard = {
    flows: { sales_ht: MoneyValue; sales_ttc_net: MoneyValue; billing_net_ttc: MoneyValue; collections_gross: MoneyValue; refunds: MoneyValue; collections_net: MoneyValue; receipts_by_currency: Record<string, { gross: string; refunds: string; net: string }> };
    balances: { as_of: string; kind: FinancePosition['kind']; by_currency: Record<string, Balance>; refund_obligations: MoneyValue; refund_by_currency: Record<string, string>; refundable_by_currency?: Record<string, string>; refund_rounding_by_currency?: Record<string, string>; multi_currency_customers: number; opening_by_currency: Record<string, string> };
    work: { overdue_customers: Record<string, { count: number; top: WorkCustomer[] }>; undated_customers: Record<string, number>; promises: { open: number; due: number; without_order: number } };
    expected_collections: { by_currency: Record<string, string>; window: string; reference_date: string };
    current_state: { as_of: string; advances: Record<string, string>; pending_instruments: Record<string, string>; credit_alerts: { over_limit: number; blocked: number; with_overdue: number } };
    trend: { currency: string; points: { month: string; sales: string; collections: string }[] }[];
    truncated: boolean;
};
type Invoicing = { counts: Record<string, number>; indicators: { currency_code: string; count: number; net: string; outstanding: string }[] };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    stores: FinanceStore[];
    dashboard: Dashboard;
    position: FinancePosition;
    invoicing?: Invoicing;
    can: { accounts: boolean; advances: boolean; receivables: boolean };
};

const positive = (value: string | null | undefined) => value !== null && value !== undefined && Number(value) > 0;
const fill = (text: string, values: Record<string, string | number>) => Object.entries(values).reduce((out, [key, value]) => out.replaceAll(`{${key}}`, String(value)), text);

/** One line of the work list: what to do, how much, where to do it. The whole row is the link. */
function TodoRow({ icon, title, detail, value, href, children }: { icon: ReactNode; title: string; detail?: ReactNode; value?: ReactNode; href?: string; children?: ReactNode }) {
    const { t } = useI18n();
    const body = (
        <>
            <span aria-hidden="true" className="grid size-9 shrink-0 place-items-center rounded-full bg-sage text-ink-muted [&_svg]:size-[18px]">{icon}</span>
            <span className="min-w-0 flex-1">
                <span className="block text-sm font-medium text-ink">{title}</span>
                {detail && <span className="mt-0.5 block text-[13px] leading-5 text-ink-muted">{detail}</span>}
            </span>
            {value && <span className="shrink-0 text-end text-sm">{value}</span>}
            {href && <span aria-hidden="true" className="shrink-0 text-ink-faint rtl:rotate-180"><ArrowRightIcon size={16} /></span>}
        </>
    );
    return (
        <li className="py-3 first:pt-0 last:pb-0">
            {href ? (
                <Link href={href} aria-label={`${title} — ${t('fin.home.todo.open')}`} className="-mx-2 flex items-center gap-3 rounded-lg px-2 py-1 transition-soft hover:bg-sage focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">{body}</Link>
            ) : (
                <div className="flex items-center gap-3">{body}</div>
            )}
            {children && <div className="ms-12 mt-1">{children}</div>}
        </li>
    );
}

/**
 * UX-R05 — Accueil of Finance clients. A READING surface with four questions, in this order: how much is still owed (and when),
 * what needs me today, what money sits outside that debt, what happened this month. Every figure is produced by the backend services
 * behind the detail pages (nothing is calculated here); every indicator opens the register that holds its underlying rows.
 * Currencies are separate lines, never added or ranked against each other; a missing figure is a dash, never a zero.
 */
export default function FinanceClientsOverview({ organization, period, periodLabel, storeId, stores, dashboard, position, invoicing, can }: Props) {
    const { t } = useI18n();
    const shows = useFinanceFeature();
    const b = dashboard.balances;
    const w = dashboard.work;
    const cs = dashboard.current_state;
    const currencies = Object.keys(b.by_currency).sort();
    const multi = currencies.length > 1;

    // Drill-downs carry the same store, month and position date as this page, so a destination reconciles with its indicator.
    const scope = (extra: Record<string, string> = {}) => {
        const q = new URLSearchParams({ month: period, ...extra });
        if (storeId) q.set('store_id', String(storeId));
        if (position.explicit) q.set('as_of', position.date);
        return q.toString();
    };
    const to = (path: string, extra?: Record<string, string>) => `${path}?${scope(extra)}`;
    const aging = can.receivables ? to('/finance/clients/creances', { section: shows('fin.collection.aging') ? 'aging' : 'receivables' }) : undefined;
    const accountHref = (id: number) => (can.accounts ? `/finance/clients/comptes/${id}?section=summary` : undefined);
    const money = (value: string, currency: string) => formatMoney(value, currency);
    const lines = (map: Record<string, string>): CurrencyAmount[] => Object.entries(map).filter(([, v]) => positive(v)).map(([currency, value]) => ({ currency, value }));
    // UAT-FIX-03: a to-do only lists what can actually be paid out; sub-minor-unit rounding differences stay on the obligations page.
    const refunds = lines(b.refundable_by_currency ?? b.refund_by_currency);
    const advances = lines(cs.advances);
    const instruments = lines(cs.pending_instruments);
    const credit = shows('fin.risk.credit') ? cs.credit_alerts.over_limit + cs.credit_alerts.blocked : 0;
    const promisesDue = shows('fin.collection.promises') ? w.promises.due : 0;

    const overdueRows = Object.entries(w.overdue_customers);
    const undatedRows = Object.entries(w.undated_customers);
    const hasTodo = overdueRows.length > 0 || promisesDue > 0 || undatedRows.length > 0;
    const nothingToDo = !hasTodo && invoicing !== undefined && (invoicing.counts.all ?? 0) === 0;

    return (
        <ApplicationShell wide>
            <Head title={`${t('nav.fin.home')} — Finance`} />
            <FinancePageHeader title={t('nav.fin.home')} context={organization.name} />
            <FinanceFilters path="/finance/clients" period={period} storeId={storeId} stores={stores} position={position} compact />
            {dashboard.truncated && <div className="mb-4"><Alert tone="warning">{t('fc2.accounts.tooMany')}</Alert></div>}

            {/* 1 — How much is still owed, and when. */}
            <section aria-labelledby="home-position" className="surface-card mb-5 p-5 sm:p-6">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="home-position" className="text-base font-semibold text-ink">{t('fin.home.position')}</h2>
                    <p className="hidden text-[13px] text-ink-muted sm:block">{t('fin.home.position.help')}</p>
                </div>
                {currencies.length === 0 && <p className="mt-4 text-sm text-ink-muted">{t('fin.home.noDebt')}</p>}
                <div className="mt-4 space-y-6">
                    {currencies.map((currency) => {
                        const c = b.by_currency[currency]!;
                        return (
                            <div key={currency}>
                                <div className="mb-3 flex flex-wrap items-baseline gap-x-4 gap-y-1">
                                    <p className="text-3xl font-semibold tracking-tight text-ink tabular-nums" dir="ltr">{money(c.total, currency)}</p>
                                    {positive(c.unbilled) && <p className="text-[13px] text-ink-muted">{fill(t('fin.home.ofWhichUnbilled'), { amount: money(c.unbilled, currency) })}</p>}
                                    {positive(c.anonymous_total) && <p className="text-[13px] text-ink-muted">{t('uat3.aging.identified')} {money(c.customer_total, currency)} · {t('uat3.aging.anonymous')} {money(c.anonymous_total, currency)}</p>}
                                </div>
                                <SegmentedBar
                                    currency={currency}
                                    label={`${t('fin.home.position')}${multi ? ` ${currency}` : ''}`}
                                    segments={[
                                        { key: 'overdue', label: t('fin.home.overdue'), value: c.overdue, tone: 'danger', href: aging },
                                        { key: 'upcoming', label: t('fin.home.upcoming'), value: c.upcoming, tone: 'info', href: aging },
                                        { key: 'undated', label: t('fin.home.undated'), value: c.undated, tone: 'muted', href: aging },
                                    ]}
                                />
                            </div>
                        );
                    })}
                </div>
                {Object.keys(b.opening_by_currency).length > 0 && (
                    <div className="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3 text-[13px]">
                        <span className="text-ink-muted">
                            {t('fin.home.opening')}
                            {storeId ? ` · ${t('fin.home.opening.allStores')}` : ''}
                        </span>
                        <span className="flex items-center gap-3">
                            <MoneyLines amounts={lines(b.opening_by_currency)} strong />
                            {can.accounts && <Link href="/finance/clients/comptes" className="font-medium text-ink underline underline-offset-4">{t('fin.home.todo.open')}</Link>}
                        </span>
                    </div>
                )}
                {b.multi_currency_customers > 0 && (
                    <p className="mt-4 rounded-lg bg-sage px-3 py-2 text-[13px] text-ink-muted">{fill(t('fin.home.multiCurrencyNote'), { n: b.multi_currency_customers })}</p>
                )}
            </section>

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                {/* 2 — What needs me today. Rows only exist when there is something to do. */}
                <section aria-labelledby="home-todo" className="surface-card p-5">
                    <h2 id="home-todo" className="mb-4 text-base font-semibold text-ink">{t('fin.home.todo')}</h2>
                    <ul className="divide-y divide-line">
                        {overdueRows.map(([currency, o]) => (
                            <TodoRow
                                key={`overdue-${currency}`}
                                icon={<ClockAlertIcon />}
                                title={fill(t('fin.home.todo.overdue'), { n: o.count })}
                                value={<Amount value={b.by_currency[currency]?.customer_overdue} currency={currency} strong tone="danger" />}
                                href={aging}
                            >
                                <Disclosure summary={t('fin.home.todo.topCustomers')}>
                                    <ul className="space-y-1">
                                        {o.top.map((customer) => (
                                            <li key={customer.customer_id} className="flex items-center justify-between gap-3 text-[13px]">
                                                {accountHref(customer.customer_id) ? <Link href={accountHref(customer.customer_id)!} className="min-w-0 truncate text-ink hover:underline">{customer.customer}</Link> : <span className="min-w-0 truncate text-ink">{customer.customer}</span>}
                                                <Amount value={customer.overdue} currency={currency} />
                                            </li>
                                        ))}
                                    </ul>
                                </Disclosure>
                            </TodoRow>
                        ))}
                        {promisesDue > 0 && (
                            <TodoRow icon={<HistoryIcon />} title={fill(t('fin.home.todo.promises'), { n: w.promises.due })} detail={fill(t('fin.home.todo.promisesHint'), { open: w.promises.open }) + (w.promises.without_order > 0 ? ` · ${fill(t('fin.home.todo.promisesNoOrder'), { n: w.promises.without_order })}` : '')} href={can.receivables ? to('/finance/clients/creances', { section: shows('fin.collection.reminders') ? 'reminders' : 'receivables' }) : undefined} />
                        )}
                        {undatedRows.map(([currency, n]) => (
                            <TodoRow key={`undated-${currency}`} icon={<CircleAlertIcon />} title={fill(t('fin.home.todo.undated'), { n })} value={<Amount value={b.by_currency[currency]?.customer_undated} currency={currency} strong />} href={aging} />
                        ))}
                        <Deferred data="invoicing" fallback={<li className="py-3"><SkeletonText lines={1} /><span className="sr-only">{t('fin.home.todo.loading')}</span></li>}>
                            {invoicing && invoicing.counts.all > 0 ? (
                                <TodoRow
                                    icon={<FileTextIcon />}
                                    title={fill(t('fin.home.todo.invoicing'), { n: invoicing.counts.all })}
                                    detail={
                                        <>
                                            {invoicing.indicators.map((i) => (
                                                <span key={i.currency_code} className="block">{fill(t('fin.home.todo.invoicingValue'), { value: money(i.net, i.currency_code), debt: money(i.outstanding, i.currency_code) })}</span>
                                            ))}
                                            {invoicing.counts.finalized > 0 && <span className="block">{fill(t('fin.home.todo.invoicingPrepaid'), { n: invoicing.counts.finalized })}</span>}
                                        </>
                                    }
                                    href={to('/finance/clients/facturation', { section: 'unbilled', u_period: 'all', u_category: 'all' })}
                                />
                            ) : (
                                <></>
                            )}
                        </Deferred>
                    </ul>
                    {nothingToDo && <p className="text-sm text-ink-muted">{t('fin.home.todo.none')}</p>}
                    {credit > 0 && (
                        <p className="mt-4 flex items-center gap-2 border-t border-line pt-3 text-[13px] text-ink-muted">
                            <ShieldCheckIcon size={16} aria-hidden="true" />
                            <Link href="/finance/clients/credit" className="hover:text-ink hover:underline">{fill(t('fin.home.credit'), { n: credit })}</Link>
                        </p>
                    )}
                </section>

                {/* 3 — Money that sits OUTSIDE the debt above. Never deducted from it. */}
                <section aria-labelledby="home-aside" className="surface-card p-5">
                    <h2 id="home-aside" className="text-base font-semibold text-ink">{t('fin.home.aside')}</h2>
                    <p className="mb-4 mt-1 text-[13px] text-ink-muted">{t('fin.home.aside.help')}</p>
                    <dl className="space-y-3">
                        {(
                            [
                                ['advances', <WalletIcon key="i" />, t('fin.home.aside.advances'), advances, can.advances ? to('/finance/clients/avances') : undefined, t('fin.home.todo.advances')],
                                ['refunds', <UndoIcon key="i" />, t('fin.home.aside.refunds'), refunds, to('/finance/clients/encaissements', { section: 'refunds', view: 'obligations' }), t('fin.home.todo.refunds')],
                                ['instruments', <LandmarkIcon key="i" />, t('fin.home.aside.instruments'), instruments, to('/finance/clients/instruments', { section: 'dues' }), ''],
                            ] as [string, ReactNode, string, CurrencyAmount[], string | undefined, string][]
                        ).filter(([key]) => key !== 'instruments' || shows('fin.payments.instruments')).map(([key, icon, label, amounts, href, action]) => (
                            <div key={key} className="flex items-center gap-3">
                                <span aria-hidden="true" className="grid size-9 shrink-0 place-items-center rounded-full bg-sage text-ink-muted [&_svg]:size-[18px]">{icon}</span>
                                <dt className="min-w-0 flex-1 text-sm text-ink">{href ? <Link href={href} className="hover:underline">{label}</Link> : label}{amounts.length > 0 && action && <span className="block text-[12px] text-ink-muted">{action}</span>}</dt>
                                <dd className="shrink-0 text-end text-sm">{amounts.length > 0 ? <MoneyLines amounts={amounts} strong /> : <span className="text-ink-faint">{t('fin.home.aside.none')}</span>}</dd>
                            </div>
                        ))}
                    </dl>
                </section>
            </div>

            {/* 4 — What happened this month: flows, independent of the position above. */}
            {(shows('fin.home.month_activity') || shows('fin.home.trend')) && (
            <section aria-labelledby="home-month" className="mt-5">
                <h2 id="home-month" className="text-base font-semibold text-ink">{fill(t('fin.home.month'), { month: periodLabel })}</h2>
                <p className="mb-3 mt-1 text-[13px] text-ink-muted">{t('fin.home.month.help')}</p>
                {shows('fin.home.month_activity') && (
                <KpiGroup label={fill(t('fin.home.month'), { month: periodLabel })}>
                    <Kpi label={t('fin.home.month.netReceipts')} href={to('/finance/clients/encaissements')} hint={isMoneyPositive(dashboard.flows.refunds) ? `${t('fin.home.month.gross')} ${formatMoney(dashboard.flows.collections_gross)} − ${t('fin.home.month.refunds')} ${formatMoney(dashboard.flows.refunds)}` : undefined}>
                        {Object.keys(dashboard.flows.receipts_by_currency).length > 1
                            ? <MoneyLines strong amounts={Object.entries(dashboard.flows.receipts_by_currency).map(([currency, f]) => ({ currency, value: f.net }))} />
                            : <Amount value={dashboard.flows.collections_net} strong />}
                    </Kpi>
                    <Kpi label={t('fin.home.month.invoicing')} href={to('/finance/clients/facturation')}>
                        <Amount value={dashboard.flows.billing_net_ttc} strong />
                    </Kpi>
                    <Kpi label={t('fin.home.month.sales')} href={to('/finance/ventes')}>
                        <Amount value={dashboard.flows.sales_ht} strong />
                    </Kpi>
                </KpiGroup>
                )}
                {shows('fin.home.trend') && (
                <div className="mt-3">
                    <Disclosure summary={t('fin.home.trend')}>
                        <div className="surface-card space-y-5 p-4">
                            {dashboard.trend.map((series) => (
                                <div key={series.currency}>
                                    {(dashboard.trend.length > 1 || series.currency !== 'MAD') && <p className="mb-2 text-[13px] font-semibold text-ink">{series.currency}</p>}
                                    <MiniBars
                                        label={`${t('fin.home.trend')} ${series.currency}`}
                                        labelA={t('fin.home.trend.sales')}
                                        labelB={t('fin.home.trend.receipts')}
                                        format={(v) => formatMoney(v, series.currency)}
                                        points={series.points.map((p) => ({ month: p.month, a: p.sales, b: p.collections }))}
                                    />
                                </div>
                            ))}
                        </div>
                    </Disclosure>
                </div>
                )}
            </section>
            )}
        </ApplicationShell>
    );
}
