import { ComparisonLine, MiniBars } from '@/components/finance/FinanceUi';
import { useI18n } from '@/i18n';
import { formatMoney } from '@/utils/format';

export type Trends = {
    /** Single currency of the organization's sales and invoices over the window; null when several (they are then not consolidated). */
    commercial_currency: string | null;
    months: { month: string; label: string; sales: string | null; invoicing: string | null }[];
    receipts: Record<string, { month: string; gross: string; refunds: string; net: string }[]>;
};

/** Six months ending with the selected one, from the same monthly services as the reports below. Exact values stay in the reports. */
export default function ReportTrends({ trends }: { trends: Trends }) {
    const { t } = useI18n();
    const last = trends.months[trends.months.length - 1];
    const before = trends.months[trends.months.length - 2];
    const currency = trends.commercial_currency;

    return (
        <section className={`mb-5 grid gap-3 ${currency ? 'lg:grid-cols-2' : ''}`} aria-label={t('ux09.trends')}>
            {/* An unavailable chart takes one line, never an empty card. */}
            {!currency && <p className="text-[13px] text-ink-muted">{t('ux09.trends.multiCurrency')}</p>}
            {currency && last && before && last.sales !== null && before.sales !== null && (
                <div className="surface-card p-4">
                    <h2 className="text-sm font-semibold text-ink">{t('ux09.trends.sold')}</h2>
                        <div className="my-2 flex flex-wrap gap-x-6 gap-y-2">
                            {([['ux09.sales', last.sales, before.sales], ['ux09.invoicing', last.invoicing ?? '0', before.invoicing ?? '0']] as const).map(([key, now, previous]) => (
                                <div key={key}>
                                    <p className="text-[12px] text-ink-muted">{t(key)}</p>
                                    <p className="metric-value text-lg font-semibold text-ink" dir="ltr">{formatMoney(now, currency)}</p>
                                    <ComparisonLine current={now} previous={previous} previousLabel={before.label} />
                                </div>
                            ))}
                        </div>
                        <MiniBars label={t('ux09.trends.sold')} labelA={t('ux09.sales')} labelB={t('ux09.invoicing')} format={(value) => formatMoney(value, currency)}
                            points={trends.months.map((m) => ({ month: m.month, a: m.sales ?? '0', b: m.invoicing ?? '0' }))} />
                </div>
            )}
            <div className="surface-card p-4">
                <h2 className="text-sm font-semibold text-ink">{t('ux09.trends.received')}</h2>
                {Object.keys(trends.receipts).length === 0 && <p className="mt-2 text-[13px] text-ink-muted">{t('ux07.flows.none')}</p>}
                {Object.entries(trends.receipts).map(([code, series]) => {
                    const now = series[series.length - 1]!;
                    const previous = series[series.length - 2]!;
                    return (
                        <div key={code} className="mt-2">
                            <div className="my-2 flex flex-wrap gap-x-6 gap-y-2">
                                <div>
                                    <p className="text-[12px] text-ink-muted">{t('ux07.flows.net')} ({code})</p>
                                    <p className="metric-value text-lg font-semibold text-ink" dir="ltr">{formatMoney(now.net, code)}</p>
                                    <ComparisonLine current={now.net} previous={previous.net} previousLabel={before?.label ?? previous.month} />
                                </div>
                                <div>
                                    <p className="text-[12px] text-ink-muted">{t('ux07.flows.refunds')}</p>
                                    <p className="metric-value text-lg font-semibold text-ink" dir="ltr">{formatMoney(now.refunds, code)}</p>
                                </div>
                            </div>
                            <MiniBars label={`${t('ux09.trends.received')} ${code}`} labelA={t('ux07.flows.gross')} labelB={t('ux07.flows.net')} format={(value) => formatMoney(value, code)}
                                points={series.map((p) => ({ month: p.month, a: p.gross, b: p.net }))} />
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
