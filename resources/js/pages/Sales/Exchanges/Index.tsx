import { AdvancedFilterBar, ChoiceFilter, DateFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { ButtonLink } from '@/components/ui/Button';
import DocBadge from '@/components/ui/DocBadge';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { rowLink, TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import SalesLayout from '@/layouts/SalesLayout';
import type { SharedPageProps } from '@/types/app';
import { exchangeSettlementKey, exchangeStatusKey, exchangeStatusTone, EXCHANGE_STATUSES } from '@/utils/exchanges';
import { formatDate, formatMoney, formatQuantity } from '@/utils/format';
import { Head, Link, usePage } from '@inertiajs/react';

type Item = { article: string; quantity: string };
type Row = {
    id: number;
    exchange_number: string;
    status: string;
    settlement_status: string;
    created_at: string | null;
    order: { id: number | null; order_number: string | null; customer_name: string | null };
    return_number: string | null;
    returned_items: Item[];
    replacement_items: Item[];
    currency_code: string | null;
    // Absent for users who may not see amounts.
    difference_amount?: string;
    remaining_settlement?: { direction: 'none' | 'payment' | 'refund'; amount: string } | null;
};
type Filters = { search: string; status: string | null; from: string | null; to: string | null };
type Props = {
    exchanges: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; from?: number | null; to?: number | null; total?: number };
    filters: Filters;
    storeName: string;
    seesAmounts: boolean;
};

const FILTER_KEYS = ['search', 'status', 'from', 'to'] as const;

function Items({ items }: { items: Item[] }) {
    if (items.length === 0) return <span className="text-ink-faint">—</span>;
    return (
        <ul className="space-y-0.5">
            {items.map((item, index) => (
                <li key={index} dir="auto" className="text-[13px]">
                    {item.article} <span dir="ltr" className="text-ink-muted">× {formatQuantity(item.quantity)}</span>
                </li>
            ))}
        </ul>
    );
}

export default function ExchangesIndex({ exchanges, filters, storeName, seesAmounts }: Props) {
    const { t } = useI18n();
    const { tenant } = usePage<SharedPageProps>().props;
    const canViewOrders = tenant.permissions.includes('sales_orders.view');
    const f = useQueryFilters('/sales/exchanges', filters, { keys: [...FILTER_KEYS] });
    const statusOptions = EXCHANGE_STATUSES.map((value) => ({ value, label: t(exchangeStatusKey(value)) }));
    const chips: FilterChip[] = [];
    if (filters.search) chips.push({ key: 'search', label: t('filters.search'), value: filters.search, onRemove: () => f.remove('search') });
    if (filters.status) chips.push({ key: 'status', label: t('common.status'), value: t(exchangeStatusKey(filters.status)), onRemove: () => f.remove('status') });
    if (filters.from) chips.push({ key: 'from', label: t('exchanges.from'), value: formatDate(filters.from), onRemove: () => f.remove('from') });
    if (filters.to) chips.push({ key: 'to', label: t('exchanges.to'), value: formatDate(filters.to), onRemove: () => f.remove('to') });

    const orderRef = (row: Row) =>
        canViewOrders && row.order.id ? (
            <Link href={`/sales/orders/${row.order.id}`} className="font-medium text-ink underline-offset-2 hover:text-accent hover:underline">
                <bdi>{row.order.order_number}</bdi>
            </Link>
        ) : (
            <bdi className="font-medium text-ink">{row.order.order_number}</bdi>
        );
    const customer = (row: Row) => row.order.customer_name || t('common.counterCustomer');
    const remaining = (row: Row) => {
        if (row.remaining_settlement === undefined) return null;
        if (!row.remaining_settlement || row.remaining_settlement.direction === 'none') return <span className="text-ink-muted">{formatMoney('0', row.currency_code ?? 'MAD')}</span>;
        return (
            <span className="block" dir="ltr">
                <strong>{formatMoney(row.remaining_settlement.amount, row.currency_code ?? 'MAD')}</strong>
                <span className="block text-[12px] text-ink-muted" dir="auto">{t(row.remaining_settlement.direction === 'payment' ? 'exchanges.toCollect' : 'exchanges.toRefund')}</span>
            </span>
        );
    };
    const diff = (row: Row) =>
        row.difference_amount === undefined ? '—' : `${Number(row.difference_amount) > 0 ? '+' : Number(row.difference_amount) < 0 ? '−' : ''}${formatMoney(Math.abs(Number(row.difference_amount)), row.currency_code ?? 'MAD')}`;

    return (
        <SalesLayout>
            <Head title={t('exchanges.title')} />
            <PageHeader title={t('exchanges.title')} description={`${t('exchanges.description')} · ${storeName}`} />

            <div className="mb-4">
                <AdvancedFilterBar
                    label={t('exchanges.filters')}
                    search={<FilterSearch value={f.search} onChange={f.setSearch} loading={f.searching} label={t('common.search')} placeholder={t('exchanges.registerSearch')} />}
                    chips={chips}
                    activeCount={f.activeCount}
                    loading={f.loading && !f.searching}
                    onReset={f.reset}
                >
                    <ChoiceFilter label={t('common.status')} options={statusOptions} value={filters.status ?? undefined} onChange={(value) => f.set('status', value)} />
                    <DateFilter label={t('exchanges.from')} value={filters.from} onChange={(value) => f.set('from', value)} />
                    <DateFilter label={t('exchanges.to')} value={filters.to} onChange={(value) => f.set('to', value)} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('exchanges.title')}
                state={exchanges.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={chips.length > 0 ? t('exchanges.emptyFiltered') : t('exchanges.empty')}
                emptyDescription={chips.length > 0 ? t('exchanges.emptyFilteredHelp') : t('exchanges.emptyHelp')}
                className="hidden lg:block"
                footer={exchanges.data.length === 0 ? undefined : <TablePager links={exchanges.links} from={exchanges.from} to={exchanges.to} total={exchanges.total} />}
            >
                <table className="erp-table min-w-[980px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('exchanges.reference')}</th>
                            <th className="px-4 py-2.5">{t('exchanges.orderCustomer')}</th>
                            <th className="px-4 py-2.5">{t('exchanges.returnedProducts')}</th>
                            <th className="px-4 py-2.5">{t('exchanges.replacementProducts')}</th>
                            {seesAmounts && <th className="num px-4 py-2.5">{t('exchanges.priceDifference')}</th>}
                            {seesAmounts && <th className="num px-4 py-2.5">{t('exchanges.remainingSettlement')}</th>}
                            <th className="px-4 py-2.5">{t('exchanges.operationalStatus')}</th>
                            <th className="px-4 py-2.5">{t('exchanges.financialStatus')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {exchanges.data.map((row) => {
                            const link = rowLink(`/sales/exchanges/${row.id}`);
                            return (
                                <tr key={row.id} onClick={link.onClick} className={link.className}>
                                    <td className="px-4 py-3">
                                        <Link href={`/sales/exchanges/${row.id}`} className="font-semibold text-ink hover:text-accent hover:underline"><bdi>{row.exchange_number}</bdi></Link>
                                        <span className="block text-[13px] text-ink-muted">{row.created_at ? formatDate(row.created_at) : '—'}</span>
                                    </td>
                                    <td className="px-4 py-3">
                                        {orderRef(row)}
                                        <span className="block text-[13px] text-ink-muted">{customer(row)}</span>
                                    </td>
                                    <td className="px-4 py-3"><Items items={row.returned_items} /></td>
                                    <td className="px-4 py-3"><Items items={row.replacement_items} /></td>
                                    {seesAmounts && <td className="num px-4 py-3 font-semibold text-ink" dir="ltr">{diff(row)}</td>}
                                    {seesAmounts && <td className="num px-4 py-3">{remaining(row)}</td>}
                                    <td className="px-4 py-3"><DocBadge tone={exchangeStatusTone(row.status)}>{t(exchangeStatusKey(row.status))}</DocBadge></td>
                                    <td className="px-4 py-3"><DocBadge tone={row.settlement_status === 'settled' ? 'positive' : 'warning'}>{t(exchangeSettlementKey(row.settlement_status))}</DocBadge></td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </TableShell>

            <div className="lg:hidden">
                {exchanges.data.length === 0 ? (
                    <EmptyState compact title={chips.length > 0 ? t('exchanges.emptyFiltered') : t('exchanges.empty')} description={chips.length > 0 ? t('exchanges.emptyFilteredHelp') : t('exchanges.emptyHelp')} />
                ) : (
                    <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        {exchanges.data.map((row) => (
                            <li key={row.id} className="surface-card flex min-w-0 flex-col gap-2 p-4">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <Link href={`/sales/exchanges/${row.id}`} className="block truncate text-base font-semibold text-ink hover:underline"><bdi>{row.exchange_number}</bdi></Link>
                                        <p className="truncate text-[13px] text-ink-muted">{orderRef(row)} · {customer(row)}</p>
                                    </div>
                                    <DocBadge tone={exchangeStatusTone(row.status)}>{t(exchangeStatusKey(row.status))}</DocBadge>
                                </div>
                                <div className="text-[13px]"><span className="text-ink-muted">{t('exchanges.returnedProducts')}</span><Items items={row.returned_items} /></div>
                                <div className="text-[13px]"><span className="text-ink-muted">{t('exchanges.replacementProducts')}</span><Items items={row.replacement_items} /></div>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <DocBadge tone={row.settlement_status === 'settled' ? 'positive' : 'warning'}>{t(exchangeSettlementKey(row.settlement_status))}</DocBadge>
                                    {seesAmounts && <span className="text-sm" dir="ltr">{t('exchanges.priceDifference')} : <strong>{diff(row)}</strong></span>}
                                </div>
                                {seesAmounts && row.remaining_settlement !== undefined && <div className="text-sm">{t('exchanges.remainingSettlement')} : {remaining(row)}</div>}
                                <ButtonLink href={`/sales/exchanges/${row.id}`} size="sm" variant="outline" className="mt-1 w-full">{t('common.open')}<span className="sr-only"> {row.exchange_number}</span></ButtonLink>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="mt-4"><TablePager links={exchanges.links} from={exchanges.from} to={exchanges.to} total={exchanges.total} /></div>
            </div>
        </SalesLayout>
    );
}
