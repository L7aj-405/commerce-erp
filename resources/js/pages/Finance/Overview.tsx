import FinanceFilters, { monthLabel, type FinanceStore } from '@/components/finance/FinanceFilters';
import { Amount, ComparisonLine, Disclosure, FinancePageHeader, Kpi, KpiGroup, MiniBars } from '@/components/finance/FinanceUi';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { amountIn, currenciesOf, formatMoney, isMoneyNonZero, type MoneyValue } from '@/utils/format';
import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

type Flows = { receipts: MoneyValue; receipts_gross: MoneyValue; refunds: MoneyValue; disbursements: MoneyValue; net_movement: MoneyValue };
type DebtBuckets = { total: MoneyValue; overdue: MoneyValue; this_month: MoneyValue; next_month: MoneyValue; later: MoneyValue };
type Overview = {
    mode: 'historical' | 'current' | 'future';
    cash: {
        as_of: string;
        available: MoneyValue;
        incomplete_currencies: string[];
        accounts_count: number;
        unconfigured_count: number;
        store_filter_ignored: boolean;
    } | null;
    flows: { current: Flows; previous: Flows; disbursements_visible: boolean };
    positions: {
        customers: { outstanding: MoneyValue; unpaid_count: number; partial_count: number; opening_debt: MoneyValue | null; total_to_collect: MoneyValue | null; opening_store_scoped: boolean; overdue: MoneyValue | null; expected_overdue: MoneyValue | null; promised_later: MoneyValue | null; upcoming_30d: MoneyValue | null; undated: MoneyValue | null; truncated?: boolean } | null;
        suppliers: { suppliers: DebtBuckets; charges: DebtBuckets } | null;
    };
    activity: { current: { ventes_nettes: MoneyValue; facturation: MoneyValue }; previous: { ventes_nettes: MoneyValue; facturation: MoneyValue } };
    forecast: { expected: MoneyValue; remaining_outflows: MoneyValue; overdue: MoneyValue; projected: MoneyValue | null; shortage: MoneyValue | null } | null;
};
type Props = {
    organization: { id: number; name: string };
    period: string;
    storeId: number | null;
    stores: FinanceStore[];
    overview: Overview;
    trend: { currency: string; points: { month: string; sales: string; collections: string }[] }[];
    can: { accounts: boolean; obligations: boolean; receivables: boolean; export: boolean; expenses: boolean; suppliers: boolean };
};

/** One comparison line per currency: a change between two currencies is never computed. */
function Compare({ current, previous, label }: { current: MoneyValue; previous: MoneyValue; label: string }) {
    const codes = currenciesOf(current, previous);
    return (
        <div className="space-y-0.5">
            {codes.map((code) => (
                <div key={code} className="flex items-center gap-1.5">
                    {codes.length > 1 && <span className="text-[11px] font-semibold text-ink-muted">{code}</span>}
                    <ComparisonLine current={amountIn(current, code)} previous={amountIn(previous, code)} previousLabel={label} />
                </div>
            ))}
        </div>
    );
}

function Block({ id, title, help, children }: { id: string; title: string; help?: string; children: ReactNode }) {
    return (
        <section aria-labelledby={id} className="mb-6">
            <h2 id={id} className="text-base font-semibold text-ink">{title}</h2>
            {help && <p className="mb-3 mt-1 text-[13px] text-ink-muted">{help}</p>}
            {!help && <div className="mb-3" />}
            {children}
        </section>
    );
}

/** GF-02: « Vue d'ensemble ». Cash position, month flows, customer / supplier positions and commercial activity are kept apart. */
export default function FinanceOverview({ organization, period, storeId, stores, overview, trend, can }: Props) {
    const { t, locale } = useI18n();
    const shows = useFinanceFeature();
    const named = (month: string) => monthLabel(month, locale === 'ar' ? 'ar-MA' : 'fr-FR');
    const [year, month] = period.split('-').map(Number);
    const previousMonth = new Date(Date.UTC(year!, month! - 2, 1)).toISOString().slice(0, 7);
    const before = named(previousMonth);
    const query = new URLSearchParams({ month: period });
    if (storeId) query.set('store_id', String(storeId));
    const to = (path: string, extra: Record<string, string> = {}) => `${path}?${new URLSearchParams({ ...Object.fromEntries(query), ...extra })}`;
    const { cash, flows, positions, activity, forecast } = overview;
    const customers = positions.customers;
    const suppliers = positions.suppliers;
    const historical = overview.mode === 'historical';

    return (
        <ApplicationShell wide>
            <Head title={t('gf.nav.overview')} />
            <FinancePageHeader title={t('gf.nav.overview')} context={organization.name} />
            <FinanceFilters path="/finance" period={period} storeId={storeId} stores={stores} compact />

            {cash && (
                <Block id="ov-cash" title={t('gf.ov.cash')} help={historical ? t('gf.ov.cash.helpAsOf').replace('{date}', cash.as_of) : t('gf.ov.cash.help')}>
                    <KpiGroup label={t('gf.ov.cash')}>
                        <Kpi
                            label={t('gf.ov.available')}
                            href="/financial-accounts"
                            emphasis
                            hint={
                                cash.unconfigured_count > 0
                                    ? t('gf.ov.cash.incomplete').replace('{count}', String(cash.unconfigured_count))
                                    : cash.store_filter_ignored
                                      ? t('gf.ov.cash.orgWide')
                                      : undefined
                            }
                        >
                            <Amount value={cash.available} strong />
                        </Kpi>
                    </KpiGroup>
                    {cash.incomplete_currencies.length > 0 && cash.available !== null && (
                        <p className="mt-2 text-xs text-ink-muted">{t('gf.ov.cash.partialCurrencies').replace('{codes}', cash.incomplete_currencies.join(', '))}</p>
                    )}
                </Block>
            )}

            <Block id="ov-flows" title={`${t('gf.ov.flows')} — ${named(period)}`} help={t('gf.ov.flows.help')}>
                <KpiGroup label={t('gf.ov.flows')}>
                    <Kpi label={t('gf.ov.receipts')} href={to('/finance/clients/encaissements')} hint={<Compare current={flows.current.receipts} previous={flows.previous.receipts} label={before} />} emphasis>
                        <Amount value={flows.current.receipts} strong />
                    </Kpi>
                    {flows.disbursements_visible && (
                        <Kpi label={t('gf.ov.disbursements')} href={to('/finance/situation-fin-de-mois')} hint={<Compare current={flows.current.disbursements} previous={flows.previous.disbursements} label={before} />} emphasis>
                            <Amount value={flows.current.disbursements} strong />
                        </Kpi>
                    )}
                    {flows.disbursements_visible && (
                        <Kpi label={t('gf.ov.net')} hint={<Compare current={flows.current.net_movement} previous={flows.previous.net_movement} label={before} />} emphasis>
                            <Amount value={flows.current.net_movement} strong />
                        </Kpi>
                    )}
                </KpiGroup>
                <p className="mt-2 text-xs text-ink-muted">{t('gf.ov.net.note')}</p>
            </Block>

            {(customers || suppliers) && (
                <Block id="ov-positions" title={t('gf.ov.positions')} help={t('gf.ov.positions.help')}>
                    <div className="grid items-start gap-5 lg:grid-cols-2">
                        {customers && (
                            <section aria-labelledby="ov-customers" className="surface-card p-5">
                                <h3 id="ov-customers" className="mb-3 text-sm font-semibold text-ink">{t('gf.ov.customers')}</h3>
                                <KpiGroup label={t('gf.ov.customers')}>
                                    <Kpi label={t('gf.ov.owedByCustomers')} href={to('/finance/clients/creances')} emphasis hint={`${customers.unpaid_count + customers.partial_count} ${t('gf.ov.openOrders')}`}>
                                        <Amount value={customers.outstanding} strong />
                                    </Kpi>
                                    {customers.opening_debt !== null && (
                                        <Kpi label={t('gf.ov.customerOpening')} href={to('/finance/clients/creances', { section: 'aging' })}>
                                            <Amount value={customers.opening_debt} />
                                        </Kpi>
                                    )}
                                    {customers.total_to_collect !== null && (
                                        <Kpi label={t('gf.ov.customerTotal')} emphasis>
                                            <Amount value={customers.total_to_collect} strong />
                                        </Kpi>
                                    )}
                                    {customers.overdue !== null && (
                                        <Kpi label={t('gf.ov.overdueContract')} href={to('/finance/clients/creances', { section: 'aging' })}>
                                            <Amount value={customers.overdue} tone={isMoneyNonZero(customers.overdue) ? 'danger' : undefined} />
                                        </Kpi>
                                    )}
                                    {!historical && (
                                        <Kpi label={t('gf.ov.upcoming4w')} href={to('/finance/clients/creances', { section: 'forecasts' })}>
                                            <Amount value={customers.upcoming_30d ?? '0'} />
                                        </Kpi>
                                    )}
                                </KpiGroup>
                                {!historical && (isMoneyNonZero(customers.promised_later) || isMoneyNonZero(customers.expected_overdue)) && (
                                    <ul className="mt-3 space-y-1 text-xs text-ink-muted">
                                        {isMoneyNonZero(customers.promised_later) && (
                                            <li>{t('gf.ov.promisedLater')} : <Link href={to('/finance/clients/creances', { section: 'forecasts' })} className="underline underline-offset-2"><Amount value={customers.promised_later ?? '0'} /></Link></li>
                                        )}
                                        {isMoneyNonZero(customers.expected_overdue) && (
                                            <li>{t('gf.ov.expectedOverdue')} : <Link href={to('/finance/clients/creances', { section: 'forecasts', bucket: 'overdue' })} className="underline underline-offset-2"><Amount value={customers.expected_overdue ?? '0'} /></Link></li>
                                        )}
                                    </ul>
                                )}
                                {customers.opening_store_scoped && <p className="mt-2 text-xs text-ink-muted">{t('gf.ov.openingScoped')}</p>}
                                {customers.truncated && <p className="mt-2 text-xs text-ink-muted">{t('gf.ov.truncated')}</p>}
                                <p className="mt-3 text-xs">
                                    <Link href={to('/finance/clients')} className="text-ink-muted underline underline-offset-2 hover:text-ink">{t('gf.nav.customerSummary')}</Link>
                                </p>
                            </section>
                        )}
                        {suppliers && (
                            <section aria-labelledby="ov-suppliers" className="surface-card p-5">
                                <h3 id="ov-suppliers" className="mb-3 text-sm font-semibold text-ink">{t('gf.ov.suppliers')}</h3>
                                <KpiGroup label={t('gf.ov.suppliers')}>
                                    <Kpi label={t('gf.ov.supTotal')} href={to('/finance/depenses', { category: 'supplier' })} emphasis>
                                        <Amount value={suppliers.suppliers.total} strong />
                                    </Kpi>
                                    <Kpi label={t('gf.ov.supOverdue')} href={to('/finance/depenses', { category: 'supplier', status: 'overdue' })}>
                                        <Amount value={suppliers.suppliers.overdue} tone={isMoneyNonZero(suppliers.suppliers.overdue) ? 'danger' : undefined} />
                                    </Kpi>
                                    <Kpi label={t('gf.ov.supThisMonth')} href={to('/finance/depenses', { category: 'supplier' })}>
                                        <Amount value={suppliers.suppliers.this_month} />
                                    </Kpi>
                                    <Kpi label={t('gf.ov.supNextMonth')}>
                                        <Amount value={suppliers.suppliers.next_month} />
                                    </Kpi>
                                    <Kpi label={t('gf.ov.supLater')}>
                                        <Amount value={suppliers.suppliers.later} />
                                    </Kpi>
                                </KpiGroup>
                                <h4 className="mb-2 mt-4 text-[13px] font-semibold text-ink">{t('gf.ov.chargesTotal')}</h4>
                                <KpiGroup label={t('gf.ov.chargesTotal')}>
                                    <Kpi label={t('gf.ov.chargesTotal')} href={to('/finance/depenses')}>
                                        <Amount value={suppliers.charges.total} />
                                    </Kpi>
                                    <Kpi label={t('gf.ov.chargesOverdue')} href={to('/finance/depenses', { status: 'overdue' })}>
                                        <Amount value={suppliers.charges.overdue} tone={isMoneyNonZero(suppliers.charges.overdue) ? 'danger' : undefined} />
                                    </Kpi>
                                </KpiGroup>
                            </section>
                        )}
                    </div>
                </Block>
            )}

            <Block id="ov-activity" title={`${t('gf.ov.activity')} — ${named(period)}`} help={t('gf.ov.activity.help')}>
                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                    <KpiGroup label={t('gf.ov.activity')}>
                        <Kpi label={t('gf.ov.sales')} href={to('/finance/ventes')} hint={<Compare current={activity.current.ventes_nettes} previous={activity.previous.ventes_nettes} label={before} />} emphasis>
                            <Amount value={activity.current.ventes_nettes} strong />
                        </Kpi>
                        <Kpi label={t('gf.ov.invoiced')} href={to('/finance/clients/facturation')} hint={<Compare current={activity.current.facturation} previous={activity.previous.facturation} label={before} />} emphasis>
                            <Amount value={activity.current.facturation} strong />
                        </Kpi>
                    </KpiGroup>
                    {shows('fin.home.trend') && <div className="surface-card p-5">
                        <h3 className="mb-3 text-sm font-semibold text-ink">{t('fx.ws.trend')}</h3>
                        {trend.length === 0 && <p className="text-sm text-ink-muted">{t('fx.ws.noActivity')}</p>}
                        <div className="space-y-5">
                            {trend.map((series) => (
                                <div key={series.currency}>
                                    {(trend.length > 1 || series.currency !== 'MAD') && <p className="mb-2 text-[13px] font-semibold text-ink">{series.currency}</p>}
                                    <MiniBars
                                        label={`${t('fx.ws.trend')} ${series.currency}`}
                                        labelA={t('fx.ws.sales')}
                                        labelB={t('fx.ws.netReceipts')}
                                        format={(v) => formatMoney(v, series.currency)}
                                        points={series.points.map((p) => ({ month: p.month, a: p.sales, b: p.collections }))}
                                    />
                                </div>
                            ))}
                        </div>
                    </div>}
                </div>
            </Block>

            {forecast && shows('fin.overview.forecast') && (
                <Disclosure summary={t('gf.ov.forecast')}>
                    <p className="mb-3 text-[13px] text-ink-muted">{t('gf.ov.forecast.help')}</p>
                    <KpiGroup label={t('gf.ov.forecast')}>
                        <Kpi label={t('gf.ov.forecast.expected')}><Amount value={forecast.expected} /></Kpi>
                        <Kpi label={t('gf.ov.forecast.outflows')}><Amount value={forecast.remaining_outflows} /></Kpi>
                        {can.accounts && (
                            <Kpi label={t('gf.ov.forecast.projected')} hint={forecast.projected === null ? t('gf.ov.forecast.unavailable') : undefined}>
                                <Amount value={forecast.projected} strong />
                            </Kpi>
                        )}
                    </KpiGroup>
                </Disclosure>
            )}

            <p className="mt-6 text-xs text-ink-muted">
                {can.export && (
                    <Link href="/finance/dossier-comptable" className="underline underline-offset-2 hover:text-ink">{t('gf.ov.toReports')}</Link>
                )}
            </p>
        </ApplicationShell>
    );
}
