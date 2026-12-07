import FinanceFilters, { type FinanceStore } from '@/components/finance/FinanceFilters';
import { ParentTabs } from '@/components/finance/FinanceClientsKit';
import SoldLines, { type SoldLine } from '@/components/finance/SoldLines';
import PageHeader from '@/components/ui/PageHeader';
import EmptyState from '@/components/ui/EmptyState';
import { Dropdown } from '@/components/ui/Menu';
import { Badge } from '@/components/ui/StatusBadge';
import type { StatusVariant } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { Spinner } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/toast';
import ApplicationShell from '@/layouts/ApplicationShell';
import { useI18n } from '@/i18n';
import { formatDate, formatMoney, isMoneyNegative, type MoneyValue } from '@/utils/format';
import { ChoiceFilter } from '@/components/ui/AdvancedFilterBar';
import { SectionHeading } from '@/components/ui/FinanceVisuals';
import { MetricCard } from '@/components/ui/MetricCard';
import { BanknoteIcon, LandmarkIcon, UndoIcon, WalletIcon } from '@/components/ui/icons';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

type CaEncaisseRow = {
    id: number;
    currency_code: string;
    payment_number: string;
    sale_date: string;
    payment_date: string;
    reference: string;
    reference_type: 'invoice' | 'order';
    invoice_id: number | null;
    nature_label: 'Avance' | 'Règlement facture';
    sales_order_id: number;
    order_number: string;
    lines: SoldLine[];
    customer: string;
    method_label: string;
    amount: string;
    status_label: string;
};
type PaymentLine = Pick<CaEncaisseRow, 'id' | 'payment_number' | 'payment_date' | 'method_label' | 'amount'>;
type CaEncaisseGroup = Omit<CaEncaisseRow, 'id' | 'payment_number' | 'payment_date' | 'method_label' | 'amount' | 'status_label'> & {
    id: string;
    amount: string;
    status_label: string;
    payments: PaymentLine[];
};
type Movement = {
    id: string;
    currency_code: string;
    source_type: 'payment' | 'refund';
    payment_id: number;
    reference: string;
    date: string;
    type: 'collection' | 'advance' | 'refund';
    type_label: string;
    direction: 'in' | 'out';
    customer: string;
    store: string;
    order_numbers: string[];
    invoice_numbers: string[];
    credit_note_numbers: string[];
    original_payment_reference: string | null;
    method_label: string;
    account: string;
    incoming: string;
    outgoing: string;
    status_label: string;
    reason: string | null;
    external_reference: string | null;
    unallocated: string | null;
    instrument_note: string | null;
};
type MovementFilters = { financial_account_id: number | null; method: string | null; direction: string | null; type: string | null };
type Summary = { gross: MoneyValue; refunds: MoneyValue; net: MoneyValue; in_count: number; out_count: number; corrected_count: number };
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    stores: FinanceStore[];
    total: MoneyValue;
    movements: { data: Movement[]; links: LinkData[]; total: number; from?: number | null; to?: number | null };
    summary: Summary;
    filters: MovementFilters;
    accounts: { id: number; name: string }[];
    methods: { value: string; label: string }[];
    rows: { data: CaEncaisseRow[]; links: LinkData[]; total: number; from?: number | null; to?: number | null };
    can: { export: boolean };
};

const STATUS_VARIANTS: Record<string, StatusVariant> = {
    'Paiement comptant': 'success',
    'Paiement complété': 'success',
    'Paiement partiel': 'warning',
    'Solde / Reliquat': 'warning',
};

const completedStatuses = new Set(['Paiement comptant', 'Solde / Reliquat']);

function toTenThousandths(value: string): bigint {
    const clean = value.trim();
    const sign = clean.startsWith('-') ? -1n : 1n;
    const [whole, fraction = ''] = clean.replace(/^-/, '').split('.');

    return sign * (BigInt(whole || '0') * 10000n + BigInt(fraction.padEnd(4, '0').slice(0, 4)));
}

function fromTenThousandths(value: bigint): string {
    const sign = value < 0n ? '-' : '';
    const absolute = value < 0n ? -value : value;
    const whole = absolute / 10000n;
    const fraction = String(absolute % 10000n).padStart(4, '0');

    return `${sign}${whole}.${fraction}`;
}

function groupRows(rows: CaEncaisseRow[]): CaEncaisseGroup[] {
    const groups = new Map<string, CaEncaisseGroup>();

    rows.forEach((row) => {
        const key = row.reference_type === 'invoice' && row.invoice_id ? `invoice:${row.invoice_id}` : `order:${row.sales_order_id}`;
        const existing = groups.get(key);
        const payment = {
            id: row.id,
            payment_number: row.payment_number,
            payment_date: row.payment_date,
            method_label: row.method_label,
            amount: row.amount,
        };

        if (!existing) {
            groups.set(key, {
                id: key,
                sale_date: row.sale_date,
                reference: row.reference,
                reference_type: row.reference_type,
                invoice_id: row.invoice_id,
                nature_label: row.nature_label,
                sales_order_id: row.sales_order_id,
                order_number: row.order_number,
                currency_code: row.currency_code,
                lines: row.lines,
                customer: row.customer,
                amount: row.amount,
                status_label: row.status_label,
                payments: [payment],
            });
            return;
        }

        existing.amount = fromTenThousandths(toTenThousandths(existing.amount) + toTenThousandths(row.amount));
        existing.payments.push(payment);
        if (completedStatuses.has(row.status_label)) {
            existing.status_label = 'Paiement complété';
        }
    });

    return Array.from(groups.values()).map((group) => ({
        ...group,
        status_label: completedStatuses.has(group.status_label) ? 'Paiement complété' : group.status_label,
    }));
}

export default function FinanceCaEncaisse({ organization, period, periodLabel, storeId, stores, total, rows, movements, summary, filters, accounts, methods, can }: Props) {
    const { t } = useI18n();
    const q = new URLSearchParams({ month: period, store_id: storeId ? String(storeId) : '' }).toString();
    const groups = groupRows(rows.data);
    const statusLabels: Record<string, string> = {
        'Paiement comptant': t('finance.cash.cashPayment'),
        'Paiement complété': t('finance.cash.completedPayment'),
        'Paiement partiel': t('finance.cash.partialPayment'),
        'Solde / Reliquat': t('finance.cash.balance'),
    };
    const natureLabels: Record<string, string> = { Avance: t('finance.cash.advance'), 'Règlement facture': t('finance.cash.invoiceSettlement') };
    const filterParams = (next: Partial<Record<keyof MovementFilters, string | undefined>> = {}) => {
        const merged: Record<string, string | undefined> = {
            financial_account_id: filters.financial_account_id ? String(filters.financial_account_id) : undefined,
            method: filters.method ?? undefined,
            direction: filters.direction ?? undefined,
            type: filters.type ?? undefined,
            ...next,
        };
        return Object.fromEntries(Object.entries(merged).filter(([, v]) => v)) as Record<string, string>;
    };
    const applyFilter = (next: Partial<Record<keyof MovementFilters, string | undefined>>) =>
        router.get('/finance/ca-encaisse', { month: period, store_id: storeId ? String(storeId) : '', ...filterParams(next) }, { preserveState: true, preserveScroll: true });
    const typeLabels: Record<string, string> = { collection: t('finance.cash.typeCollection'), advance: t('finance.cash.typeAdvance'), refund: t('finance.cash.typeRefund') };
    const netNegative = isMoneyNegative(summary.net);
    const documents = (m: Movement) => [...m.invoice_numbers, ...m.credit_note_numbers].join(', ');

    return (
        <ApplicationShell wide>
            <Head title={`${t('finance.cash.title')} — Finance`} />
            <PageHeader
                title={t('finance.cash.title')}
                description={`${organization.name} · ${periodLabel} · ${t('finance.cash.description')}`}
                actions={
                    can.export ? (
                        <ExportMenu
                            xlsxHref={`/finance/ca-encaisse/export/xlsx?${q}`}
                            dossierHref={`/finance/ca-encaisse/export/dossier?${q}`}
                            pdfHrefBase={`/finance/ca-encaisse/export/pdf?${q}`}
                            zipHref={`/finance/ca-encaisse/export/invoices-zip?${q}`}
                            packageHref={`/finance/ca-encaisse/export/full-package?${q}`}
                            zipFilename={`Factures_${period}.zip`}
                            packageFilename={`Package_CA_${period}.zip`}
                        />
                    ) : undefined
                }
            />
            <ParentTabs group="collections" active="analysis" />
            <FinanceFilters path="/finance/ca-encaisse" period={period} storeId={storeId} stores={stores} extra={() => filterParams()} resetExtra={{}}>
                <ChoiceFilter
                    label={t('finance.cash.filterAccount')}
                    allLabel={t('finance.cash.allAccounts')}
                    options={accounts.map((a) => ({ value: String(a.id), label: a.name }))}
                    value={filters.financial_account_id ? String(filters.financial_account_id) : undefined}
                    onChange={(value) => applyFilter({ financial_account_id: value })}
                />
                <ChoiceFilter
                    label={t('finance.cash.filterMethod')}
                    allLabel={t('finance.cash.allMethods')}
                    options={methods.map((m) => ({ value: m.value, label: m.label }))}
                    value={filters.method ?? undefined}
                    onChange={(value) => applyFilter({ method: value })}
                />
                <ChoiceFilter
                    label={t('finance.cash.filterDirection')}
                    allLabel={t('finance.cash.allDirections')}
                    options={[{ value: 'in', label: t('finance.cash.directionIn') }, { value: 'out', label: t('finance.cash.directionOut') }]}
                    value={filters.direction ?? undefined}
                    onChange={(value) => applyFilter({ direction: value })}
                />
                <ChoiceFilter
                    label={t('finance.cash.filterType')}
                    allLabel={t('finance.cash.allTypes')}
                    options={Object.entries(typeLabels).map(([value, label]) => ({ value, label }))}
                    value={filters.type ?? undefined}
                    onChange={(value) => applyFilter({ type: value })}
                />
            </FinanceFilters>

            <section aria-label={t('finance.cash.movements')} className="mb-6">
                <div className="mb-4 grid gap-3 sm:grid-cols-3">
                    <MetricCard icon={<WalletIcon size={18} />} tone="positive" label={t('finance.cash.gross')} value={<bdi>{formatMoney(summary.gross)}</bdi>} helper={t('finance.cash.grossHelp')} />
                    <MetricCard icon={<UndoIcon size={18} />} tone="warning" label={t('finance.cash.refunds')} value={<bdi>{formatMoney(summary.refunds)}</bdi>} helper={t('finance.cash.refundsHelp')} />
                    <MetricCard icon={<LandmarkIcon size={18} />} tone={netNegative ? 'negative' : 'neutral'} label={t('finance.cash.net')} value={<bdi>{formatMoney(summary.net)}</bdi>} helper={t('finance.cash.netHelp')} />
                </div>
                {summary.corrected_count > 0 && (
                    <p className="mb-3 text-[13px] text-ink-muted">{summary.corrected_count} {t('finance.cash.correctedNote')}</p>
                )}
                <SectionHeading icon={<BanknoteIcon size={18} />} title={t('finance.cash.movements')} />
                <p className="mb-3 text-[13px] text-ink-muted">{t('finance.cash.movementsHint')}</p>

                <TableShell
                    label={t('finance.cash.movements')}
                    state={movements.data.length === 0 ? 'empty' : 'ready'}
                    emptyTitle={t('finance.cash.movementsEmpty')}
                    className="hidden md:block"
                    footer={movements.data.length === 0 ? undefined : <TablePager links={movements.links} from={movements.from} to={movements.to} total={movements.total} />}
                >
                    <table className="erp-table min-w-[1100px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-3 py-2.5">{t('common.date')}</th>
                                <th className="px-3 py-2.5">{t('common.reference')}</th>
                                <th className="px-3 py-2.5">{t('common.type')}</th>
                                <th className="px-3 py-2.5">{t('common.customer')}</th>
                                <th className="px-3 py-2.5">{t('finance.cash.colOrders')}</th>
                                <th className="px-3 py-2.5">{t('finance.cash.colDocuments')}</th>
                                <th className="px-3 py-2.5">{t('finance.cash.filterMethod')}</th>
                                <th className="px-3 py-2.5">{t('finance.cash.colAccount')}</th>
                                <th className="num px-3 py-2.5">{t('finance.cash.colIn')}</th>
                                <th className="num px-3 py-2.5">{t('finance.cash.colOut')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {movements.data.map((m) => (
                                <tr key={m.id} className="align-top">
                                    <td className="px-3 py-2.5 whitespace-nowrap text-ink-muted">{formatDate(m.date)}</td>
                                    <td className="px-3 py-2.5">
                                        <bdi className="font-medium text-ink">{m.reference}</bdi>
                                        {m.original_payment_reference && <p className="text-[11px] text-ink-faint">{t('finance.cash.originalPayment')} <bdi>{m.original_payment_reference}</bdi></p>}
                                        {m.reason && <p className="max-w-[16rem] truncate text-[11px] text-ink-faint" title={m.reason}>{m.reason}</p>}
                                    </td>
                                    <td className="px-3 py-2.5">
                                        <Badge variant={m.direction === 'out' ? 'warning' : m.type === 'advance' ? 'info' : 'neutral'}>{typeLabels[m.type] ?? m.type_label}</Badge>
                                        {m.unallocated && m.unallocated !== '0.0000' && <p className="mt-1 text-[11px] text-ink-faint">{t('finance.cash.unallocated')} <bdi>{formatMoney(m.unallocated, m.currency_code)}</bdi></p>}
                                    </td>
                                    <td className="px-3 py-2.5">{m.customer}</td>
                                    <td className="px-3 py-2.5 text-ink-muted"><bdi>{m.order_numbers.join(', ') || '—'}</bdi></td>
                                    <td className="px-3 py-2.5 text-ink-muted"><bdi>{documents(m) || '—'}</bdi></td>
                                    <td className="px-3 py-2.5 text-ink-muted">
                                        {m.method_label}
                                        {m.instrument_note && <p className="text-[11px] text-ink-faint">{m.instrument_note}</p>}
                                    </td>
                                    <td className="px-3 py-2.5 text-ink-muted">{m.account}</td>
                                    <td className="num px-3 py-2.5 font-semibold finance-inflow" dir="ltr">{m.direction === 'in' ? formatMoney(m.incoming, m.currency_code) : ''}</td>
                                    <td className="num px-3 py-2.5 font-semibold finance-outflow" dir="ltr">{m.direction === 'out' ? formatMoney(m.outgoing, m.currency_code) : ''}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </TableShell>

                <div className="space-y-3 md:hidden">
                    {movements.data.length === 0 ? (
                        <EmptyState compact title={t('finance.cash.movementsEmpty')} />
                    ) : (
                        <>
                            <ul className="space-y-3">
                                {movements.data.map((m) => (
                                    <li key={m.id} className="surface-card p-4">
                                        <div className="flex items-start justify-between gap-3">
                                            <p className="min-w-0 truncate text-sm font-semibold text-ink"><bdi>{m.reference}</bdi></p>
                                            <Badge variant={m.direction === 'out' ? 'warning' : m.type === 'advance' ? 'info' : 'neutral'} className="shrink-0">{typeLabels[m.type] ?? m.type_label}</Badge>
                                        </div>
                                        <p className={`mt-2 text-lg font-semibold tabular-nums ${m.direction === 'out' ? 'finance-outflow' : 'finance-inflow'}`} dir="ltr">
                                            {m.direction === 'out' ? '−' : '+'}{formatMoney(m.direction === 'out' ? m.outgoing : m.incoming, m.currency_code)}
                                        </p>
                                        <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 text-[13px]">
                                            <div className="min-w-0"><dt className="text-ink-faint">{t('common.date')}</dt><dd className="text-ink-muted">{formatDate(m.date)}</dd></div>
                                            <div className="min-w-0"><dt className="text-ink-faint">{t('common.customer')}</dt><dd className="truncate text-ink-muted">{m.customer}</dd></div>
                                            <div className="min-w-0"><dt className="text-ink-faint">{t('finance.cash.filterMethod')}</dt><dd className="text-ink-muted">{m.method_label}</dd></div>
                                            <div className="min-w-0"><dt className="text-ink-faint">{t('finance.cash.colAccount')}</dt><dd className="truncate text-ink-muted">{m.account}</dd></div>
                                            <div className="min-w-0"><dt className="text-ink-faint">{t('finance.cash.colOrders')}</dt><dd className="truncate text-ink-muted"><bdi>{m.order_numbers.join(', ') || '—'}</bdi></dd></div>
                                            <div className="min-w-0"><dt className="text-ink-faint">{t('finance.cash.colDocuments')}</dt><dd className="truncate text-ink-muted"><bdi>{documents(m) || '—'}</bdi></dd></div>
                                        </dl>
                                        {m.original_payment_reference && <p className="mt-2 text-[12px] text-ink-faint">{t('finance.cash.originalPayment')} <bdi>{m.original_payment_reference}</bdi></p>}
                                        {m.instrument_note && <p className="mt-1 text-[12px] text-ink-faint">{m.instrument_note}</p>}
                                    </li>
                                ))}
                            </ul>
                            <TablePager links={movements.links} from={movements.from} to={movements.to} total={movements.total} />
                        </>
                    )}
                </div>
            </section>

            <details className="surface-card mb-4 p-0">
                <summary className="flex min-h-11 cursor-pointer items-center gap-2 px-4 py-2 text-sm font-semibold text-ink">
                    {t('finance.cash.productsTitle')}
                    <span className="text-[13px] font-normal text-ink-muted">· {t('ux20.products.note')}</span>
                </summary>
                <div className="px-4 pb-4">
            <p className="mb-3 text-[13px] text-ink-muted">{t('finance.cash.productsHint')}</p>

            <section className="surface-card mb-4 p-5" aria-label={t('finance.cash.monthTotal')}>
                <p className="text-[13px] font-medium text-ink-muted">{t('finance.cash.monthTotal')}</p>
                <p className="metric-value mt-1.5 text-2xl font-semibold text-ink" dir="ltr">
                    <bdi>{formatMoney(total)}</bdi>
                </p>
            </section>

            {/* Desktop/tablet: table */}
            <TableShell
                label={t('finance.cash.title')}
                state={rows.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={t('finance.cash.empty')}
                className="hidden md:block"
                footer={rows.data.length === 0 ? undefined : <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />}
            >
                <table className="erp-table min-w-[1180px] text-sm">
                            <thead>
                                <tr>
                                    <th className="px-4 py-2.5">{t('finance.cash.paymentNumber')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.saleDate')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.paymentDate')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.invoiceOrder')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.nature')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.designation')}</th>
                                    <th className="px-4 py-2.5">{t('common.customer')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.collectionMethod')}</th>
                                    <th className="num px-4 py-2.5">{t('finance.cash.collectedAmount')}</th>
                                    <th className="px-4 py-2.5">{t('finance.cash.paymentStatus')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {groups.map((group) => (
                                    <tr key={group.id} className="align-top">
                                        <td className="px-4 py-2.5">
                                            <div className="divide-y divide-line">
                                                {group.payments.map((payment) => (
                                                    <div key={payment.id} className="py-1 first:pt-0 last:pb-0">
                                                        <bdi className="font-medium text-ink">{payment.payment_number}</bdi>
                                                        <p className="text-[11px] text-ink-faint">{t('finance.cash.partialAmount')} {formatMoney(payment.amount, group.currency_code)}</p>
                                                    </div>
                                                ))}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2.5 whitespace-nowrap text-ink-muted">{formatDate(group.sale_date)}</td>
                                        <td className="px-4 py-2.5">
                                            <div className="divide-y divide-line">
                                                {group.payments.map((payment) => (
                                                    <div key={payment.id} className="py-1 first:pt-0 last:pb-0 whitespace-nowrap text-ink-muted">{formatDate(payment.payment_date)}</div>
                                                ))}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {group.reference_type === 'invoice' && group.invoice_id ? (
                                                <Link href={`/invoices/${group.invoice_id}`}><bdi>{group.reference}</bdi></Link>
                                            ) : (
                                                <Link href={`/sales/orders/${group.sales_order_id}`}><bdi>{group.reference}</bdi></Link>
                                            )}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <Badge variant="neutral">{natureLabels[group.nature_label] ?? group.nature_label}</Badge>
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <SoldLines lines={group.lines} />
                                        </td>
                                        <td className="px-4 py-2.5">{group.customer}</td>
                                        <td className="px-4 py-2.5">
                                            <div className="divide-y divide-line">
                                                {group.payments.map((payment) => (
                                                    <div key={payment.id} className="py-1 first:pt-0 last:pb-0 text-ink-muted">{payment.method_label}</div>
                                                ))}
                                            </div>
                                        </td>
                                        <td className="num px-4 py-2.5">
                                            <p className="font-semibold text-ink" dir="ltr">{formatMoney(group.amount, group.currency_code)}</p>
                                            {group.payments.length > 1 && <p className="text-[11px] text-ink-faint">{t('finance.cash.collectedAmount')}</p>}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <Badge variant={STATUS_VARIANTS[group.status_label] ?? 'neutral'}>{statusLabels[group.status_label] ?? group.status_label}</Badge>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
            </TableShell>

            {/* Mobile: stacked cards */}
            <div className="space-y-3 md:hidden">
                {rows.data.length === 0 ? (
                    <EmptyState compact title={t('finance.cash.empty')} />
                ) : (
                    <>
                        <ul className="space-y-3">
                        {groups.map((group) => (
                            <li key={group.id} className="surface-card p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <p className="min-w-0 truncate text-sm font-semibold text-ink">{group.reference}</p>
                                    <Badge variant={STATUS_VARIANTS[group.status_label] ?? 'neutral'} className="shrink-0">{statusLabels[group.status_label] ?? group.status_label}</Badge>
                                </div>
                                <div className="mt-2.5">
                                    <p className="text-[12px] font-medium text-ink-faint">{t('finance.cash.designation')}</p>
                                    <div className="mt-1">
                                        <SoldLines lines={group.lines} />
                                    </div>
                                </div>
                                <div className="mt-3 divide-y divide-line rounded-field bg-raised px-3">
                                    {group.payments.map((payment) => (
                                        <div key={payment.id} className="grid grid-cols-2 gap-2 py-2 text-[13px]">
                                            <div>
                                                <bdi className="font-medium text-ink">{payment.payment_number}</bdi>
                                                <p className="text-ink-faint">{formatDate(payment.payment_date)} · {payment.method_label}</p>
                                            </div>
                                            <div className="text-end">
                                                <p className="text-ink-faint">{t('finance.cash.partialAmount')}</p>
                                                <p className="font-semibold tabular-nums text-ink" dir="ltr">{formatMoney(payment.amount, group.currency_code)}</p>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                                <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-1.5 text-[13px]">
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('common.customer')}</dt>
                                        <dd className="truncate text-ink-muted">{group.customer}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.cash.reference')}</dt>
                                        <dd className="truncate">
                                            {group.reference_type === 'invoice' && group.invoice_id ? (
                                                <Link href={`/invoices/${group.invoice_id}`}><bdi>{group.reference}</bdi></Link>
                                            ) : (
                                                <Link href={`/sales/orders/${group.sales_order_id}`}><bdi>{group.reference}</bdi></Link>
                                            )}
                                        </dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.cash.nature')}</dt>
                                        <dd className="truncate text-ink-muted">{natureLabels[group.nature_label] ?? group.nature_label}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.cash.saleDate')}</dt>
                                        <dd className="text-ink-muted">{formatDate(group.sale_date)}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('finance.cash.collectedAmount')}</dt>
                                        <dd className="tabular-nums font-semibold text-ink" dir="ltr">{formatMoney(group.amount, group.currency_code)}</dd>
                                    </div>
                                </dl>
                            </li>
                        ))}
                    </ul>
                        <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />
                    </>
                )}
            </div>
                </div>
            </details>
        </ApplicationShell>
    );
}

/**
 * Unified "Exporter" menu — Excel, the PDF report (either orientation), and
 * the invoice ZIP — replacing what used to be two separate action buttons.
 * A single dropdown keeps the header action area from growing a third
 * button that would crowd the mobile layout (see the app-wide responsive
 * pass): plain `<a>` downloads for Excel/PDF (never Inertia's `<Link>`,
 * which would try to render the binary response as a page), and a
 * fetch-then-save flow for the ZIP so a "no invoices"/oversized-selection
 * error can be shown as a message instead of downloading a corrupt file.
 */
function ExportMenu({
    xlsxHref,
    dossierHref,
    pdfHrefBase,
    zipHref,
    packageHref,
    zipFilename,
    packageFilename,
}: {
    xlsxHref: string;
    dossierHref: string;
    pdfHrefBase: string;
    zipHref: string;
    packageHref: string;
    zipFilename: string;
    packageFilename: string;
}) {
    const { t } = useI18n();
    const [zipBusy, setZipBusy] = useState(false);
    const toast = useToast();
    const itemClass =
        'flex min-h-10 w-full cursor-pointer items-center gap-2.5 rounded-lg px-3 py-2 text-start text-sm text-ink transition-soft hover:bg-sage focus-visible:bg-sage focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:cursor-not-allowed disabled:opacity-60';

    const downloadZip = async (href: string, filename: string, errorMessage: string) => {
        if (zipBusy) return;
        setZipBusy(true);
        try {
            const response = await fetch(href, { headers: { Accept: 'application/json' } });
            if (!response.ok) {
                const data = (await response.json().catch(() => ({}))) as { message?: string };
                toast.error(data.message ?? errorMessage);
                return;
            }
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch {
            toast.error(errorMessage);
        } finally {
            setZipBusy(false);
        }
    };

    return (
        <Dropdown
            label={zipBusy ? t('finance.cash.generatingZip') : t('finance.cash.exportDossier')}
            icon={zipBusy ? <Spinner size="xs" /> : undefined}
            align="end"
            width="w-64"
            buttonClassName="inline-flex min-h-10 cursor-pointer items-center justify-center gap-1.5 rounded-field border border-line-strong bg-surface px-3.5 text-sm font-medium text-ink transition-soft hover:bg-raised"
        >
            <button
                type="button"
                onClick={() => downloadZip(packageHref, packageFilename, t('finance.cash.packageExportFailed'))}
                disabled={zipBusy}
                aria-busy={zipBusy || undefined}
                className={`${itemClass} font-semibold`}
            >
                {t('finance.cash.dossierZip')}
            </button>
            <a href={dossierHref} className={itemClass}>
                {t('finance.cash.dossierXlsx')}
            </a>
            <div className="my-1 border-t border-line" role="separator" />
            <a href={xlsxHref} className={itemClass}>
                Excel (.xlsx) — {t('finance.cash.title')}
            </a>
            <a href={`${pdfHrefBase}&orientation=landscape`} className={itemClass}>
                {t('finance.cash.pdfLandscape')}
            </a>
            <a href={`${pdfHrefBase}&orientation=portrait`} className={itemClass}>
                {t('finance.cash.pdfPortrait')}
            </a>
            <div className="my-1 border-t border-line" role="separator" />
            <button
                type="button"
                onClick={() => downloadZip(zipHref, zipFilename, t('finance.cash.invoiceExportFailed'))}
                disabled={zipBusy}
                aria-busy={zipBusy || undefined}
                className={itemClass}
            >
                {t('finance.cash.invoicesZip')}
            </button>
            <button
                type="button"
                onClick={() => downloadZip(packageHref, packageFilename, t('finance.cash.packageExportFailed'))}
                disabled={zipBusy}
                aria-busy={zipBusy || undefined}
                className={itemClass}
            >
                {t('finance.cash.fullPackage')}
            </button>
        </Dropdown>
    );
}
