import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import ExportStudio from '@/components/exports/ExportStudio';
import FinanceFilters, { type FinanceStore } from '@/components/finance/FinanceFilters';
import { ParentTabs, UNAVAILABLE, useSection } from '@/components/finance/FinanceClientsKit';
import ReportTrends, { type Trends } from '@/components/finance/ReportTrends';
import { SkeletonRows } from '@/components/ui/Skeleton';
import { Alert } from '@/components/ui/Alert';
import DocBadge from '@/components/ui/DocBadge';
import { Button, ButtonLink, DownloadLink } from '@/components/ui/Button';
import { ReportGroup, ReportRow, type ReportExport } from '@/components/finance/ReportCatalog';
import { BanknoteIcon, ClockAlertIcon, FileTextIcon, FolderIcon, HistoryIcon, LandmarkIcon, ReceiptIcon, ShieldCheckIcon, TrendUpIcon, WalletIcon } from '@/components/ui/icons';
import PageHeader from '@/components/ui/PageHeader';
import { TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatMoney } from '@/utils/format';
import { Deferred, Head, router } from '@inertiajs/react';
import { useState } from 'react';

type Profit = {
    from: string; to: string; truncated: boolean;
    rows: { currency_code: string; customer_id: number; customer: string; revenue: string; covered_revenue: string; cost: string | null; margin: string | null; margin_rate: string | null; coverage_rate: string | null; status: 'complete' | 'partial' | 'unavailable'; missing_cost_lines: number; incomplete: boolean }[];
    totals_by_currency: Record<string, ProfitTotals>;
};
type ProfitTotals = { currency_code: string; revenue: string; covered_revenue: string; cost: string | null; margin: string | null; margin_rate: string | null; coverage_rate: string | null; status: 'complete' | 'partial' | 'unavailable'; missing_cost_lines: number; incomplete: number };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    stores: FinanceStore[];
    profitability: Profit | null;
    trends?: Trends;
    statementCustomers: { id: number; display_name: string }[];
    can: { export: boolean; accounts: boolean; monthEnd?: boolean; monthEndExport?: boolean; treasury?: boolean; supplierInvoices?: boolean };
};

const pct = (rate: string | null) => (rate === null ? UNAVAILABLE : `${(Number(rate) * 100).toFixed(1)} %`);

/**
 * FC-09 / UX-18 — reports hub. Every row is an access point to the page or export route that owns the report (same service, same
 * filters): nothing is recalculated here. Profitability and Journal keep their own tabs and are not repeated in the catalog.
 * Customer profitability is computed from the committed cost snapshots only and flags incomplete cost data per customer.
 */
export default function FinanceClientsReports({ organization, period, periodLabel, storeId, stores, profitability, trends, statementCustomers, can }: Props) {
    const { t } = useI18n();
    const section = useSection(['catalog', 'profitability'] as const, 'catalog');
    const [statementCustomer, setStatementCustomer] = useState('');
    const shows = useFinanceFeature();
    const money = (v: string | null, currency: string) => (v === null ? UNAVAILABLE : formatMoney(v, currency));
    const query = new URLSearchParams({ month: period, ...(storeId ? { store_id: String(storeId) } : {}) }).toString();
    const storeName = stores.find((s) => s.id === storeId)?.name ?? t('common.allStores');
    const xl = (href: string): ReportExport => ({ format: 'Excel', href });
    const pdf = (href: string): ReportExport => ({ format: 'PDF', href });
    const csv = (href: string): ReportExport => ({ format: 'CSV', href });
    // Exports are offered only to members who may export (each route re-checks finance.export server-side).
    const ex = (...list: ReportExport[]) => (can.export ? list : undefined);

    const statementPicker = can.accounts ? (
        <form
            className="flex min-w-[15rem] flex-1 items-center gap-2 sm:flex-none"
            onSubmit={(e) => { e.preventDefault(); if (statementCustomer) router.get(`/finance/clients/comptes/${statementCustomer}`, { section: 'statement' }); }}
        >
            <select className="control-select h-9 min-w-0 flex-1" aria-label={t('fc5.rep.statements')} value={statementCustomer} onChange={(e) => setStatementCustomer(e.target.value)}>
                <option value="">{t('p3.rep.statement.pick')}</option>
                {statementCustomers.map((c) => <option key={c.id} value={c.id}>{c.display_name}</option>)}
            </select>
            <Button type="submit" size="sm" variant="outline" disabled={!statementCustomer}>{t('p3.rep.statement.open')}</Button>
        </form>
    ) : <p className="text-[13px] text-ink-muted">{t('p3.rep.statement.noAccess')}</p>;

    return (
        <ApplicationShell wide>
            <Head title={`${t('nav.fin.reports')} — Finance`} />
            <PageHeader
                title={t('nav.fin.reports')}
                description={`${organization.name} · ${periodLabel} · ${storeName}`}
                actions={
                    <ExportStudio
                        reports={[
                            ...(can.export ? ['collections', 'collection_movements', 'invoices', 'unbilled_orders', 'receivables_aging'] : []),
                            ...(can.monthEndExport ? ['disbursements', 'supplier_obligations', 'supplier_balances'] : []),
                        ].map((key) => ({ key, filters: { month: period, store_id: storeId } }))}
                    />
                }
            />
            <ParentTabs group="reports" active={section} />
            <FinanceFilters path="/finance/clients/rapports" extra={{ section }} period={period} storeId={storeId} stores={stores} />

            {section === 'catalog' && (
                <>
                    {shows('fin.reports.trends') && (
                        <Deferred data="trends" fallback={<div className="surface-card mb-5 p-4" aria-busy="true"><SkeletonRows rows={3} /></div>}>
                            {trends ? <ReportTrends trends={trends} /> : <span />}
                        </Deferred>
                    )}
                    <div className="mb-3 flex flex-wrap items-center justify-end gap-x-4 gap-y-1">
                        <details className="group text-xs text-ink-muted">
                            <summary className="cursor-pointer select-none rounded-field px-1 py-0.5 hover:text-ink focus-visible:outline-2 focus-visible:outline-primary">{t('rep.scope.legendTitle')}</summary>
                            <p className="mt-1 max-w-md text-ink-faint">{t('rep.scope.legend')}</p>
                        </details>
                    </div>
                    {/* One canonical destination per report, grouped by the question it answers. */}
                    <div className="grid items-start gap-6 lg:grid-cols-2">
                        <ReportGroup id="rep-accounts" icon={WalletIcon} accent="amber" title={t('ux09.q.owed')}>
                            {shows('fin.collection.aging') && <ReportRow icon={ClockAlertIcon} scope="monthEnd" title={t('fc.rec.s.aging')} help={t('fc5.rep.aging.help')} href={`/finance/clients/creances?section=aging&${query}`}
                                exports={ex(csv(`/finance/clients/creances/balance-agee/export/csv?${query}`), xl(`/finance/clients/creances/balance-agee/export/xlsx?${query}`))} />}
                            {shows('fin.collection.forecast') && <ReportRow icon={HistoryIcon} scope="current" title={t('fc.rec.s.forecasts')} help={t('fc5.rep.forecast.help')} href={`/finance/clients/creances?section=forecasts&${query}`} />}
                            <ReportRow icon={WalletIcon} scope="current" title={t('fc5.rep.balances')} help={t('fc5.rep.balances.help')} href="/finance/clients/comptes"
                                exports={ex(csv('/finance/clients/comptes/export/csv'), xl('/finance/clients/comptes/export/xlsx'))} />
                            <ReportRow icon={FileTextIcon} scope="current" title={t('fc5.rep.statements')} help={t('rep.statements.help')} href="" custom={statementPicker} />
                            {shows('fin.risk.credit') && <ReportRow icon={ShieldCheckIcon} scope="current" title={t('fc5.rep.credit')} help={t('fc5.rep.credit.help')} href="/finance/clients/credit" />}
                        </ReportGroup>
                        <div className="flex min-w-0 flex-col gap-6">
                            {(shows('fin.reports.sales') || shows('fin.reports.vat_reconciliation')) && (
                            <ReportGroup id="rep-sales" icon={TrendUpIcon} accent="blue" title={t('ux09.q.sold')}>
                                {shows('fin.reports.sales') && <ReportRow icon={TrendUpIcon} scope="month" title={t('nav.salesReport')} help={t('fc.reports.sales.help')} href={`/finance/ventes?${query}`}
                                    exports={ex(xl(`/finance/export/xlsx?${query}`), pdf(`/finance/export/pdf?${query}`))} exportNote={t('rep.sales.exportNote')} />}
                                {shows('fin.reports.vat_reconciliation') && <ReportRow icon={ReceiptIcon} scope="month" title={t('fc5.rep.vat')} help={t('fc5.rep.vat.help')} href={`/finance/clients/facturation?section=invoices&recon=1&${query}`} />}
                            </ReportGroup>
                            )}
                            <ReportGroup id="rep-cash" icon={BanknoteIcon} accent="mint" title={t('ux09.q.received')}>
                                {shows('fin.payments.monthly_analysis') && <ReportRow icon={BanknoteIcon} scope="month" title={t('rep.cash.title')} help={t('fc.reports.cash.help')} href={`/finance/ca-encaisse?${query}`}
                                    exports={ex(xl(`/finance/ca-encaisse/export/xlsx?${query}`), pdf(`/finance/ca-encaisse/export/pdf?${query}&orientation=landscape`))} />}
                                {shows('fin.payments.instruments') && <ReportRow icon={LandmarkIcon} scope="current" title={t('rep.instruments.title')} help={t('fc5.rep.instruments.help')} href="/finance/clients/instruments" />}
                            </ReportGroup>
                            {shows('fin.reports.profitability') && (
                            <ReportGroup id="rep-performance" icon={TrendUpIcon} accent="blue" title={t('ux09.q.performance')}>
                                <ReportRow icon={TrendUpIcon} scope="month" title={t('fc.reports.profitability')} help={t('fc5.profit.note')} href={`/finance/clients/rapports?section=profitability&${query}`}
                                    exports={ex(csv(`/finance/clients/rapports/rentabilite/export/csv?${query}`), xl(`/finance/clients/rapports/rentabilite/export/xlsx?${query}`))} />
                            </ReportGroup>
                            )}
                            {(can.monthEnd || can.supplierInvoices || can.treasury) && shows('fin.reports.payables') && (
                            <ReportGroup id="rep-payable" icon={BanknoteIcon} accent="amber" title={t('gf.rep.payable')}>
                                {can.monthEnd && <ReportRow icon={BanknoteIcon} scope="month" title={t('gf.exp.title')} help={t('gf.rep.expenses.help')} href={`/finance/depenses?${query}`}
                                    exports={can.monthEndExport ? [xl(`/finance/situation-fin-de-mois/export/xlsx?${query}`)] : undefined} exportNote={t('gf.rep.expenses.exportNote')} />}
                                {can.monthEnd && <ReportRow icon={FileTextIcon} scope="current" title={t('nav.supplierInstallments')} help={t('gf.rep.installments.help')} href="/finance/situation-fin-de-mois/echeanciers-fournisseurs" />}
                                {can.supplierInvoices && <ReportRow icon={ReceiptIcon} scope="current" title={t('nav.supplierInvoices')} help={t('gf.rep.supplierInvoices.help')} href="/finance/factures-fournisseurs" />}
                                {can.treasury && <ReportRow icon={LandmarkIcon} scope="current" title={t('gf.nav.treasury')} help={t('gf.rep.treasury.help')} href="/finance/espaces/tresorerie" />}
                            </ReportGroup>
                            )}
                            <ReportGroup id="rep-closing" icon={FolderIcon} accent="amber" title={t('ux09.q.closing')}>
                                {can.monthEnd && <ReportRow icon={ShieldCheckIcon} scope="month" title={t('nav.monthEndSituation')} help={t('gf.rep.monthEnd.help')} href={`/finance/situation-fin-de-mois?${query}`} />}
                                {can.export && <ReportRow icon={FolderIcon} scope="month" title={t('rep.pkg.title')} help={`${t('rep.pkg.context').replace('{month}', periodLabel).replace('{store}', storeName)}`} href={`/finance/dossier-comptable?${query}`} />}
                                {shows('fin.reports.journal') && <ReportRow icon={HistoryIcon} scope="month" title={t('ux09.journal')} help={t('ux09.journal.help')} href={`/finance/clients/journal?${query}`}
                                    exports={ex(csv(`/finance/clients/journal/export/csv?${query}`), xl(`/finance/clients/journal/export/xlsx?${query}`))} />}
                            </ReportGroup>
                        </div>
                    </div>
                </>
            )}

            {section === 'profitability' && profitability && (
                <>
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <p className="text-sm text-ink-muted">{t('fc5.profit.note')}</p>
                        {can.export && <div className="flex gap-2"><DownloadLink href={`/finance/clients/rapports/rentabilite/export/csv?${query}`} variant="secondary" size="sm">CSV</DownloadLink><DownloadLink href={`/finance/clients/rapports/rentabilite/export/xlsx?${query}`} variant="secondary" size="sm">Excel</DownloadLink></div>}
                    </div>
                    {Object.values(profitability.totals_by_currency).filter((totals) => totals.incomplete === 1).map((totals) => (
                        <div key={totals.currency_code} className="mb-3"><Alert tone="warning">{totals.status === 'unavailable' ? t('p3.profit.unavailableNote') : t('fc5.profit.incomplete')} ({totals.missing_cost_lines}) · {t('p3.profit.coverage')} : {pct(totals.coverage_rate)}{Object.keys(profitability.totals_by_currency).length > 1 && ` · ${totals.currency_code}`}</Alert></div>
                    ))}
                    {profitability.truncated && <div className="mb-3"><Alert tone="warning">{t('fc2.accounts.tooMany')}</Alert></div>}
                    <TableShell label={t('fc.reports.profitability')} state={profitability.rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc5.profit.empty')}>
                        <table className="erp-table min-w-[900px] text-sm">
                            <thead><tr><th className="px-4 py-2.5">{t('common.customer')}</th><th className="num px-4 py-2.5">{t('fc5.profit.revenue')}</th><th className="num px-4 py-2.5">{t('fc5.profit.covered')}</th><th className="num px-4 py-2.5">{t('p3.profit.coverage')}</th>
                                <th className="num px-4 py-2.5">{t('fc5.profit.cost')}</th><th className="num px-4 py-2.5">{t('fc5.profit.margin')}</th><th className="num px-4 py-2.5">{t('fc5.profit.rate')}</th><th className="px-4 py-2.5">{t('common.status')}</th></tr></thead>
                            <tbody>
                                {profitability.rows.map((r) => (
                                    <tr key={`${r.customer_id}-${r.currency_code}`}>
                                        <td className="px-4 py-2.5 font-medium">{r.customer}</td>
                                        <td className="num px-4 py-2.5" dir="ltr">{formatMoney(r.revenue, r.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(r.covered_revenue, r.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{pct(r.coverage_rate)}</td>
                                        <td className="num px-4 py-2.5" dir="ltr">{money(r.cost, r.currency_code)}</td><td className="num px-4 py-2.5 font-medium" dir="ltr">{money(r.margin, r.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{pct(r.margin_rate)}</td>
                                        <td className="px-4 py-2.5">{r.status === 'unavailable' ? <DocBadge tone="warning">{t('p3.profit.unavailable')} ({r.missing_cost_lines})</DocBadge> : r.incomplete ? <DocBadge tone="warning">{t('p3.profit.partial')} ({r.missing_cost_lines})</DocBadge> : <DocBadge tone="positive">{t('fc5.profit.complete')}</DocBadge>}</td>
                                    </tr>
                                ))}
                                {Object.values(profitability.totals_by_currency).map((totals) => (
                                    <tr key={totals.currency_code} className="font-semibold"><td className="px-4 py-2.5">{t('common.total')}{Object.keys(profitability.totals_by_currency).length > 1 && ` (${totals.currency_code})`}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(totals.revenue, totals.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(totals.covered_revenue, totals.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{pct(totals.coverage_rate)}</td>
                                        <td className="num px-4 py-2.5" dir="ltr">{money(totals.cost, totals.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{money(totals.margin, totals.currency_code)}</td><td className="num px-4 py-2.5" dir="ltr">{pct(totals.margin_rate)}</td><td /></tr>
                                ))}
                            </tbody>
                        </table>
                    </TableShell>
                </>
            )}
        </ApplicationShell>
    );
}
