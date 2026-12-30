import type { InvoicePolicyRefusal } from '@/utils/invoicePolicyRefusal';
import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import { withFinanceReturn } from '@/components/shell/FinanceReturnLink';
import BillingReconciliation, { type Reconciliation } from '@/components/finance/BillingReconciliation';
import { SectionTabs, useCurrentPath, useSection } from '@/components/finance/FinanceClientsKit';
import FinanceFilters, { type FinanceStore } from '@/components/finance/FinanceFilters';
import ExportStudio from '@/components/exports/ExportStudio';
import InvoiceRegisterToolbar from '@/components/finance/InvoiceRegisterToolbar';
import UnbilledRegister, { type UnbilledData } from '@/components/finance/UnbilledRegister';
import { Button } from '@/components/ui/Button';
import { ColumnVisibilityMenu } from '@/components/ui/ColumnVisibilityMenu';
import { useColumnVisibility, type ColumnDef } from '@/hooks/useColumnVisibility';
import PageHeader from '@/components/ui/PageHeader';
import EmptyState from '@/components/ui/EmptyState';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import StatusBadge, { Badge } from '@/components/ui/StatusBadge';
import { MoneyLines } from '@/components/finance/FinanceUi';
import { ProgressBar } from '@/components/ui/FinanceVisuals';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate, formatMoney, type MoneyValue } from '@/utils/format';
import { exportQuery, filterParams, type PdfLayout, type RegisterFilters } from '@/utils/invoiceRegister';
import { unbilledParams, type UnbilledFilters } from '@/utils/unbilledRegister';
import { Head, Link, router, usePage } from '@inertiajs/react';

type InvoiceRow = {
    id: number;
    invoice_number: string;
    invoice_date: string;
    customer_name: string | null;
    customer_company: string | null;
    total_incl_tax: string;
    credited_amount: string;
    net_total_incl_tax: string;
    paid_amount: string;
    outstanding: string;
    fully_paid_at: string | null;
    status: 'unpaid' | 'partial' | 'paid';
    order_invoice_count?: number;
    settlement_status?: 'unpaid' | 'partial' | 'paid' | 'settled_by_credit_note' | 'settled_mixed';
    discount_total?: string;
    net_excl_tax?: string;
    subtotal_excl_tax?: string;
    tax_total?: string;
    currency_code?: string;
    due_date?: string | null;
    is_overdue?: boolean;
};
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    stores: FinanceStore[];
    invoices: { data: InvoiceRow[]; links: LinkData[]; total: number; from?: number | null; to?: number | null };
    counts: { invoices: number; credit_notes: number };
    /** The invoice register filters the server really applied. */
    filters: RegisterFilters;
    can: { export: boolean };
    pdfLayout: PdfLayout;
    summary?: { gross: MoneyValue; credit_notes: MoneyValue; net: MoneyValue };
    reconciliation: Reconciliation;
    reconciliationOpen: boolean;
    creditNotes?: { data: CreditNoteRow[]; links: LinkData[]; total: number; from?: number | null; to?: number | null } | null;
    unbilled?: UnbilledData | null;
    unbilledFilters: UnbilledFilters;
    unbilledPdfLayout: PdfLayout;
    invoiceBlockers: Record<string, string>;
    invoicePolicyBlockers?: Record<string, InvoicePolicyRefusal>;
    pendingCredit: Record<string, string>;
};
type CreditNoteRow = { id: number; credit_note_number: string | null; date: string; subtotal_excl_tax: string; discount_total: string; net_excl_tax: string; tax_total: string; total_incl_tax: string; reason: string; invoice_id: number; invoice_number: string | null; customer: string; currency_code: string; sales_order_id: number; order_number: string | null; return_id: number | null; return_number: string | null; refund_due: string; refunded: string };

export default function FinanceFacturation({ organization, period, periodLabel, storeId, stores, invoices, reconciliation, reconciliationOpen, counts, creditNotes, unbilled, unbilledFilters, unbilledPdfLayout, filters, can, pdfLayout, invoiceBlockers, invoicePolicyBlockers, pendingCredit }: Props) {
    const { t, locale } = useI18n();
    const path = useCurrentPath();
    const current = usePage().url;
    // UX-21: three destinations. The legacy `section=summary` falls back to Factures (the reconciliation is integrated above the register).
    const section = useSection(['invoices', 'credit_notes', 'unbilled'] as const, 'invoices');
    const sections = [
        { key: 'invoices', label: `${t('fc.inv.s.invoices')} · ${counts.invoices}` },
        { key: 'credit_notes', label: `${t('fc.inv.s.creditNotes')} · ${counts.credit_notes}` },
        { key: 'unbilled', label: t('fc.inv.s.unbilled') },
    ];
    const shows = useFinanceFeature();
    // Essential columns stay visible at ~1366px; the accounting detail is one click away (per-user preference).
    const columns: ColumnDef[] = [
        { key: 'invoice', label: t('ux21.col.invoice'), defaultVisible: true, locked: true },
        { key: 'customer', label: t('common.customer'), defaultVisible: true, locked: true },
        { key: 'due', label: t('ux21.col.due'), defaultVisible: true },
        { key: 'net', label: t('ux21.col.netTtc'), defaultVisible: true, locked: true },
        { key: 'remaining', label: t('ux21.col.remaining'), defaultVisible: true, locked: true },
        { key: 'status', label: t('common.status'), defaultVisible: true, locked: true },
        ...(shows('fin.tables.accounting_columns')
            ? [{ key: 'htnet', label: t('ux21.col.htNet'), defaultVisible: false }, { key: 'tva', label: t('ux21.col.tva'), defaultVisible: false }]
            : []),
        { key: 'gross', label: t('ux21.col.grossTtc'), defaultVisible: false },
        { key: 'credits', label: t('ux21.col.credits'), defaultVisible: false },
        { key: 'collected', label: t('ux21.col.collected'), defaultVisible: false },
    ];
    const cols = useColumnVisibility('finance.invoices.register', columns);
    const show = cols.isVisible;
    // A deduction never shows "-0,00": zero is shown as a plain zero.
    const deduction = (value: string, currency?: string) => (Number(value) === 0 ? formatMoney(0, currency) : `−${formatMoney(value, currency)}`);
    // The same labels as the status filter and the exports.
    const statusLabel = (status: NonNullable<InvoiceRow['settlement_status']>) => t(`fir.status.${status}`);
    const multi = (invoice: InvoiceRow) => (invoice.order_invoice_count ?? 1) > 1;
    // Receipts are ORDER-level: a progress bar is only drawn when the order carries this single invoice, so its scope is exact.
    const progress = (invoice: InvoiceRow) => !multi(invoice) && Number(invoice.net_total_incl_tax) > 0 && Number(invoice.outstanding) > 0 && Number(invoice.paid_amount) > 0
        ? <ProgressBar value={invoice.paid_amount} max={invoice.net_total_incl_tax} label={t('ux08.inv.paidShare')} tone="positive" />
        : null;
    const origin = (note: CreditNoteRow) => (
        <>
            <Link className="hover:underline" href={withFinanceReturn(`/invoices/${note.invoice_id}`, current)}><bdi dir="ltr">{note.invoice_number ?? '—'}</bdi></Link>
            {note.order_number && <> · <Link className="text-ink-muted hover:underline" href={withFinanceReturn(`/sales/orders/${note.sales_order_id}`, current)}><bdi dir="ltr">{note.order_number}</bdi></Link></>}
            {note.return_id && <> · <Link className="text-ink-muted hover:underline" href={withFinanceReturn(`/sales/returns/${note.return_id}`, current)}><bdi dir="ltr">{note.return_number}</bdi></Link></>}
        </>
    );
    /** A credit note reduces what is billed; money goes back only when an order-level obligation exists. */
    const effect = (note: CreditNoteRow) => (
        <span className="flex flex-col items-start gap-1">
            {Number(note.refund_due) > 0 && <Badge size="sm" variant="warning">{t('ux08.cn.due')} <bdi dir="ltr">{formatMoney(note.refund_due, note.currency_code)}</bdi></Badge>}
            {Number(note.refunded) > 0 && <Badge size="sm" variant="neutral">{t('ux08.cn.refunded')} <bdi dir="ltr">{formatMoney(note.refunded, note.currency_code)}</bdi></Badge>}
            {Number(note.refund_due) <= 0 && Number(note.refunded) <= 0 && <Badge size="sm" variant="success">{t('ux08.cn.noRefund')}</Badge>}
        </span>
    );
    const settlement = (invoice: InvoiceRow) => invoice.settlement_status ?? invoice.status;
    const badge = (invoice: InvoiceRow) => (settlement(invoice) === 'settled_by_credit_note' || settlement(invoice) === 'settled_mixed' ? 'paid' : invoice.status);
    const htTitle = (invoice: InvoiceRow) => (invoice.subtotal_excl_tax && invoice.discount_total !== undefined ? t('p3.inv.htDetail').replace('{gross}', formatMoney(invoice.subtotal_excl_tax, invoice.currency_code)).replace('{discount}', formatMoney(invoice.discount_total, invoice.currency_code)) : undefined);
    const filtered = Object.keys(filterParams(filters)).some((key) => key !== 'date_type') || filters.date_type === 'due';
    const emptyTitle = filtered ? t('fir.empty') : t('finance.billing.empty');
    const resetFilters = () => router.get(path, { section, month: period, ...(storeId ? { store_id: storeId } : {}) }, { preserveState: true, preserveScroll: true });
    const emptyAction = filtered ? <Button variant="secondary" onClick={resetFilters}>{t('fir.reset')}</Button> : undefined;
    const [year, month] = period.split('-').map(Number);
    const monthText = new Intl.DateTimeFormat(locale === 'ar' ? 'ar-MA' : 'fr-FR', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(year!, month! - 1, 1)));
    const store = stores.find((item) => item.id === storeId);
    // The effective scope in one sentence: month of issuance, optional range and its date basis, store. Nothing else narrows the register.
    const range = filters.date_from || filters.date_to ? { from: formatBusinessDate(filters.date_from ?? undefined, '…'), to: formatBusinessDate(filters.date_to ?? undefined, '…') } : null;
    const scope = t('ux21.scope.issued').replace('{month}', monthText)
        + (range ? t(filters.date_type === 'due' ? 'ux21.scope.dueRange' : 'ux21.scope.invRange').replace('{from}', range.from).replace('{to}', range.to) : filters.date_type === 'due' ? t('ux21.scope.dueBasis') : '')
        + t('ux21.scope.store').replace('{store}', store?.name ?? t('ux21.scope.allStores'));
    return (
        <ApplicationShell wide>
            <Head title={`${t('finance.billing.title')} — Finance`} />
            <PageHeader
                title={t('finance.billing.title')}
                description={`${organization.name} · ${periodLabel}`}
                actions={
                    section === 'invoices' && can.export ? (
                        <ExportStudio
                            reports={[{ key: 'invoices', filters: { month: period, store_id: storeId, ...filterParams(filters) } }]}
                            downloads={[{ label: t('finance.cash.invoicesZip'), href: `/finance/facturation/export/invoices-zip?${exportQuery(period, storeId, filters)}`, filename: `Factures_${period}.zip` }]}
                        />
                    ) : section === 'unbilled' && can.export && unbilled ? (
                        <ExportStudio reports={[{ key: 'unbilled_orders', filters: { month: period, store_id: storeId, ...unbilledParams(unbilledFilters) } }]} />
                    ) : undefined
                }
            />
            <SectionTabs sections={sections} active={section} label={t('fc.sections')} />
            {/* Each register's own filters follow every navigation (tabs, month, store, pages, return from a document). */}
            <FinanceFilters path={path} extra={(next) => ({ section, ...filterParams(filters, next !== period), ...unbilledParams(unbilledFilters, next !== period) })} period={period} storeId={storeId} stores={stores} />

            {section !== 'unbilled' && (shows('fin.reports.vat_reconciliation') || reconciliationOpen) && <BillingReconciliation data={reconciliation} monthText={monthText} storeText={store?.name ?? t('ux21.scope.allStores')} initiallyOpen={reconciliationOpen} />}
            {section !== 'unbilled' && Object.keys(pendingCredit).length > 0 && (
                <p className="-mt-2 mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-field border border-warning/30 bg-warning-soft px-3 py-2 text-[13px] text-warning" data-testid="pending-credit">
                    <span>{t('ux08.pending')}</span>
                    <MoneyLines strong amounts={Object.entries(pendingCredit).map(([currency, value]) => ({ currency, value }))} />
                    <Link href="/sales/returns?financial=pending" className="underline underline-offset-4">{t('ux08.pending.open')}</Link>
                </p>
            )}
            {section === 'invoices' && (
                <>
            <InvoiceRegisterToolbar path={path} period={period} filters={filters} />
            <div className="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1">
                <p className="text-[13px] text-ink-muted" data-testid="invoice-scope">
                    <span className="font-medium text-ink">{scope}</span> <span className="text-ink-faint">{t('ux21.scope.invBasis')}</span>
                </p>
                <div className="ms-auto hidden md:block"><ColumnVisibilityMenu columns={columns} isVisible={show} onToggle={cols.toggle} onReset={cols.reset} isDefault={cols.isDefault} /></div>
            </div>
            {/* Desktop/tablet: table */}
            <TableShell
                label={t('finance.billing.title')}
                state={invoices.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={emptyTitle}
                emptyAction={emptyAction}
                className="hidden md:block"
                footer={invoices.data.length === 0 ? undefined : <TablePager links={invoices.links} from={invoices.from} to={invoices.to} total={invoices.total} />}
            >
                <table className="erp-table">
                    <thead>
                        <tr>
                            <th className="px-3 py-2.5">{t('ux21.col.invoice')}</th>
                            <th className="px-3 py-2.5">{t('common.customer')}</th>
                            {show('due') && <th className="px-3 py-2.5">{t('ux21.col.due')}</th>}
                            {show('htnet') && <th className="num px-3 py-2.5">{t('ux21.col.htNet')}</th>}
                            {show('tva') && <th className="num px-3 py-2.5">{t('ux21.col.tva')}</th>}
                            {show('gross') && <th className="num px-3 py-2.5">{t('ux21.col.grossTtc')}</th>}
                            {show('credits') && <th className="num px-3 py-2.5">{t('ux21.col.credits')}</th>}
                            <th className="num px-3 py-2.5">{t('ux21.col.netTtc')}</th>
                            {show('collected') && <th className="num px-3 py-2.5" title={t('ux21.col.collectedHelp')}>{t('ux21.col.collected')}</th>}
                            <th className="num px-3 py-2.5" title={t('ux21.col.remainingHelp')}>{t('ux21.col.remaining')}</th>
                            <th className="px-3 py-2.5">{t('common.status')}</th>
                            <th className="px-3 py-2.5"><span className="sr-only">{t('common.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {invoices.data.map((invoice) => (
                            <tr key={invoice.id}>
                                <td className="whitespace-nowrap px-3 py-2.5">
                                    <Link className="bidi-isolate font-medium text-ink hover:underline" dir="ltr" href={withFinanceReturn(`/invoices/${invoice.id}`, current)}>{invoice.invoice_number}</Link>
                                    <span className="block text-[12px] text-ink-faint">{formatBusinessDate(invoice.invoice_date)}</span>
                                </td>
                                <td className="max-w-56 px-3 py-2.5"><bdi className="block truncate">{invoice.customer_company || invoice.customer_name || '—'}</bdi></td>
                                {show('due') && <td className={`whitespace-nowrap px-3 py-2.5 ${invoice.is_overdue ? 'text-danger' : 'text-ink-muted'}`}>{formatBusinessDate(invoice.due_date)}{invoice.is_overdue && <span className="block text-[12px]">{t('fc2.col.overdue')}</span>}</td>}
                                {show('htnet') && <td className="num px-3 py-2.5" dir="ltr" title={htTitle(invoice)}>{invoice.net_excl_tax ? formatMoney(invoice.net_excl_tax, invoice.currency_code) : '—'}</td>}
                                {show('tva') && <td className="num px-3 py-2.5" dir="ltr">{invoice.tax_total ? formatMoney(invoice.tax_total, invoice.currency_code) : '—'}</td>}
                                {show('gross') && <td className="num px-3 py-2.5" dir="ltr">{formatMoney(invoice.total_incl_tax, invoice.currency_code)}</td>}
                                {show('credits') && <td className="num px-3 py-2.5 text-danger" dir="ltr">{deduction(invoice.credited_amount)}</td>}
                                <td className="num px-3 py-2.5 font-medium" dir="ltr">{formatMoney(invoice.net_total_incl_tax, invoice.currency_code)}</td>
                                {show('collected') && <td className="num px-3 py-2.5 text-ink-muted" dir="ltr">{formatMoney(invoice.paid_amount, invoice.currency_code)}</td>}
                                <td className={`num px-3 py-2.5 font-semibold ${Number(invoice.outstanding) > 0 ? 'text-ink' : 'text-ink-faint'}`} dir="ltr">{formatMoney(invoice.outstanding, invoice.currency_code)}{multi(invoice) && <span className="block text-[11px] font-normal text-warning" title={t('ux21.col.multiHelp')}>{t('ux21.col.multi')}</span>}<span className="mt-1 block w-36 text-start font-normal">{progress(invoice)}</span></td>
                                <td className="px-3 py-2.5 text-ink-muted">
                                    <StatusBadge status={badge(invoice)}>{statusLabel(settlement(invoice))}</StatusBadge>
                                    {invoice.status === 'paid' && invoice.fully_paid_at && (
                                        <span className="block text-[11px] text-ink-faint">{formatBusinessDate(invoice.fully_paid_at)}</span>
                                    )}
                                </td>
                                <td className="whitespace-nowrap px-3 py-2.5 text-end">
                                    <a href={`/invoices/${invoice.id}/pdf`} target="_blank" rel="noreferrer" className="text-[13px] font-medium underline underline-offset-4" aria-label={`PDF ${invoice.invoice_number}`}>PDF</a>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
            {invoices.data.some(multi) && <p className="mt-2 hidden text-[12px] text-ink-muted md:block" data-testid="order-level-note">{t('ux21.col.orderLevelNote')}</p>}

            {/* Mobile: stacked cards */}
            <div className="space-y-3 md:hidden">
                {invoices.data.length === 0 ? (
                    <EmptyState compact title={emptyTitle} actions={emptyAction} />
                ) : (
                    <>
                        <ul className="space-y-3">
                        {invoices.data.map((invoice) => (
                            <li key={invoice.id} className="surface-card p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <Link href={withFinanceReturn(`/invoices/${invoice.id}`, current)} className="block truncate text-sm font-semibold text-ink">
                                            {invoice.invoice_number}
                                        </Link>
                                        <p className="truncate text-[13px] text-ink-muted">{invoice.customer_company || invoice.customer_name || '—'}</p>
                                    </div>
                                    <StatusBadge status={badge(invoice)}>{statusLabel(settlement(invoice))}</StatusBadge>
                                </div>
                                <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-1.5 text-[13px]">
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('common.date')}</dt>
                                        <dd className="text-ink-muted">
                                            {formatBusinessDate(invoice.invoice_date)}
                                            {invoice.status === 'paid' && invoice.fully_paid_at && (
                                                <span className="block text-[11px] text-ink-faint">{t('finance.billing.settledOn')} {invoice.fully_paid_at}</span>
                                            )}
                                        </dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('ux21.col.netTtc')}</dt>
                                        <dd className="font-medium text-ink">{formatMoney(invoice.net_total_incl_tax, invoice.currency_code)}{Number(invoice.credited_amount) !== 0 && <span className="block text-[12px] font-normal text-ink-muted">{formatMoney(invoice.total_incl_tax, invoice.currency_code)} · {deduction(invoice.credited_amount)}</span>}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('ux21.col.collected')}</dt>
                                        <dd className="text-ink-muted">{formatMoney(invoice.paid_amount, invoice.currency_code)}</dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-faint">{t('ux21.col.remaining')}</dt>
                                        <dd className="font-medium text-ink">{formatMoney(invoice.outstanding, invoice.currency_code)}{multi(invoice) && <span className="block text-[11px] font-normal text-warning">{t('ux21.col.multi')}</span>}</dd>
                                    </div>
                                </dl>
                            </li>
                        ))}
                    </ul>
                        <TablePager links={invoices.links} from={invoices.from} to={invoices.to} total={invoices.total} />
                    </>
                )}
            </div>
                </>
            )}

            {section === 'credit_notes' && (
                <>
                    <p className="mb-2 text-[13px] font-medium text-ink">{t('ux21.scope.creditNotes').replace('{month}', monthText)}</p>
                    <TableShell
                        label={t('fc.inv.s.creditNotes')}
                        className="hidden md:block"
                        state={!creditNotes || creditNotes.data.length === 0 ? 'empty' : 'ready'}
                        emptyTitle={t('fc2.inv.noCreditNotes')}
                        footer={creditNotes && creditNotes.data.length > 0 ? <TablePager links={creditNotes.links} from={creditNotes.from} to={creditNotes.to} total={creditNotes.total} /> : undefined}
                    >
                        <table className="erp-table min-w-[820px]">
                            <thead>
                                <tr>
                                    <th className="px-3 py-2.5">{t('fc2.inv.creditNoteNumber')}</th><th className="px-3 py-2.5">{t('common.customer')}</th><th className="px-3 py-2.5">{t('ux08.cn.origin')}</th>
                                    <th className="px-3 py-2.5">{t('creditNotes.reason')}</th><th className="num px-3 py-2.5">{t('fc.acct.ttc')}</th><th className="px-3 py-2.5">{t('ux08.cn.effect')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(creditNotes?.data ?? []).map((note) => (
                                    <tr key={note.id}>
                                        <td className="whitespace-nowrap px-3 py-2.5"><Link className="bidi-isolate font-medium hover:underline" dir="ltr" href={withFinanceReturn(`/credit-notes/${note.id}`, current)}>{note.credit_note_number ?? '—'}</Link><span className="block text-[12px] text-ink-faint">{formatBusinessDate(note.date)}</span></td>
                                        <td className="max-w-48 px-3 py-2.5"><bdi className="block truncate">{note.customer}</bdi></td>
                                        <td className="whitespace-nowrap px-3 py-2.5 text-[13px]">{origin(note)}</td>
                                        <td className="max-w-56 px-3 py-2.5 text-[13px] text-ink-muted"><span className="block truncate" title={note.reason}>{note.reason}</span></td>
                                        <td className="num whitespace-nowrap px-3 py-2.5 font-medium" dir="ltr" title={`${t('p3.inv.htNet')} ${formatMoney(note.net_excl_tax, note.currency_code)} · ${t('fc2.tva')} ${formatMoney(note.tax_total, note.currency_code)}`}>{deduction(note.total_incl_tax, note.currency_code)}</td>
                                        <td className="px-3 py-2.5">{effect(note)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </TableShell>
                    <ul className="space-y-2 md:hidden">
                        {(creditNotes?.data ?? []).length === 0 && <EmptyState compact title={t('fc2.inv.noCreditNotes')} />}
                        {(creditNotes?.data ?? []).map((note) => (
                            <li key={note.id} className="surface-card p-3">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <Link className="bidi-isolate text-sm font-semibold" dir="ltr" href={withFinanceReturn(`/credit-notes/${note.id}`, current)}>{note.credit_note_number ?? '—'}</Link>
                                        <p className="truncate text-[13px] text-ink-muted">{note.customer} · {formatBusinessDate(note.date)}</p>
                                    </div>
                                    <p className="shrink-0 text-sm font-semibold" dir="ltr">{deduction(note.total_incl_tax, note.currency_code)}</p>
                                </div>
                                <p className="mt-1 text-[13px]">{origin(note)}</p>
                                <p className="truncate text-[12px] text-ink-muted">{note.reason}</p>
                                <div className="mt-2">{effect(note)}</div>
                            </li>
                        ))}
                    </ul>
                    {creditNotes && creditNotes.data.length > 0 && <div className="md:hidden"><TablePager links={creditNotes.links} from={creditNotes.from} to={creditNotes.to} total={creditNotes.total} /></div>}
                </>
            )}
            {section === 'unbilled' && unbilled && <UnbilledRegister path={path} period={period} monthText={monthText} filters={unbilledFilters} data={unbilled} blockers={invoiceBlockers} policyBlockers={invoicePolicyBlockers} />}
        </ApplicationShell>
    );
}
