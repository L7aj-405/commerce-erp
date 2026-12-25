import { MoneyLines, SegmentedBar } from '@/components/finance/FinanceUi';
import ExportStudio from '@/components/exports/ExportStudio';
import { PageNav } from '@/components/finance/PageNav';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink, DownloadLink } from '@/components/ui/Button';
import { MetricCard } from '@/components/ui/MetricCard';
import { TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatBusinessDate, formatMoney } from '@/utils/format';
import { withFinanceReturn } from '@/components/shell/FinanceReturnLink';
import type { SharedPageProps } from '@/types/app';
import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export type Aging = {
    as_of: string;
    rows: { customer_id: number; customer: string; currency_code: string | null; mixed_currency: boolean; multi_currency?: boolean; receivable: string | null; unbilled: string | null; total: string | null; overdue: string | null; bands: Record<string, string> | null }[];
    totals: Record<string, Record<string, string>>;
    /** Orders and invoices without a customer: one line per currency, never paginated. */
    anonymous: { customer_id: null; currency_code: string; receivable: string; unbilled: string; total: string; overdue: string; bands: Record<string, string>; anonymous: true }[];
    anonymous_totals: Record<string, Record<string, string>>;
    /** totals + anonymous_totals, per currency. */
    grand_totals: Record<string, Record<string, string>>;
    truncated: boolean;
    total_rows: number; page: number; pages: number; per_page: number;
};
export type Forecast = {
    today: string;
    by_currency: Record<string, Record<string, string>>;
    /** Past the contractual due date but expected later (schedule or promise precedence). */
    rescheduled_overdue?: Record<string, string>;
    installments: { customer_id: number | null; customer: string; order_id: number; order_number: string; sequence: number; due_date: string; amount: string; outstanding: string; currency_code: string; is_overdue: boolean }[];
    details?: { bucket: string | null; total_rows: number; sums: Record<string, string>; rows: { bucket: string; source: string; customer_id: number | null; customer: string; order_id: number; order_number: string; date: string; amount: string; currency_code: string }[] };
    instrument_totals?: Record<string, { count: number; amount: string }>;
    instruments: { id: number; customer: string; type: string; number: string; amount: string; currency_code: string; expected_date: string | null; maturity_date: string | null; state: string }[];
    truncated: boolean;
};
export type ReminderTemplates = Record<string, { label: { fr: string; ar: string }; fr: string; ar: string; customized: boolean }>;
export type Reminders = {
    /** The organization's current business date: the single date basis of the eligible list, the preview and the follow-up. */
    businessDate: string;
    templates: ReminderTemplates;
    overdueCustomers: { customer_id: number; customer: string; overdue: string; currency_code: string }[];
    canManageTemplates: boolean;
    followUps: { id: number; title: string; due_date: string | null; priority: string; customer: string; customer_id: number }[];
    promises: { id: number; promised_date: string; amount: string; currency_code: string; note: string | null; customer: string; customer_id: number }[];
};

const BANDS = ['not_due', '1_30', '31_60', '61_90', '90_plus', 'undated'] as const;
const BUCKETS = ['overdue', 'w1', 'w2', 'w3', 'w4', 'later', 'undated'] as const;
const bandTone = (band: string) => (band === 'not_due' ? 'info' : band === 'undated' ? 'muted' : 'danger');

/** "Balance âgée": per customer, invoice receivables + unbilled exposure combined per band (the two totals stay visible). */
export function AgingSection({ aging, canExport, query, openingByCurrency = {} }: { aging: Aging | null; canExport: boolean; query: string; openingByCurrency?: Record<string, string> }) {
    const { t } = useI18n();
    if (!aging) return null;
    const hasAnonymous = aging.anonymous.length > 0;
    const empty = aging.rows.length === 0 && !hasAnonymous;
    const totalsRow = (key: string, label: string, currency: string, values: Record<string, string> | undefined, className: string) => (
        <tr key={key} className={className}>
            <td className="px-3 py-2.5">{label} ({currency})</td>
            {['receivable', 'unbilled', 'total', ...BANDS].map((column) => <td key={column} className="num px-3 py-2.5" dir="ltr">{formatMoney(values?.[column] ?? '0', currency)}</td>)}
        </tr>
    );
    return (
        <>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm text-ink-muted">{t('fc3.aging.asOf')} <strong>{formatBusinessDate(aging.as_of)}</strong> — {t('fc3.aging.note')} {t('ux11.aging.contractual')}</p>
                {canExport && (
                    <ExportStudio
                        size="sm"
                        reports={[{ key: 'receivables_aging', filters: Object.fromEntries(new URLSearchParams(query)) }]}
                        downloads={[{ label: 'CSV', href: `/finance/clients/creances/balance-agee/export/csv?${query}`, filename: 'balance-agee.csv' }]}
                    />
                )}
            </div>
            {aging.truncated && <div className="mb-3"><Alert tone="warning">{t('fc2.accounts.tooMany')}</Alert></div>}
            {/* Distribution first: one bar per currency (currencies are never added). */}
            {Object.entries(aging.grand_totals).map(([currency, totals]) => (
                <section key={currency} className="surface-card mb-3 p-4" aria-label={`${t('fc.rec.s.aging')} ${currency}`}>
                    <div className="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                        <h3 className="text-sm font-semibold text-ink">{t('uat3.aging.grandTotal')} ({currency})</h3>
                        <p className="metric-value text-xl font-semibold text-ink" dir="ltr">{formatMoney(totals.total, currency)}</p>
                    </div>
                    <SegmentedBar currency={currency} label={`${t('fc.rec.s.aging')} ${currency}`} segments={BANDS.map((band) => ({ key: band, label: t(`fc2.band.${band}` as TranslationKey), value: totals[band] ?? '0', tone: bandTone(band) }))} />
                    {aging.anonymous_totals[currency] && (
                        <p className="mt-2 flex flex-wrap gap-x-4 text-[13px] text-ink-muted" data-testid="aging-split">
                            <span>{t('uat3.aging.identified')} <strong dir="ltr">{formatMoney(aging.totals[currency]?.total ?? '0', currency)}</strong></span>
                            <span>{t('uat3.aging.anonymous')} <strong dir="ltr">{formatMoney(aging.anonymous_totals[currency].total, currency)}</strong></span>
                        </p>
                    )}
                </section>
            ))}
            {Object.keys(openingByCurrency).length > 0 && (
                <p className="mb-3 flex flex-wrap items-center gap-x-3 text-[13px] text-ink-muted" data-testid="aging-opening">
                    <span>{t('ux09.aging.opening')}</span>
                    <MoneyLines strong amounts={Object.entries(openingByCurrency).map(([currency, value]) => ({ currency, value }))} />
                </p>
            )}
            <ul className="space-y-2 md:hidden">
                {aging.rows.map((row) => {
                    const late = BANDS.filter((band) => bandTone(band) === 'danger').reduce((sum, band) => sum + Number(row.bands?.[band] ?? 0), 0);
                    return (
                        <li key={`${row.customer_id}-${row.currency_code}`} className="surface-card p-3 text-sm">
                            <Link href={`/finance/clients/comptes/${row.customer_id}?section=schedule`} className="block truncate font-semibold">{row.customer}</Link>
                            <p className="mt-1 flex justify-between"><span className="text-ink-muted">{t('common.total')}</span><strong dir="ltr">{formatMoney(row.total, row.currency_code ?? 'MAD')}</strong></p>
                            {late > 0 && <p className="flex justify-between text-danger"><span>{t('fc2.col.overdue')}</span><span dir="ltr">{formatMoney(late.toFixed(4), row.currency_code ?? 'MAD')}</span></p>}
                        </li>
                    );
                })}
                {aging.anonymous.map((row) => (
                    <li key={`anonymous-${row.currency_code}`} className="surface-card p-3 text-sm">
                        <p className="truncate font-semibold">{t('uat3.aging.anonymous')}</p>
                        <p className="mt-1 flex justify-between"><span className="text-ink-muted">{t('common.total')}</span><strong dir="ltr">{formatMoney(row.total, row.currency_code)}</strong></p>
                        {Number(row.overdue) > 0 && <p className="flex justify-between text-danger"><span>{t('fc2.col.overdue')}</span><span dir="ltr">{formatMoney(row.overdue, row.currency_code)}</span></p>}
                    </li>
                ))}
            </ul>
            {aging.rows.length > 0 && <div className="md:hidden"><PageNav page={aging.page} pages={aging.pages} total={aging.total_rows} /></div>}
            <TableShell label={t('fc.rec.s.aging')} className={empty ? '' : 'hidden md:block'} state={empty ? 'empty' : 'ready'} emptyTitle={t('fc3.aging.empty')}>
                <table className="erp-table min-w-[1180px] text-sm">
                    <thead><tr>
                        <th className="px-3 py-2.5">{t('common.customer')}</th><th className="num px-3 py-2.5">{t('fc2.col.receivable')}</th><th className="num px-3 py-2.5">{t('fc2.col.unbilled')}</th><th className="num px-3 py-2.5">{t('common.total')}</th>
                        {BANDS.map((band) => <th key={band} className="num px-3 py-2.5">{t(`fc2.band.${band}` as TranslationKey)}</th>)}
                    </tr></thead>
                    <tbody>
                        {aging.rows.map((row) => (
                            <tr key={`${row.customer_id}-${row.currency_code}`}>
                                <td className="px-3 py-2.5 font-medium"><Link href={`/finance/clients/comptes/${row.customer_id}?section=schedule`}>{row.customer}</Link>{row.multi_currency && <span className="ms-2 rounded-full bg-sage px-2 py-0.5 text-[11px] font-normal text-ink-muted">{t('fin.ui.multiTag')} · {row.currency_code}</span>}</td>
                                {row.mixed_currency || !row.bands ? <td colSpan={9} className="px-3 py-2.5 text-ink-muted">{t('fc2.mixedCurrency')}</td> : (
                                    <>
                                        <td className="num px-3 py-2.5" dir="ltr">{formatMoney(row.receivable, row.currency_code ?? 'MAD')}</td>
                                        <td className="num px-3 py-2.5" dir="ltr">{formatMoney(row.unbilled, row.currency_code ?? 'MAD')}</td>
                                        <td className="num px-3 py-2.5 font-medium" dir="ltr">{formatMoney(row.total, row.currency_code ?? 'MAD')}</td>
                                        {BANDS.map((band) => <td key={band} className={`num px-3 py-2.5 ${band !== 'not_due' && band !== 'undated' && Number(row.bands?.[band]) > 0 ? 'text-danger' : ''}`} dir="ltr">{formatMoney(row.bands?.[band] ?? '0', row.currency_code ?? 'MAD')}</td>)}
                                    </>
                                )}
                            </tr>
                        ))}
                        {aging.anonymous.map((row) => (
                            <tr key={`anonymous-${row.currency_code}`} className="border-t-2 border-line" data-testid="aging-anonymous">
                                <td className="px-3 py-2.5 font-medium">{t('uat3.aging.anonymous')}</td>
                                <td className="num px-3 py-2.5" dir="ltr">{formatMoney(row.receivable, row.currency_code)}</td>
                                <td className="num px-3 py-2.5" dir="ltr">{formatMoney(row.unbilled, row.currency_code)}</td>
                                <td className="num px-3 py-2.5 font-medium" dir="ltr">{formatMoney(row.total, row.currency_code)}</td>
                                {BANDS.map((band) => <td key={band} className={`num px-3 py-2.5 ${band !== 'not_due' && band !== 'undated' && Number(row.bands[band]) > 0 ? 'text-danger' : ''}`} dir="ltr">{formatMoney(row.bands[band] ?? '0', row.currency_code)}</td>)}
                            </tr>
                        ))}
                        {Object.entries(aging.grand_totals).flatMap(([currency, grand]) => [
                            ...(hasAnonymous ? [
                                totalsRow(`identified-${currency}`, t('uat3.aging.identified'), currency, aging.totals[currency], 'border-t-2 border-line'),
                                totalsRow(`unidentified-${currency}`, t('uat3.aging.anonymous'), currency, aging.anonymous_totals[currency], ''),
                            ] : []),
                            totalsRow(`grand-${currency}`, t('uat3.aging.grandTotal'), currency, grand, 'font-semibold'),
                        ])}
                    </tbody>
                </table>
                <PageNav page={aging.page} pages={aging.pages} total={aging.total_rows} />
            </TableShell>
        </>
    );
}

/** "Échéances": the open installments of customer payment schedules (an order without a schedule keeps its stamped due date). */
export function DuesSection({ forecast }: { forecast: Forecast | null }) {
    const { t } = useI18n();
    if (!forecast) return null;
    return (
        <>
            <TableShell label={t('fc.rec.s.dues')} state={forecast.installments.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc3.dues.empty')}>
                <table className="erp-table min-w-[820px]">
                    <thead><tr><th className="px-4 py-2.5">{t('common.customer')}</th><th className="px-4 py-2.5">{t('fc2.settle.order')}</th><th className="px-4 py-2.5">#</th><th className="px-4 py-2.5">{t('fc2.due')}</th><th className="num px-4 py-2.5">{t('common.amount')}</th><th className="num px-4 py-2.5">{t('fc2.settle.remaining')}</th></tr></thead>
                    <tbody>
                        {forecast.installments.map((row) => (
                            <tr key={`${row.order_id}-${row.sequence}`}>
                                <td className="px-4 py-2.5">{row.customer_id ? <Link href={`/finance/clients/comptes/${row.customer_id}?section=schedule`}>{row.customer}</Link> : row.customer}</td>
                                <td className="px-4 py-2.5 font-medium">{row.order_number}</td><td className="px-4 py-2.5">{row.sequence}</td>
                                <td className={`px-4 py-2.5 ${row.is_overdue ? 'text-danger' : 'text-ink-muted'}`}>{formatBusinessDate(row.due_date)}{row.is_overdue && ` · ${t('fc2.col.overdue')}`}</td>
                                <td className="num px-4 py-2.5" dir="ltr">{formatMoney(row.amount, row.currency_code)}</td><td className="num px-4 py-2.5 font-medium" dir="ltr">{formatMoney(row.outstanding, row.currency_code)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
            <p className="mt-3 text-[13px] text-ink-muted">{t('fc3.dues.note')}</p>
        </>
    );
}

/**
 * "Prévisions" (UX-22): expected collections per window; each order's balance is counted once (installments, else promises, else due date).
 * Every bucket opens the exact rows recorded while its total was built, so the details always add up to it. A forecast is never guaranteed
 * cash; pending instruments are listed apart and never added.
 */
export function ForecastSection({ forecast, monthEnd }: { forecast: Forecast | null; monthEnd: boolean }) {
    const { t } = useI18n();
    const current = usePage().url;
    const permissions = usePage<SharedPageProps>().props.tenant.permissions;
    if (!forecast) return null;
    const currencies = Object.keys(forecast.by_currency);
    const details = forecast.details;
    const open = details?.bucket ?? null;
    const bucketHref = (bucket: string | null) => {
        const query = new URLSearchParams(window.location.search);
        query.set('section', 'forecasts');
        if (bucket === null) query.delete('bucket'); else query.set('bucket', bucket);
        return `${window.location.pathname}?${query.toString()}`;
    };
    // The weekly bucket labels already carry their day range.
    const days = (bucket: string) => (bucket === 'later' ? '28+' : '');
    const source = (s: string) => t(`ux22.src.${s}` as never);
    return (
        <>
            {forecast.truncated && <div className="mb-3"><Alert tone="warning">{t('fc2.accounts.tooMany')}</Alert></div>}
            <p className="mb-3 text-[13px] text-ink-muted" data-testid="forecast-basis">{t('ux22.fc.basis').replace('{date}', formatBusinessDate(forecast.today))}</p>
            {currencies.length === 0 && <Alert tone="info">{t('fc3.forecast.empty')}</Alert>}
            {currencies.map((currency) => (
                <div key={currency} className="mb-4">
                    {currencies.length > 1 && <h3 className="mb-2 text-sm font-semibold text-ink">{currency}</h3>}
                    <div className="surface-card mb-2 p-3">
                        <SegmentedBar currency={currency} label={`${t('fc.rec.s.forecasts')} ${currency}`} segments={[
                            { key: 'overdue', label: t('fc3.bucket.overdue'), value: forecast.by_currency[currency]?.overdue ?? '0', tone: 'danger' },
                            { key: 'soon', label: t('ux09.fc.next28'), value: (['w1', 'w2', 'w3', 'w4'] as const).reduce((sum, b) => sum + Number(forecast.by_currency[currency]?.[b] ?? 0), 0).toFixed(4), tone: 'info' },
                            { key: 'later', label: t('fc3.bucket.later'), value: forecast.by_currency[currency]?.later ?? '0', tone: 'positive' },
                            { key: 'undated', label: t('fc3.bucket.undated'), value: forecast.by_currency[currency]?.undated ?? '0', tone: 'muted' },
                        ]} />
                    </div>
                    {Number(forecast.rescheduled_overdue?.[currency] ?? 0) > 0 && (
                        <p className="mb-2 rounded-lg bg-sage px-3 py-2 text-[13px] text-ink-muted" data-testid="forecast-rescheduled">
                            {t('ux11.fc.rescheduled').replace('{amount}', formatMoney(forecast.rescheduled_overdue![currency], currency))}
                        </p>
                    )}
                    <div className="grid gap-2 sm:grid-cols-4 xl:grid-cols-7">
                        {BUCKETS.map((bucket) => {
                            const amount = forecast.by_currency[currency]?.[bucket] ?? '0';
                            const active = open === bucket;
                            return (
                                <Link key={bucket} href={bucketHref(active ? null : bucket)} preserveScroll aria-current={active ? 'true' : undefined}
                                    className={`rounded-xl border px-3 py-2.5 transition-colors hover:border-ink-faint ${active ? 'border-ink bg-sage' : 'border-line bg-surface'}`}>
                                    <span className="block text-[12px] font-medium text-ink-muted">{t(`fc3.bucket.${bucket}` as TranslationKey)}{days(bucket) && <span className="ms-1 text-ink-faint" dir="ltr">· {days(bucket)} {t('ux22.fc.daysShort')}</span>}</span>
                                    <span className={`num mt-0.5 block truncate text-base font-semibold ${bucket === 'overdue' && Number(amount) > 0 ? 'text-danger' : 'text-ink'}`} dir="ltr">{formatMoney(amount, currency)}</span>
                                    <span className="mt-0.5 block text-[11.5px] text-accent">{active ? t('ux22.fc.hide') : t('ux22.fc.show')}</span>
                                </Link>
                            );
                        })}
                    </div>
                </div>
            ))}
            {open && details && (
                <section className="surface-card mb-4 overflow-hidden" aria-label={t('ux22.fc.detail')} data-testid="forecast-detail">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5">
                        <h3 className="text-sm font-semibold text-ink">{t('ux22.fc.detail')} · {t(`fc3.bucket.${open}` as TranslationKey)}</h3>
                        <p className="text-[12.5px] text-ink-muted">
                            {details.total_rows} {t('fc6.page.rows')} · {Object.entries(details.sums).map(([c, sum]) => (
                                <strong key={c} className="num text-ink" dir="ltr">{formatMoney(sum, c)} {sum === (forecast.by_currency[c]?.[open] ?? '0') || Number(sum) === Number(forecast.by_currency[c]?.[open] ?? 0) ? '✓' : '≠'}</strong>
                            ))} <span className="text-ink-faint">{t('ux22.fc.reconciled')}</span>
                        </p>
                    </div>
                    <TableShell label={t('ux22.fc.detail')} state={details.rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('ux22.fc.noRows')}>
                        <table className="erp-table text-sm">
                            <thead><tr><th className="px-3 py-2">{t('common.customer')}</th><th className="px-3 py-2">{t('fc2.settle.order')}</th><th className="px-3 py-2">{t('ux22.fc.source')}</th><th className="px-3 py-2">{t('fc2.due')}</th><th className="num px-3 py-2">{t('common.amount')}</th></tr></thead>
                            <tbody>{details.rows.map((r, i) => (
                                <tr key={`${r.order_id}-${r.source}-${r.date}-${i}`}>
                                    <td className="px-3 py-2">{r.customer_id && permissions.includes('customers.view') ? <Link className="hover:underline" href={withFinanceReturn(`/finance/clients/comptes/${r.customer_id}?section=schedule`, current)}>{r.customer}</Link> : r.customer}</td>
                                    <td className="px-3 py-2 font-medium" dir="ltr">{permissions.includes('sales_orders.view') ? <Link className="hover:underline" href={withFinanceReturn(`/sales/orders/${r.order_id}`, current)}>{r.order_number}</Link> : r.order_number}</td>
                                    <td className="px-3 py-2 text-ink-muted">{source(r.source)}</td>
                                    <td className="px-3 py-2 text-ink-muted">{r.date ? formatBusinessDate(r.date) : t('fc2.undated')}</td>
                                    <td className="num px-3 py-2 font-medium" dir="ltr">{formatMoney(r.amount, r.currency_code)}</td>
                                </tr>
                            ))}</tbody>
                        </table>
                    </TableShell>
                    {details.total_rows > details.rows.length && <p className="border-t border-line px-4 py-2 text-[12px] text-ink-muted">{t('ux22.fc.capped').replace('{n}', String(details.rows.length)).replace('{m}', String(details.total_rows))}</p>}
                </section>
            )}
            <p className="mb-2 text-[13px] text-ink-muted">{t('fc3.forecast.note')} {monthEnd && <ButtonLink href="/finance/situation-fin-de-mois" size="sm" variant="outline">{t('fc3.forecast.monthEnd')}</ButtonLink>}</p>
            <section aria-label={t('ux22.fc.instruments')} className="mt-4">
                <h3 className="mb-1 text-sm font-semibold text-ink">{t('ux22.fc.instruments')}</h3>
                <p className="mb-2 text-[12.5px] text-ink-muted">
                    {t('ux22.fc.instrumentsNote')} {Object.entries(forecast.instrument_totals ?? {}).map(([c, v]) => <strong key={c} className="num text-ink" dir="ltr">{v.count} · {formatMoney(v.amount, c)} </strong>)}
                </p>
                <TableShell label={t('fc.inst.s.portfolio')} state={forecast.instruments.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc3.forecast.noInstruments')}>
                    <table className="erp-table min-w-[720px] text-sm">
                        <thead><tr><th className="px-4 py-2.5">{t('common.customer')}</th><th className="px-4 py-2.5">{t('fc2.col.type')}</th><th className="px-4 py-2.5">N°</th><th className="px-4 py-2.5">{t('fc3.inst.expected')}</th><th className="num px-4 py-2.5">{t('common.amount')}</th></tr></thead>
                        <tbody>{forecast.instruments.map((i) => (
                            <tr key={i.id}><td className="px-4 py-2.5">{i.customer}</td><td className="px-4 py-2.5">{i.type === 'cheque' ? t('fc2.inst.cheque') : t('fc2.inst.effet')}</td><td className="px-4 py-2.5 font-medium">{i.number}</td>
                                <td className="px-4 py-2.5 text-ink-muted">{i.expected_date || i.maturity_date ? formatBusinessDate(i.expected_date ?? i.maturity_date) : t('fc2.undated')}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(i.amount, i.currency_code)}</td></tr>
                        ))}</tbody>
                    </table>
                </TableShell>
            </section>
        </>
    );
}

/** "Relances": open follow-ups of the existing follow-up system + open promises. Read-only; nothing is sent automatically. */
/** Manual reminder: pick an overdue customer, a template and a language; preview the rendered text, copy it or record a follow-up. Nothing is sent. */
function ReminderComposer({ reminders, initialCustomerId }: { reminders: Reminders; initialCustomerId: number | null }) {
    const { t } = useI18n();
    const [customerId, setCustomerId] = useState<string>(initialCustomerId && reminders.overdueCustomers.some((c) => c.customer_id === initialCustomerId) ? String(initialCustomerId) : reminders.overdueCustomers[0] ? String(reminders.overdueCustomers[0].customer_id) : '');
    const [template, setTemplate] = useState<string>(Object.keys(reminders.templates)[0] ?? 'courtesy');
    const [language, setLanguage] = useState<'fr' | 'ar'>('fr');
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const [edit, setEdit] = useState<{ fr: string; ar: string } | null>(null);
    const preview = async () => {
        if (!customerId) return;
        const query = new URLSearchParams({ customer_id: customerId, template, language }).toString();
        const response = await fetch(`/finance/clients/creances/relances/apercu?${query}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        const body = (await response.json().catch(() => ({}))) as { message?: string };
        if (response.ok) {
            setError('');
            setMessage(body.message ?? '');
        } else {
            setMessage('');
            setError(body.message ?? t('p3.rem.error'));
        }
    };
    const record = () => router.post('/finance/clients/creances/relances/suivi', { customer_id: customerId, template, language }, { preserveScroll: true });
    const save = () => edit && router.post('/finance/clients/creances/relances/modele', { template, fr: edit.fr, ar: edit.ar }, { preserveScroll: true, onSuccess: () => setEdit(null) });
    return (
        <section aria-label={t('fc6.reminder.title')} className="surface-card space-y-3 p-4">
            <h3 className="text-sm font-semibold text-ink">{t('fc6.reminder.title')}</h3>
            <p className="text-[13px] text-ink-muted">{t('fc6.reminder.help')}</p>
            <Alert tone="info">{t('p3.rem.basis').replace('{date}', formatBusinessDate(reminders.businessDate))}</Alert>
            {error && <Alert tone="danger">{error}</Alert>}
            {reminders.overdueCustomers.length === 0 ? <p className="text-sm text-ink-muted">{t('p3.rem.none').replace('{date}', formatBusinessDate(reminders.businessDate))}</p> : (
                <div className="flex flex-wrap items-end gap-3">
                    <label className="text-sm">{t('common.customer')}
                        <select className="control-select mt-1 block h-10" value={customerId} onChange={(e) => { setCustomerId(e.target.value); setMessage(''); }}>
                            {reminders.overdueCustomers.map((c) => <option key={c.customer_id} value={c.customer_id}>{c.customer} — {formatMoney(c.overdue, c.currency_code)}</option>)}
                        </select>
                    </label>
                    <label className="text-sm">{t('fc6.reminder.template')}
                        <select className="control-select mt-1 block h-10" value={template} onChange={(e) => { setTemplate(e.target.value); setMessage(''); setEdit(null); }}>
                            {Object.entries(reminders.templates).map(([key, tpl]) => <option key={key} value={key}>{tpl.label[language]}</option>)}
                        </select>
                    </label>
                    <label className="text-sm">{t('fc6.reminder.language')}
                        <select className="control-select mt-1 block h-10" value={language} onChange={(e) => { setLanguage(e.target.value as 'fr' | 'ar'); setMessage(''); }}>
                            <option value="fr">Français</option><option value="ar">العربية</option>
                        </select>
                    </label>
                    <Button variant="outline" onClick={preview}>{t('fc6.reminder.preview')}</Button>
                </div>
            )}
            {message && (
                <div className="space-y-2">
                    <textarea readOnly dir={language === 'ar' ? 'rtl' : 'ltr'} value={message} rows={5} className="control-input w-full p-3 text-sm" />
                    <div className="flex gap-2">
                        <Button variant="secondary" size="sm" onClick={() => void navigator.clipboard?.writeText(message)}>{t('fc6.reminder.copy')}</Button>
                        <Button variant="secondary" size="sm" onClick={record}>{t('fc6.reminder.followUp')}</Button>
                    </div>
                </div>
            )}
            {reminders.canManageTemplates && (
                <div className="border-t border-line pt-3">
                    {edit === null ? <Button variant="outline" size="sm" onClick={() => setEdit({ fr: reminders.templates[template]?.fr ?? '', ar: reminders.templates[template]?.ar ?? '' })}>{t('fc6.reminder.edit')}</Button> : (
                        <div className="space-y-2">
                            <p className="text-[13px] text-ink-muted">{t('fc6.reminder.placeholders')} {'{customer} {organization} {amount} {currency} {due_date} {oldest_days}'}</p>
                            <textarea value={edit.fr} onChange={(e) => setEdit({ ...edit, fr: e.target.value })} rows={4} dir="ltr" className="control-input w-full p-3 text-sm" aria-label="Français" />
                            <textarea value={edit.ar} onChange={(e) => setEdit({ ...edit, ar: e.target.value })} rows={4} dir="rtl" className="control-input w-full p-3 text-sm" aria-label="العربية" />
                            <div className="flex gap-2"><Button size="sm" onClick={save}>{t('common.save')}</Button><Button variant="outline" size="sm" onClick={() => setEdit(null)}>{t('common.cancel')}</Button></div>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}

export function RemindersSection({ reminders, initialCustomerId = null }: { reminders: Reminders | null; initialCustomerId?: number | null }) {
    const { t } = useI18n();
    if (!reminders) return null;
    return (
        <div className="space-y-6">
            <Alert tone="info">{t('fc3.reminders.note')} <Link href="/work" className="underline">{t('nav.myWork')}</Link></Alert>
            <ReminderComposer reminders={reminders} initialCustomerId={initialCustomerId} />
            <TableShell label={t('fc3.reminders.followUps')} state={reminders.followUps.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc3.reminders.noFollowUps')}>
                <table className="erp-table min-w-[620px]"><thead><tr><th className="px-4 py-2.5">{t('common.customer')}</th><th className="px-4 py-2.5">{t('fc3.reminders.title')}</th><th className="px-4 py-2.5">{t('fc2.due')}</th></tr></thead>
                    <tbody>{reminders.followUps.map((f) => <tr key={f.id}><td className="px-4 py-2.5"><Link href={`/finance/clients/comptes/${f.customer_id}?section=schedule`}>{f.customer}</Link></td><td className="px-4 py-2.5">{f.title}</td><td className="px-4 py-2.5 text-ink-muted">{formatBusinessDate(f.due_date)}</td></tr>)}</tbody></table>
            </TableShell>
            <TableShell label={t('fc3.reminders.promises')} state={reminders.promises.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc3.reminders.noPromises')}>
                <table className="erp-table min-w-[620px]"><thead><tr><th className="px-4 py-2.5">{t('common.customer')}</th><th className="px-4 py-2.5">{t('fc3.promise.date')}</th><th className="num px-4 py-2.5">{t('common.amount')}</th><th className="px-4 py-2.5">{t('fc2.settle.notes')}</th></tr></thead>
                    <tbody>{reminders.promises.map((p) => <tr key={p.id}><td className="px-4 py-2.5"><Link href={`/finance/clients/comptes/${p.customer_id}?section=schedule`}>{p.customer}</Link></td><td className="px-4 py-2.5">{formatBusinessDate(p.promised_date)}</td>
                        <td className="num px-4 py-2.5" dir="ltr">{formatMoney(p.amount, p.currency_code)}</td><td className="px-4 py-2.5 text-ink-muted">{p.note ?? '—'}</td></tr>)}</tbody></table>
            </TableShell>
        </div>
    );
}
