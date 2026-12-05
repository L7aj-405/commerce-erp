import { withFinanceReturn } from '@/components/shell/FinanceReturnLink';
import { ParentTabs, useCurrentPath, useSection } from '@/components/finance/FinanceClientsKit';
import { AgingSection, DuesSection, ForecastSection, RemindersSection } from '@/components/finance/ReceivableSections';
import type { Aging, Forecast, Reminders } from '@/components/finance/ReceivableSections';
import FinanceFilters, { type FinancePosition, type FinanceStore } from '@/components/finance/FinanceFilters';
import PageHeader from '@/components/ui/PageHeader';
import EmptyState from '@/components/ui/EmptyState';
import InfoTip from '@/components/ui/InfoTip';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import StatusBadge from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate, formatMoney } from '@/utils/format';
import { label, paymentStatusLabel } from '@/utils/labels';
import { Head, Link, usePage } from '@inertiajs/react';

type OrderRow = {
    id: number;
    order_number: string;
    sale_date: string;
    customer: string;
    total_incl_tax: string;
    paid_amount: string;
    outstanding: string;
    payment_status: 'unpaid' | 'partially_paid';
    last_payment_date: string | null;
    due_date?: string | null;
    is_overdue?: boolean;
};
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    asOf: string;
    position: FinancePosition;
    storeId: number | null;
    stores: FinanceStore[];
    total: string;
    orders: { data: OrderRow[]; links: LinkData[]; total: number; from?: number | null; to?: number | null };
    aging?: Aging | null;
    forecast?: Forecast | null;
    reminders?: Reminders | null;
    can?: { export: boolean; monthEnd: boolean };
};

export default function FinanceCreances({ organization, period, asOf, position, storeId, stores, total, orders, aging, forecast, reminders, can }: Props) {
    const { t } = useI18n();
    const path = useCurrentPath();
    const current = usePage().url;
    const section = useSection(['receivables', 'dues', 'aging', 'reminders', 'forecasts'] as const, 'receivables');
    return (
        <ApplicationShell wide>
            <Head title={`${t('finance.receivables.title')} — Finance`} />
            <PageHeader
                title={t('finance.receivables.title')}
                description={`${organization.name} · ${t(`ctx.position.${position.kind}` as const)} ${formatBusinessDate(asOf)} · ${t('common.total')} : ${formatMoney(total)}`}
            />
            <p className="mb-3 flex flex-wrap items-center gap-1 text-sm text-ink-muted">
                {t('finance.receivables.title')} : <strong className="text-ink" dir="ltr">{formatMoney(total)}</strong>
                <InfoTip label={t('finance.receivables.totalDefinitionLabel')}>{t('finance.receivables.totalDefinition')}</InfoTip>
            </p>
            <ParentTabs group="receivables" active={section} />
            <FinanceFilters path={path} extra={{ section }} period={period} storeId={storeId} stores={stores} position={position} showMonth={false} />

            {section === 'receivables' && (
                <>
            {/* Desktop/tablet: table */}
            <TableShell
                label={t('finance.receivables.title')}
                state={orders.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={t('finance.receivables.empty')}
                className="hidden md:block"
                footer={orders.data.length === 0 ? undefined : <TablePager links={orders.links} from={orders.from} to={orders.to} total={orders.total} />}
            >
                <table className="erp-table min-w-[1120px]">
                            <thead>
                                <tr>
                                    <th className="px-4 py-2.5">{t('finance.sales.orderNumber')}</th>
                                    <th className="px-4 py-2.5">{t('finance.sales.saleDate')}</th>
                                    <th className="px-4 py-2.5">{t('fc2.due')}</th>
                                    <th className="px-4 py-2.5">{t('common.customer')}</th>
                                    <th className="num px-4 py-2.5">{t('finance.receivables.orderTotal')}</th>
                                    <th className="num px-4 py-2.5">{t('finance.sales.collected')}</th>
                                    <th className="num px-4 py-2.5">{t('finance.sales.remaining')}</th>
                                    <th className="px-4 py-2.5">{t('finance.sales.paymentStatus')}</th>
                                    <th className="px-4 py-2.5">{t('finance.receivables.lastPayment')}</th>
                                    <th className="num px-4 py-2.5">{t('common.actions')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {orders.data.map((order) => (
                                    <tr key={order.id}>
                                        <td className="bidi-isolate px-4 py-2.5 font-medium text-ink" dir="ltr">
                                            <Link href={withFinanceReturn(`/sales/orders/${order.id}`, current)}>{order.order_number}</Link>
                                        </td>
                                        <td className="px-4 py-2.5 text-ink-muted">{order.sale_date}</td>
                                        <td className={`px-4 py-2.5 ${order.is_overdue ? 'text-danger' : 'text-ink-muted'}`}>{order.due_date ? formatBusinessDate(order.due_date) : t('fc2.undated')}{order.is_overdue && ` · ${t('fc2.col.overdue')}`}</td>
                                        <td className="px-4 py-2.5">{order.customer}</td>
                                        <td className="num px-4 py-2.5" dir="ltr">{formatMoney(order.total_incl_tax)}</td>
                                        <td className="num px-4 py-2.5 text-ink-muted" dir="ltr">{formatMoney(order.paid_amount)}</td>
                                        <td className="num px-4 py-2.5 font-medium" dir="ltr">{formatMoney(order.outstanding)}</td>
                                        <td className="px-4 py-2.5"><StatusBadge status={order.payment_status}>{label(paymentStatusLabel, order.payment_status)}</StatusBadge></td>
                                        <td className="px-4 py-2.5 text-ink-muted">{formatBusinessDate(order.last_payment_date)}</td>
                                        <td className="px-4 py-2.5 text-end"><Link href={withFinanceReturn(`/sales/orders/${order.id}`, current)} className="font-medium text-ink underline-offset-4 hover:underline">{t('common.open')}</Link></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
            </TableShell>

            {/* Mobile: stacked cards */}
            <div className="space-y-3 md:hidden">
                {orders.data.length === 0 ? (
                    <EmptyState compact title={t('finance.receivables.empty')} />
                ) : (
                    <>
                        <ul className="space-y-3">
                        {orders.data.map((order) => (
                            <li key={order.id} className="surface-card p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <Link href={withFinanceReturn(`/sales/orders/${order.id}`, current)} className="block truncate text-sm font-semibold text-ink">
                                            {order.order_number}
                                        </Link>
                                        <p className="truncate text-[13px] text-ink-muted">{order.customer}</p>
                                    </div>
                                    <StatusBadge status={order.payment_status}>{label(paymentStatusLabel, order.payment_status)}</StatusBadge>
                                </div>
                                <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-1.5 text-[13px]">
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.sales.saleDate')}</dt>
                                        <dd className="text-ink-muted">{order.sale_date}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.receivables.orderTotal')}</dt>
                                        <dd className="font-medium text-ink">{formatMoney(order.total_incl_tax)}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.sales.collected')}</dt>
                                        <dd className="text-ink-muted">{formatMoney(order.paid_amount)}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.sales.remaining')}</dt>
                                        <dd className="font-semibold text-ink">{formatMoney(order.outstanding)}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.receivables.lastPayment')}</dt>
                                        <dd className="text-ink-muted">{formatBusinessDate(order.last_payment_date)}</dd>
                                    </div>
                                </dl>
                                <Link href={withFinanceReturn(`/sales/orders/${order.id}`, current)} className="mt-3 inline-flex text-sm font-medium text-ink underline-offset-4 hover:underline">{t('common.open')}</Link>
                            </li>
                        ))}
                    </ul>
                        <TablePager links={orders.links} from={orders.from} to={orders.to} total={orders.total} />
                    </>
                )}
            </div>
                </>
            )}
            {/* Future: due dates (no payment-terms field exists), aged balance, reminders (no automation), customer forecasts. */}
            {section === 'dues' && <DuesSection forecast={forecast ?? null} />}
            {section === 'aging' && <AgingSection aging={aging ?? null} canExport={Boolean(can?.export)} query={new URLSearchParams({ month: period, ...(storeId ? { store_id: String(storeId) } : {}), ...(position.explicit ? { as_of: position.date } : {}) }).toString()} />}
            {section === 'reminders' && <RemindersSection reminders={reminders ?? null} />}
            {section === 'forecasts' && <ForecastSection forecast={forecast ?? null} monthEnd={Boolean(can?.monthEnd)} />}
        </ApplicationShell>
    );
}
