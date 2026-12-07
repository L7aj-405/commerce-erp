import FinanceFilters, { monthLabel, type FinanceStore } from '@/components/finance/FinanceFilters';
import { Amount, FinancePageHeader, Kpi, KpiGroup, MiniBars } from '@/components/finance/FinanceUi';
import { ButtonLink, DownloadLink } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatMoney, type MoneyValue } from '@/utils/format';
import { Head } from '@inertiajs/react';

type Figures = { ventes_nettes: MoneyValue; facturation: MoneyValue; facturation_brute: MoneyValue; avoirs: MoneyValue; encaissements: MoneyValue; remboursements: MoneyValue; net_encaisse: MoneyValue };
type Props = {
    organization: { id: number; name: string };
    period: string;
    storeId: number | null;
    stores: FinanceStore[];
    current: Figures;
    previous: Figures;
    advances: Record<string, string>;
    trend: { currency: string; points: { month: string; sales: string; collections: string }[] }[];
    can: { export: boolean };
};

/** UX-R13: Activité mensuelle & Comptabilité. Revenue (sold, invoiced) and cash (received) are kept apart. */
export default function FinanceActivityWorkspace({ organization, period, storeId, stores, current, previous, advances, trend, can }: Props) {
    const { t, locale } = useI18n();
    const named = (month: string) => monthLabel(month, locale === 'ar' ? 'ar-MA' : 'fr-FR');
    const [year, month] = period.split('-').map(Number);
    const previousMonth = new Date(Date.UTC(year!, month! - 2, 1)).toISOString().slice(0, 7);
    const query = new URLSearchParams({ month: period });
    if (storeId) query.set('store_id', String(storeId));
    const to = (path: string, extra: Record<string, string> = {}) => `${path}?${new URLSearchParams({ ...Object.fromEntries(query), ...extra })}`;
    const before = (key: keyof Figures) => `${named(previousMonth)} : ⁦${formatMoney(previous[key])}⁩`;
    const advanceEntries = Object.entries(advances).filter(([, value]) => Number(value) > 0);

    return (
        <ApplicationShell wide>
            <Head title={t('fx.ws.activity')} />
            <FinancePageHeader title={t('fx.ws.activity')} context={organization.name} />
            <FinanceFilters path="/finance/espaces/activite" period={period} storeId={storeId} stores={stores} compact />

            <section aria-labelledby="ws-sold" className="mb-6">
                <h2 id="ws-sold" className="text-base font-semibold text-ink">{t('fx.ws.sold')} — {named(period)}</h2>
                <p className="mb-3 mt-1 text-[13px] text-ink-muted">{t('fx.ws.sold.help')}</p>
                <KpiGroup label={t('fx.ws.sold')}>
                    <Kpi label={t('fx.ws.sales')} hint={before('ventes_nettes')} href={to('/finance/ventes')} emphasis><Amount value={current.ventes_nettes} strong /></Kpi>
                    <Kpi label={t('fx.ws.invoiced')} hint={before('facturation')} href={to('/finance/clients/facturation')} emphasis><Amount value={current.facturation} strong /></Kpi>
                    <Kpi label={t('fx.ws.creditNotes')} hint={before('avoirs')} href={to('/finance/clients/facturation', { section: 'credit_notes' })}><Amount value={current.avoirs} /></Kpi>
                </KpiGroup>
            </section>

            <section aria-labelledby="ws-cash" className="mb-6">
                <h2 id="ws-cash" className="text-base font-semibold text-ink">{t('fx.ws.cash')}</h2>
                <p className="mb-3 mt-1 text-[13px] text-ink-muted">{t('fx.ws.cash.help')}</p>
                <KpiGroup label={t('fx.ws.cash')}>
                    <Kpi label={t('fx.ws.netReceipts')} hint={before('net_encaisse')} href={to('/finance/clients/encaissements')} emphasis><Amount value={current.net_encaisse} strong /></Kpi>
                    <Kpi label={t('fx.ws.grossReceipts')} hint={before('encaissements')}><Amount value={current.encaissements} /></Kpi>
                    <Kpi label={t('fx.ws.refunds')} hint={before('remboursements')} href={to('/finance/clients/encaissements', { section: 'refunds' })}><Amount value={current.remboursements} /></Kpi>
                    <Kpi label={t('fx.ws.advances')} href={to('/finance/clients/avances')}>
                        {advanceEntries.length === 0 ? <Amount value="0" /> : advanceEntries.map(([currency, value]) => <span key={currency} className="block"><Amount value={value} currency={currency} /></span>)}
                    </Kpi>
                </KpiGroup>
            </section>

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <section aria-labelledby="ws-trend" className="surface-card p-5">
                    <h2 id="ws-trend" className="mb-4 text-base font-semibold text-ink">{t('fx.ws.trend')}</h2>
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
                </section>

                <section aria-labelledby="ws-documents" className="surface-card p-5">
                    <h2 id="ws-documents" className="text-base font-semibold text-ink">{t('fx.ws.documents')}</h2>
                    <p className="mb-4 mt-1 text-[13px] text-ink-muted">{t('fx.ws.documents.help')}</p>
                    <div className="flex flex-col gap-2">
                        {can.export && <ButtonLink href={to('/finance/dossier-comptable')}>{t('fx.ws.package')}</ButtonLink>}
                        {can.export && <DownloadLink href={to('/finance/facturation/export/invoices-zip')} variant="outline">{t('fx.ws.invoicePdfs')}</DownloadLink>}
                        <ButtonLink href={to('/finance/clients/facturation', { section: 'credit_notes' })} variant="outline">{t('fx.ws.creditNoteDocs')}</ButtonLink>
                        <ButtonLink href={to('/finance/clients/facturation', { section: 'unbilled' })} variant="ghost">{t('fx.ws.toInvoice')}</ButtonLink>
                    </div>
                </section>
            </div>
        </ApplicationShell>
    );
}
