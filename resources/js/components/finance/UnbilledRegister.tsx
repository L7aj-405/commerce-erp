import UnbilledRegisterToolbar from '@/components/finance/UnbilledRegisterToolbar';
import { Button } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import EmptyState from '@/components/ui/EmptyState';
import { MetricCard } from '@/components/ui/MetricCard';
import { Badge, type StatusVariant } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatBusinessDate, formatMoney } from '@/utils/format';
import { unbilledNarrowed, type UnbilledFilters } from '@/utils/unbilledRegister';
import { Link, router } from '@inertiajs/react';
import { Fragment, useState } from 'react';

type Access = 'here' | 'switch' | null;

type OrderRow = {
    id: number;
    order_number: string;
    sale_date: string;
    customer: string;
    store: string;
    currency_code: string;
    net_excl_tax: string;
    tax_total: string;
    total_incl_tax: string;
    returned: string;
    net: string;
    collections: string;
    refunds: string;
    collected: string;
    outstanding: string;
    delivery_status: string;
    delivery_date: string | null;
    payment_status: string;
    settlement_date: string | null;
    invoice_status: 'none' | 'draft' | 'complement';
    draft_invoice_id: number | null;
    age_days: number | null;
    due_date: string | null;
    is_overdue: boolean;
    actions: { order: Access; draft_invoice: Access; can_invoice: boolean };
};

type Indicator = { currency_code: string; count: number; total_incl_tax: string; returned: string; net: string; collections: string; refunds: string; collected: string; outstanding: string };

export type UnbilledData = {
    orders: { data: OrderRow[]; links: { url: string | null; label: string; active: boolean }[]; total: number; from?: number | null; to?: number | null };
    counts: Record<UnbilledFilters['category'], number>;
    indicators: Indicator[];
    /** UX-21: the FULL register (all periods, no filter) so filtered figures are never read as global ones. */
    register: { counts: Record<UnbilledFilters['category'], number>; indicators: Indicator[] };
    asOf: string;
};

type Props = { path: string; period: string; monthText: string; filters: UnbilledFilters; data: UnbilledData };

const DELIVERY_TONE: Record<string, StatusVariant> = { delivered: 'success', direct: 'success', partial: 'warning', in_transit: 'info', not_delivered: 'neutral', unknown: 'neutral' };
const PAYMENT_TONE: Record<string, StatusVariant> = { paid: 'success', partial: 'warning', unpaid: 'danger', fully_returned: 'neutral', zero_value: 'neutral' };

/** The register of confirmed sales without an issued invoice (FC-03.2). Every figure and category comes from the server. */
export default function UnbilledRegister({ path, period, monthText, filters, data }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const [open, setOpen] = useState<number[]>([]);
    const key = (value: string) => value as TranslationKey;
    const { orders, indicators } = data;
    const empty = orders.data.length === 0;
    const narrowed = unbilledNarrowed(filters);
    // « Filtered » = anything that makes this result differ from the full register (a category, a search, a period, a status…).
    const isFiltered = narrowed || filters.category !== 'all';
    const reset = () => {
        const params = Object.fromEntries(new URLSearchParams(window.location.search));
        const kept = Object.entries(params).filter(([name]) => name !== 'page' && (!name.startsWith('u_') || name === 'u_category'));
        router.get(path, Object.fromEntries(kept), { preserveState: true, preserveScroll: true });
    };
    const emptyAction = narrowed ? (
        <Button variant="secondary" onClick={reset}>
            {t('fir.reset')}
        </Button>
    ) : filters.category !== 'all' && data.counts.all > 0 ? (
        <p className="text-[13px] text-ink-muted">{t('fur.empty.other').replace('{n}', String(data.counts.all))}</p>
    ) : undefined;
    const emptyTitle = t(narrowed ? 'fur.empty.filtered' : 'fur.empty');

    /** Opening a document of another store changes the active store: only after an explicit confirmation. */
    const openElsewhere = async (type: 'sales_order' | 'invoice', id: number, store: string) => {
        const accepted = await confirm({
            title: t('fur.switch.title'),
            description: t('fur.switch.description').replace('{store}', store),
            confirmLabel: t('fur.switch.confirm'),
        });
        if (accepted) router.post(`/documents/open/${type}/${id}`);
    };

    const linkClass = 'cursor-pointer text-start font-medium text-ink underline-offset-2 hover:underline';
    const orderLink = (order: OrderRow) => {
        if (order.actions.order === 'here') return <Link href={`/sales/orders/${order.id}`} className={linkClass}>{order.order_number}</Link>;
        if (order.actions.order === 'switch') {
            return (
                <button type="button" className={linkClass} onClick={() => void openElsewhere('sales_order', order.id, order.store)}>
                    {order.order_number}
                </button>
            );
        }

        return <span className="font-medium text-ink" title={t('fur.unavailable')}>{order.order_number}</span>;
    };

    const actions = (order: OrderRow) => (
        <div className="flex flex-wrap gap-2">
            {order.actions.order === 'here' && (
                <Link href={`/sales/orders/${order.id}`} className="inline-flex min-h-9 items-center rounded-field border border-line-strong px-3 text-[13px] font-medium text-ink hover:bg-raised">
                    {t(order.actions.can_invoice ? 'fur.action.invoiceFromOrder' : 'fur.action.openOrder')}
                </Link>
            )}
            {order.actions.order === 'switch' && (
                <Button variant="secondary" size="sm" onClick={() => void openElsewhere('sales_order', order.id, order.store)}>
                    {t(order.actions.can_invoice ? 'fur.action.invoiceFromOrder' : 'fur.action.openOrder')}
                </Button>
            )}
            {order.draft_invoice_id && order.actions.draft_invoice === 'here' && (
                <Link href={`/invoices/${order.draft_invoice_id}`} className="inline-flex min-h-9 items-center rounded-field border border-line-strong px-3 text-[13px] font-medium text-ink hover:bg-raised">
                    {t('fur.action.openDraft')}
                </Link>
            )}
            {order.draft_invoice_id && order.actions.draft_invoice === 'switch' && (
                <Button variant="secondary" size="sm" onClick={() => void openElsewhere('invoice', order.draft_invoice_id!, order.store)}>
                    {t('fur.action.openDraft')}
                </Button>
            )}
            {order.actions.order === null && order.actions.draft_invoice === null && <p className="text-[13px] text-ink-muted">{t('fur.unavailable')}</p>}
        </div>
    );

    const money = (value: string, currency: string) => formatMoney(value, currency);
    const detail = (order: OrderRow) => {
        const facts: [TranslationKey, string][] = [
            ['common.store', order.store],
            ['fur.col.delivery_date', formatBusinessDate(order.delivery_date)],
            ['fur.col.settlement_date', formatBusinessDate(order.settlement_date)],
            ['fur.col.ht', money(order.net_excl_tax, order.currency_code)],
            ['fur.col.tva', money(order.tax_total, order.currency_code)],
            ['fur.col.ttc', money(order.total_incl_tax, order.currency_code)],
            ['fur.col.returns', money(order.returned, order.currency_code)],
            ['fur.col.collections', money(order.collections, order.currency_code)],
            ['fur.col.refunds', money(order.refunds, order.currency_code)],
            ['fc2.due', order.due_date ? `${formatBusinessDate(order.due_date)}${order.is_overdue ? ` · ${t('fc2.col.overdue')}` : ''}` : t('fc2.undated')],
            ['fur.col.invoice_status', t(key(`fur.invoice.${order.invoice_status}`))],
        ];

        return (
            <div className="space-y-3">
                <dl className="grid grid-cols-2 gap-x-4 gap-y-2 text-[13px] sm:grid-cols-3 lg:grid-cols-4">
                    {facts.map(([label, value]) => (
                        <div key={label} className="min-w-0">
                            <dt className="text-ink-faint">{t(label)}</dt>
                            <dd className="break-words text-ink">
                                <bdi>{value}</bdi>
                            </dd>
                        </div>
                    ))}
                </dl>
                {actions(order)}
            </div>
        );
    };

    const toggle = (id: number) => setOpen((current) => (current.includes(id) ? current.filter((item) => item !== id) : [...current, id]));
    const detailButton = (order: OrderRow) => (
        <button
            type="button"
            aria-expanded={open.includes(order.id)}
            aria-controls={`unbilled-${order.id}`}
            onClick={() => toggle(order.id)}
            className="inline-flex min-h-9 cursor-pointer items-center rounded-field px-2 text-[13px] font-medium text-ink-muted hover:bg-sage hover:text-ink focus-visible:outline-2 focus-visible:outline-primary"
        >
            {t(open.includes(order.id) ? 'fur.detail.hide' : 'fur.detail.show')}
            <span className="sr-only"> {order.order_number}</span>
        </button>
    );
    const age = (order: OrderRow) => (order.age_days === null ? '—' : t('fur.days').replace('{n}', String(order.age_days)));
    const badges = (order: OrderRow) => (
        <>
            <Badge size="sm" variant={DELIVERY_TONE[order.delivery_status]}>{t(key(`fur.delivery.${order.delivery_status}`))}</Badge>
            <Badge size="sm" variant={PAYMENT_TONE[order.payment_status]}>{t(key(`fur.payment.${order.payment_status}`))}</Badge>
            {order.invoice_status === 'draft' && <Badge size="sm" variant="info">{t('fur.invoice.draft')}</Badge>}
            {order.invoice_status === 'complement' && <Badge size="sm" variant="info">{t('ux21.unb.complement')}</Badge>}
        </>
    );
    const pager = empty ? undefined : <TablePager links={orders.links} from={orders.from} to={orders.to} total={orders.total} />;

    return (
        <>
            <p className="mb-2 text-[12px] text-ink-muted">
                {t('fur.note')} <span className="font-medium text-ink">{t('fur.scope').replace('{period}', filters.period === 'all' ? t('fur.period.all') : monthText).replace('{date}', formatBusinessDate(data.asOf))}</span>
            </p>
            <UnbilledRegisterToolbar path={path} period={period} filters={filters} counts={data.counts} />

            <p className="mb-2 text-[12px] text-ink-muted" data-testid="unbilled-scope">
                {isFiltered ? <span className="font-medium text-ink">{t('ux21.unb.filtered').replace('{n}', String(orders.total)).replace('{total}', String(data.register.counts.all))} </span> : null}
                {t('ux21.unb.full').replace('{n}', String(data.register.counts.all)).replace('{amount}', data.register.indicators.length === 0 ? money('0', 'MAD') : data.register.indicators.map((i) => money(i.net, i.currency_code)).join(' · '))}
            </p>
            {indicators.map((total) => (
                <section key={total.currency_code} aria-label={`${t('ux21.unb.filteredTotals')} ${total.currency_code}`} className="mb-4">
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <MetricCard level="secondary" label={indicators.length > 1 ? `${t('fur.m.count')} (${total.currency_code})` : t('fur.m.count')} value={total.count} />
                        <MetricCard level="secondary" label={t('fur.m.net')} value={money(total.net, total.currency_code)} />
                        <MetricCard level="secondary" label={t('fur.m.collected')} value={money(total.collected, total.currency_code)} tone="positive" />
                        <MetricCard level="secondary" label={t('fur.m.outstanding')} value={money(total.outstanding, total.currency_code)} tone="warning" />
                    </div>
                    <details className="mt-1.5 text-[12px] text-ink-muted">
                        <summary className="cursor-pointer select-none hover:text-ink">{t('ux21.unb.decomp')}</summary>
                        <p className="mt-1">
                            {t('fur.m.breakdown')
                                .replace('{gross}', money(total.total_incl_tax, total.currency_code))
                                .replace('{returns}', money(total.returned, total.currency_code))
                                .replace('{collections}', money(total.collections, total.currency_code))
                                .replace('{refunds}', money(total.refunds, total.currency_code))}
                        </p>
                    </details>
                </section>
            ))}

            {/* Desktop: compact table with a detail row */}
            <TableShell label={t('fc.inv.s.unbilled')} state={empty ? 'empty' : 'ready'} emptyTitle={emptyTitle} emptyAction={emptyAction} className="hidden lg:block" footer={pager}>
                <table className="erp-table min-w-[960px]">
                    <thead>
                        <tr>
                            <th className="px-3 py-2.5">{t('fur.col.number')}</th>
                            <th className="px-3 py-2.5">{t('fur.col.customer')}</th>
                            <th className="num px-3 py-2.5">{t('fur.col.net')}</th>
                            <th className="num px-3 py-2.5">{t('fur.col.collected')}</th>
                            <th className="num px-3 py-2.5">{t('fur.col.outstanding')}</th>
                            <th className="px-3 py-2.5">{t('common.status')}</th>
                            <th className="num px-3 py-2.5">{t('fur.col.age')}</th>
                            <th className="px-3 py-2.5">
                                <span className="sr-only">{t('fur.detail.show')}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {orders.data.map((order) => (
                            <Fragment key={order.id}>
                                <tr>
                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                        <span dir="ltr" className="bidi-isolate">{orderLink(order)}</span>
                                        <span className="block text-[12px] text-ink-faint">{formatBusinessDate(order.sale_date)}</span>
                                    </td>
                                    <td className="max-w-56 px-3 py-2.5">
                                        <bdi className="block break-words">{order.customer}</bdi>
                                        <span className="block text-[12px] text-ink-faint">{order.store}</span>
                                    </td>
                                    <td className="num px-3 py-2.5" dir="ltr">{money(order.net, order.currency_code)}</td>
                                    <td className="num px-3 py-2.5 text-ink-muted" dir="ltr">{money(order.collected, order.currency_code)}</td>
                                    <td className="num px-3 py-2.5 font-medium" dir="ltr">{money(order.outstanding, order.currency_code)}</td>
                                    <td className="px-3 py-2.5">
                                        <div className="flex flex-col items-start gap-1">{badges(order)}</div>
                                    </td>
                                    <td className="num px-3 py-2.5 whitespace-nowrap">{age(order)}</td>
                                    <td className="px-2 py-2.5 text-end">{detailButton(order)}</td>
                                </tr>
                                {open.includes(order.id) && (
                                    <tr id={`unbilled-${order.id}`}>
                                        <td colSpan={8} className="bg-raised px-4 py-3">{detail(order)}</td>
                                    </tr>
                                )}
                            </Fragment>
                        ))}
                    </tbody>
                </table>
            </TableShell>

            {/* Tablet and phone: cards */}
            <div className="space-y-3 lg:hidden">
                {empty ? (
                    <EmptyState compact title={emptyTitle} actions={emptyAction} />
                ) : (
                    <>
                        <ul className="grid gap-3 md:grid-cols-2">
                            {orders.data.map((order) => (
                                <li key={order.id} className="surface-card min-w-0 p-4">
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <span dir="ltr" className="bidi-isolate text-sm">{orderLink(order)}</span>
                                            <bdi className="block truncate text-[13px] text-ink-muted">{order.customer}</bdi>
                                        </div>
                                        <span className="shrink-0 text-[12px] text-ink-faint">{formatBusinessDate(order.sale_date)}</span>
                                    </div>
                                    <div className="mt-2 flex flex-wrap gap-1">{badges(order)}</div>
                                    <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-1.5 text-[13px]">
                                        {([['fur.col.net', money(order.net, order.currency_code)], ['fur.col.collected', money(order.collected, order.currency_code)], ['fur.col.outstanding', money(order.outstanding, order.currency_code)], ['fur.col.age', age(order)]] as [TranslationKey, string][]).map(([label, value]) => (
                                            <div key={label} className="min-w-0">
                                                <dt className="text-ink-faint">{t(label)}</dt>
                                                <dd className="font-medium text-ink">{value}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                    <div className="mt-2">{detailButton(order)}</div>
                                    {open.includes(order.id) && <div id={`unbilled-${order.id}`} className="mt-2 border-t border-line pt-3">{detail(order)}</div>}
                                </li>
                            ))}
                        </ul>
                        {pager}
                    </>
                )}
            </div>
        </>
    );
}
