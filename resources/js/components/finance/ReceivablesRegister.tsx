import { withFinanceReturn } from '@/components/shell/FinanceReturnLink';
import { Alert } from '@/components/ui/Alert';
import EmptyState from '@/components/ui/EmptyState';
import { ClockAlertIcon, ReceiptIcon, TrendUpIcon, UserIcon, WalletIcon } from '@/components/ui/icons';
import InfoTip from '@/components/ui/InfoTip';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { SharedPageProps } from '@/types/app';
import { formatBusinessDate, formatMoney, type MoneyValue } from '@/utils/format';
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useFinanceFeature } from '@/hooks/useFinanceFeature';

type Status = 'overdue' | 'upcoming' | 'undated';
type Amounts = { overdue: string; week: string; later: string; undated: string };
export type QueueRow = {
    id: number | string;
    order_number?: string;
    sale_date?: string;
    customer: string;
    customer_id: number | null;
    currency_code: string;
    total_incl_tax?: string;
    paid_amount?: string;
    outstanding: string;
    payment_status?: string;
    status: Status;
    amounts: Amounts;
    overdue_days: number;
    next_due: string | null;
    promise_date: string | null;
    promises: number;
    follow_ups: number;
    orders?: number;
    due_date?: string | null;
};
type Page<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[]; total: number; from?: number | null; to?: number | null };
export type Queue = {
    view: 'customers' | 'orders';
    filters: { search: string | null; status: string; sort: string; dir: string; view: string };
    counts: Record<'customers' | 'orders', Record<string, number>>;
    kpis: Record<string, { orders: number; customers: number; total: string; overdue: string; overdue_orders: number; week: string; later: string; undated: string }>;
    truncated: boolean;
    cap: number;
    customers: Page<QueueRow>;
};

const STATUSES = ['all', 'overdue', 'upcoming', 'undated', 'promised'] as const;
const SORTS = ['priority', 'due', 'outstanding', 'age', 'customer', 'sale'] as const;

function Kpi({ icon, label, value, helper, tone }: { icon: ReactNode; label: string; value: string; helper?: string; tone?: 'danger' | 'warning' }) {
    return (
        <div className="min-w-0 rounded-xl border border-line bg-surface px-3.5 py-2.5">
            <p className="flex items-center gap-1.5 text-[12px] font-medium text-ink-muted"><span aria-hidden="true" className={tone === 'danger' ? 'text-danger' : tone === 'warning' ? 'text-warning' : 'text-ink-faint'}>{icon}</span>{label}</p>
            <p className={`num mt-0.5 truncate text-lg font-semibold ${tone === 'danger' ? 'text-danger' : 'text-ink'}`} dir="ltr">{value}</p>
            {helper && <p className="truncate text-[11.5px] text-ink-faint">{helper}</p>}
        </div>
    );
}

/**
 * UX-22 — the receivables WORK QUEUE. Customers to chase come first (priority = oldest overdue, then overdue amount, then amount due);
 * every figure is a sum of the dated portions of the authoritative order exposure. Search, status, sort and view are server-side and
 * live in the URL; the Finance context (month, store, position date) is carried untouched.
 */
export default function ReceivablesRegister({ queue, orders, asOf, path, total }: { queue: Queue; orders: Page<QueueRow>; asOf: string; path: string; total: MoneyValue }) {
    const { t } = useI18n();
    const shows = useFinanceFeature();
    const current = usePage().url;
    const permissions = usePage<SharedPageProps>().props.tenant.permissions;
    const canCustomer = permissions.includes('customers.view');
    const canOrder = permissions.includes('sales_orders.view');
    const view = queue.view;
    const page = view === 'customers' ? queue.customers : orders;
    const counts = queue.counts[view];
    const [search, setSearch] = useState(queue.filters.search ?? '');
    const first = useRef(true);

    const apply = (patch: Record<string, string | null>) => {
        const query = new URLSearchParams(window.location.search);
        query.set('section', 'receivables');
        for (const [key, value] of Object.entries(patch)) {
            if (value === null || value === '') query.delete(key);
            else query.set(key, value);
        }
        query.delete('page');
        router.get(`${path}?${query.toString()}`, {}, { preserveScroll: true, preserveState: true, replace: true });
    };
    useEffect(() => {
        if (first.current) { first.current = false; return; }
        if ((queue.filters.search ?? '') === search.trim()) return;
        const timer = window.setTimeout(() => apply({ search: search.trim() || null }), 350);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const filtered = queue.filters.status !== 'all' || Boolean(queue.filters.search);
    const statusLabel = (s: string) => t(`ux22.status.${s}` as never);
    const customerCell = (row: QueueRow) => (row.customer_id && canCustomer
        ? <Link className="font-medium text-ink hover:underline" href={withFinanceReturn(`/finance/clients/comptes/${row.customer_id}?section=schedule`, current)}><bdi>{row.customer}</bdi></Link>
        : <span className="font-medium text-ink"><bdi>{row.customer}</bdi></span>);
    const dueCell = (row: QueueRow) => (
        <>
            {row.next_due || row.due_date ? <span className={row.status === 'overdue' ? 'text-danger' : 'text-ink-muted'}>{formatBusinessDate(row.next_due ?? row.due_date)}</span> : <span className="text-ink-faint">{t('fc2.undated')}</span>}
            {row.status === 'overdue' && <span className="block text-[11.5px] font-medium text-danger">{t('ux22.age').replace('{n}', String(row.overdue_days))}</span>}
        </>
    );
    const followCell = (row: QueueRow) => (
        <>
            {row.promise_date ? <span className="block text-[12px] text-ink-muted">{t('ux22.promise').replace('{date}', formatBusinessDate(row.promise_date))}</span> : null}
            <span className="block text-[12px] text-ink-faint">{row.follow_ups > 0 ? t('ux22.followUps').replace('{n}', String(row.follow_ups)) : (row.promise_date ? '' : t('ux22.noFollow'))}</span>
        </>
    );
    const statusBadge = (row: QueueRow) => <Badge size="sm" variant={row.status === 'overdue' ? 'danger' : row.status === 'upcoming' ? 'info' : 'neutral'}>{statusLabel(row.status)}</Badge>;
    const remind = (row: QueueRow) => shows('fin.collection.reminders') && row.customer_id && row.status === 'overdue'
        ? <Link className="rounded-md border border-line-strong px-2 py-1 text-[12px] font-medium text-ink hover:bg-sage" href={withFinanceReturn(`${path}?section=reminders&customer_id=${row.customer_id}`, current)}>{t('ux22.act.remind')}</Link> : null;

    return (
        <section aria-label={t('p3.tab.receivables')} className="space-y-3">
            {Object.entries(queue.kpis).map(([currency, k]) => (
                <div key={currency} className="grid grid-cols-2 gap-2 lg:grid-cols-5" data-testid="receivables-kpis">
                    <Kpi icon={<WalletIcon size={14} />} label={t('ux22.kpi.total')} value={formatMoney(k.total, currency)} helper={t('ux22.kpi.count').replace('{n}', String(k.customers)).replace('{m}', String(k.orders))} />
                    <Kpi icon={<ClockAlertIcon size={14} />} tone={Number(k.overdue) > 0 ? 'danger' : undefined} label={t('ux22.kpi.overdue')} value={formatMoney(k.overdue, currency)} helper={t('ux22.kpi.overdueOrders').replace('{n}', String(k.overdue_orders))} />
                    <Kpi icon={<TrendUpIcon size={14} />} label={t('ux22.kpi.week')} value={formatMoney(k.week, currency)} />
                    <Kpi icon={<ReceiptIcon size={14} />} label={t('ux22.kpi.later')} value={formatMoney(k.later, currency)} />
                    <Kpi icon={<UserIcon size={14} />} label={t('ux22.kpi.undated')} value={formatMoney(k.undated, currency)} helper={t('ux22.kpi.undatedHelp')} />
                </div>
            ))}
            {queue.truncated && <Alert tone="warning">{t('ux22.truncated').replace(/\{cap\}/g, String(queue.cap)).replace('{total}', formatMoney(total))}</Alert>}

            <div className="surface-card flex flex-wrap items-center gap-2 p-2.5">
                <div className="inline-flex rounded-lg border border-line-strong p-0.5" role="group" aria-label={t('ux22.view.label')}>
                    {(['customers', 'orders'] as const).map((v) => (
                        <button key={v} type="button" aria-pressed={view === v} onClick={() => apply({ view: v, sort: null, dir: null })}
                            className={`rounded-md px-3 py-1.5 text-[13px] font-medium ${view === v ? 'bg-ink text-surface' : 'text-ink-muted hover:text-ink'}`}>{t(`ux22.view.${v}` as never)} · {queue.counts[v].all}</button>
                    ))}
                </div>
                <label className="relative block min-w-0 flex-1 sm:min-w-64">
                    <span className="sr-only">{t('common.search')}</span>
                    <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('ux22.search')} className="control-input h-10 w-full text-sm" />
                </label>
                <label className="flex items-center gap-1.5 text-[13px] text-ink-muted">{t('ux22.sort.label')}
                    <select className="control-select h-10" value={queue.filters.sort} onChange={(e) => apply({ sort: e.target.value, dir: null })}>
                        {SORTS.filter((s) => s !== 'sale' || view === 'orders').map((s) => <option key={s} value={s}>{t(`ux22.sort.${s}` as never)}</option>)}
                    </select>
                </label>
                <button type="button" className="h-10 rounded-lg border border-line-strong px-2.5 text-[13px] text-ink-muted hover:text-ink" aria-label={t('ux22.sort.dir')} title={t('ux22.sort.dir')}
                    onClick={() => apply({ sort: queue.filters.sort, dir: queue.filters.dir === 'asc' ? 'desc' : 'asc' })}>{queue.filters.dir === 'asc' ? '↑' : '↓'}</button>
            </div>
            <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label={t('ux22.status.label')}>
                {STATUSES.map((s) => (
                    <button key={s} type="button" aria-pressed={queue.filters.status === s} onClick={() => apply({ status: s === 'all' ? null : s })}
                        className={`rounded-full border px-3 py-1 text-[13px] ${queue.filters.status === s ? 'border-ink bg-ink text-surface' : 'border-line-strong text-ink-muted hover:text-ink'}`}>
                        {statusLabel(s)} <span className="num opacity-75">{counts[s] ?? 0}</span>
                    </button>
                ))}
                <InfoTip label={t('ux22.basis.label')}>{t('ux22.basis').replace('{date}', formatBusinessDate(asOf))} {t('finance.receivables.totalDefinition')}</InfoTip>
                {filtered && <button type="button" className="ms-auto text-[13px] text-accent underline-offset-2 hover:underline" onClick={() => { setSearch(''); apply({ status: null, search: null }); }}>{t('ux22.reset')}</button>}
            </div>

            <TableShell label={t('p3.tab.receivables')} state={page.data.length === 0 ? 'empty' : 'ready'} emptyTitle={filtered ? t('ux22.empty.filtered') : t('finance.receivables.empty')} className="hidden md:block"
                footer={page.data.length === 0 ? undefined : <TablePager links={page.links} from={page.from} to={page.to} total={page.total} />}>
                {view === 'customers' ? (
                    <table className="erp-table text-sm">
                        <thead><tr>
                            <th className="px-3 py-2.5">{t('common.customer')}</th>
                            <th className="num px-3 py-2.5">{t('ux22.col.outstanding')}</th>
                            <th className="num px-3 py-2.5">{t('ux22.col.overdue')}</th>
                            <th className="px-3 py-2.5">{t('ux22.col.nextDue')}</th>
                            <th className="px-3 py-2.5">{t('ux22.col.follow')}</th>
                            <th className="px-3 py-2.5 text-end"><span className="sr-only">{t('common.actions')}</span></th>
                        </tr></thead>
                        <tbody>
                            {queue.customers.data.map((row) => (
                                <tr key={`${row.id}-${row.currency_code}`}>
                                    <td className="max-w-64 px-3 py-2.5"><div className="truncate">{customerCell(row)}</div>
                                        <button type="button" className="text-[12px] text-ink-faint hover:text-ink hover:underline" onClick={() => apply({ view: 'orders', search: row.customer, status: null, sort: null, dir: null })}>{t('ux22.act.orders').replace('{n}', String(row.orders ?? 0))}</button></td>
                                    <td className="num px-3 py-2.5 font-semibold" dir="ltr">{formatMoney(row.outstanding, row.currency_code)}</td>
                                    <td className={`num px-3 py-2.5 ${Number(row.amounts.overdue) > 0 ? 'text-danger' : 'text-ink-faint'}`} dir="ltr">{Number(row.amounts.overdue) > 0 ? formatMoney(row.amounts.overdue, row.currency_code) : '—'}</td>
                                    <td className="px-3 py-2.5">{dueCell(row)}</td>
                                    <td className="px-3 py-2.5">{followCell(row)}</td>
                                    <td className="px-3 py-2.5"><div className="flex items-center justify-end gap-1.5">{statusBadge(row)}{remind(row)}</div></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <table className="erp-table text-sm">
                        <thead><tr>
                            <th className="px-3 py-2.5">{t('ux22.col.order')}</th>
                            <th className="px-3 py-2.5">{t('common.customer')}</th>
                            <th className="px-3 py-2.5">{t('ux22.col.due')}</th>
                            <th className="num px-3 py-2.5">{t('ux22.col.outstanding')}</th>
                            <th className="px-3 py-2.5">{t('ux22.col.follow')}</th>
                            <th className="px-3 py-2.5 text-end"><span className="sr-only">{t('common.actions')}</span></th>
                        </tr></thead>
                        <tbody>
                            {orders.data.map((row) => (
                                <tr key={row.id}>
                                    <td className="whitespace-nowrap px-3 py-2.5">
                                        {canOrder ? <Link className="bidi-isolate font-medium text-ink hover:underline" dir="ltr" href={withFinanceReturn(`/sales/orders/${row.id}`, current)}>{row.order_number}</Link> : <span className="font-medium" dir="ltr">{row.order_number}</span>}
                                        <span className="block text-[12px] text-ink-faint">{formatBusinessDate(row.sale_date)}</span>
                                    </td>
                                    <td className="max-w-56 px-3 py-2.5"><div className="truncate">{customerCell(row)}</div></td>
                                    <td className="px-3 py-2.5">{dueCell(row)}</td>
                                    <td className="num px-3 py-2.5 font-semibold" dir="ltr">{formatMoney(row.outstanding, row.currency_code)}
                                        <span className="block text-[11.5px] font-normal text-ink-faint">{t('ux22.paidOf').replace('{paid}', formatMoney(row.paid_amount, row.currency_code)).replace('{total}', formatMoney(row.total_incl_tax, row.currency_code))}</span></td>
                                    <td className="px-3 py-2.5">{followCell(row)}</td>
                                    <td className="px-3 py-2.5"><div className="flex items-center justify-end gap-1.5">{statusBadge(row)}{remind(row)}</div></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </TableShell>

            {/* Mobile: stacked cards */}
            <div className="space-y-3 md:hidden">
                {page.data.length === 0 ? <EmptyState compact title={filtered ? t('ux22.empty.filtered') : t('finance.receivables.empty')} /> : (
                    <>
                        <ul className="space-y-2.5">
                            {page.data.map((row) => (
                                <li key={`${row.id}-${row.currency_code}`} className="surface-card p-3.5">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="truncate text-sm">{customerCell(row)}</div>
                                            {view === 'orders' && <p className="text-[12px] text-ink-faint" dir="ltr">{canOrder ? <Link className="hover:underline" href={withFinanceReturn(`/sales/orders/${row.id}`, current)}>{row.order_number}</Link> : row.order_number}</p>}
                                        </div>
                                        {statusBadge(row)}
                                    </div>
                                    <div className="mt-2 flex items-end justify-between gap-2">
                                        <p className="num text-base font-semibold" dir="ltr">{formatMoney(row.outstanding, row.currency_code)}</p>
                                        <p className="text-end text-[12.5px]">{dueCell(row)}</p>
                                    </div>
                                    <div className="mt-1.5 flex items-center justify-between gap-2"><div>{followCell(row)}</div>{remind(row)}</div>
                                </li>
                            ))}
                        </ul>
                        <TablePager links={page.links} from={page.from} to={page.to} total={page.total} />
                    </>
                )}
            </div>
        </section>
    );
}
