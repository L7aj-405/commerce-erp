import FinanceFilters, { monthLabel } from '@/components/finance/FinanceFilters';
import { Amount, FinancePageHeader, Kpi, KpiGroup } from '@/components/finance/FinanceUi';
import { ButtonLink } from '@/components/ui/Button';
import { ProgressBar } from '@/components/ui/FinanceVisuals';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { amountIn, currenciesOf, formatBusinessDate, formatMoney, type MoneyValue } from '@/utils/format';
import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import { Head, Link } from '@inertiajs/react';

type Account = { id: number; name: string; currency_code: string; configured: boolean; balance: string | null };
type Props = {
    organization: { id: number; name: string };
    period: string;
    accounts: { as_of: string; rows: Account[]; available: Record<string, string>; unconfigured: number } | null;
    flows: { receipts: Record<string, { gross: string; refunds: string; net: string }> | null; disbursements: Record<string, string> | null };
    obligations: { kpis: { planned: MoneyValue; paid: MoneyValue; remaining: MoneyValue; overdue: MoneyValue }; byCategory: { category: string; label: string; currency_code: string; amount: string }[] } | null;
    estimate: { expected: MoneyValue; remaining_outflows: MoneyValue; projected?: MoneyValue | null } | null;
    pending: { incoming: Record<string, { count: number; amount: string }> | null; outgoing: Record<string, { count: number; amount: string }> | null };
    upcoming: { outstanding: MoneyValue; expected_overdue: MoneyValue | null; upcoming_30d: MoneyValue | null } | null;
    can: { accounts: boolean; obligations: boolean; receipts: boolean };
};

/** UX-R13: Trésorerie & Dépenses. Actual balances and movements first; the estimate stands apart and says so. */
export default function FinanceTreasuryWorkspace({ organization, period, accounts, flows, obligations, estimate, pending, upcoming, can }: Props) {
    const { t, locale } = useI18n();
    const shows = useFinanceFeature();
    // Instruments still in flight stay visible whatever the level: a pending cheque is an obligation to follow.
    const inFlight = [pending.incoming, pending.outgoing].some((group) => group && Object.keys(group).length > 0);
    const perCurrency = (map: Record<string, string>) =>
        Object.keys(map).length === 0 ? <Amount value="0" /> : Object.entries(map).map(([currency, value]) => <span key={currency} className="block"><Amount value={value} currency={currency} strong /></span>);

    return (
        <ApplicationShell wide>
            <Head title={t('fx.ws.treasury')} />
            <FinancePageHeader title={t('fx.ws.treasury')} context={organization.name} />
            <FinanceFilters path="/finance/espaces/tresorerie" period={period} storeId={null} stores={[]} showStore={false} compact />

            {accounts && (
                <section aria-labelledby="ws-balances" className="surface-card mb-5 p-5">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 id="ws-balances" className="text-base font-semibold text-ink">{t('fx.ws.balances')}</h2>
                        <p className="text-[13px] text-ink-muted">{formatBusinessDate(accounts.as_of)}</p>
                    </div>
                    <div className="mt-3 flex flex-wrap items-baseline gap-x-6 gap-y-1">
                        {Object.entries(accounts.available).map(([currency, value]) => <p key={currency} className="text-3xl font-semibold tracking-tight text-ink tabular-nums" dir="ltr">{formatMoney(value, currency)}</p>)}
                        {Object.keys(accounts.available).length === 0 && <p className="text-sm text-ink-muted">{t('common.notConfigured')}</p>}
                    </div>
                    {accounts.unconfigured > 0 && <p className="mt-2 text-[13px] text-ink-muted">{t('fx.ws.unconfigured').replace('{n}', String(accounts.unconfigured))}</p>}
                    <ul className="mt-3 divide-y divide-line">
                        {accounts.rows.map((account) => (
                            <li key={account.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                <Link href={`/financial-accounts/${account.id}/movements`} className="min-w-0 truncate text-ink underline-offset-2 hover:underline" title={t('gf.tr.statement')}>{account.name}</Link>
                                {account.configured ? <Amount value={account.balance} currency={account.currency_code} strong /> : <span className="text-ink-muted">{t('gf.tr.openingMissing')}</span>}
                            </li>
                        ))}
                    </ul>
                    <div className="mt-3"><ButtonLink href="/financial-accounts" variant="outline" size="sm">{t('fx.ws.openAccounts')}</ButtonLink></div>
                </section>
            )}

            <section aria-labelledby="ws-flows" className="mb-5">
                <h2 id="ws-flows" className="mb-3 text-base font-semibold text-ink">{t('fx.ws.movements')} — {monthLabel(period, locale === 'ar' ? 'ar-MA' : 'fr-FR')}</h2>
                <KpiGroup label={t('fx.ws.movements')}>
                    {flows.receipts && <Kpi label={t('fx.ws.netReceipts')}>{perCurrency(Object.fromEntries(Object.entries(flows.receipts).map(([currency, f]) => [currency, f.net])))}</Kpi>}
                    {flows.disbursements && <Kpi label={t('fx.ws.disbursements')}>{perCurrency(flows.disbursements)}</Kpi>}
                    {obligations && <Kpi label={t('fx.ws.recordedCharges')} hint={`${t('fx.ws.paid')} ${formatMoney(obligations.kpis.paid)}`}><Amount value={obligations.kpis.planned} strong /></Kpi>}
                    {obligations && <Kpi label={t('fx.ws.overdueToPay')}><Amount value={obligations.kpis.overdue} strong /></Kpi>}
                </KpiGroup>
                {obligations && currenciesOf(obligations.kpis.planned).map((currency) => {
                    const planned = amountIn(obligations.kpis.planned, currency);
                    return Number(planned) > 0 ? (
                        <div key={currency} className="mt-3">
                            <ProgressBar value={amountIn(obligations.kpis.paid, currency)} max={planned} label={`${t('fx.ws.paidShare')} ${currency}`} />
                        </div>
                    ) : null;
                })}
            </section>

            {(pending.incoming || pending.outgoing || upcoming) && (shows('fin.treasury.pending') || inFlight) && (
                <section aria-labelledby="ws-pending" className="surface-card mb-5 p-5">
                    <h2 id="ws-pending" className="text-base font-semibold text-ink">{t('gf.tr.pending')}</h2>
                    <p className="mb-3 mt-1 text-[13px] text-ink-muted">{t('gf.tr.pending.help')}</p>
                    <KpiGroup label={t('gf.tr.pending')}>
                        {pending.incoming && <Kpi label={t('gf.tr.incomingInstruments')} href="/finance/clients/instruments">{Object.keys(pending.incoming).length === 0 ? <Amount value="0" /> : Object.entries(pending.incoming).map(([currency, row]) => <span key={currency} className="block"><Amount value={row.amount} currency={currency} strong /> <span className="text-xs text-ink-muted">({row.count})</span></span>)}</Kpi>}
                        {pending.outgoing && <Kpi label={t('gf.tr.outgoingInstruments')} href="/finance/situation-fin-de-mois/echeanciers-fournisseurs">{Object.keys(pending.outgoing).length === 0 ? <Amount value="0" /> : Object.entries(pending.outgoing).map(([currency, row]) => <span key={currency} className="block"><Amount value={row.amount} currency={currency} strong /> <span className="text-xs text-ink-muted">({row.count})</span></span>)}</Kpi>}
                        {upcoming && <Kpi label={t('gf.tr.collectionsOverdue')} href="/finance/clients/creances?section=forecasts&bucket=overdue"><Amount value={upcoming.expected_overdue ?? '0'} /></Kpi>}
                        {upcoming && <Kpi label={t('gf.ov.upcoming4w')} href="/finance/clients/creances?section=forecasts"><Amount value={upcoming.upcoming_30d ?? '0'} /></Kpi>}
                    </KpiGroup>
                </section>
            )}

            {obligations && (
                <section aria-labelledby="ws-topay" className="surface-card mb-5 p-5">
                    <h2 id="ws-topay" className="text-base font-semibold text-ink">{t('fx.ws.toPay')}</h2>
                    <p className="mb-3 mt-1 text-[13px] text-ink-muted">{t('fx.ws.toPay.help')}</p>
                    {obligations.byCategory.length === 0 && <p className="text-sm text-ink-muted">{t('fx.ws.nothingToPay')}</p>}
                    <ul className="divide-y divide-line">
                        {obligations.byCategory.map((row) => (
                            <li key={`${row.category}-${row.currency_code}`} className="flex items-center justify-between gap-3 py-2 text-sm">
                                <span className="text-ink">{row.label}</span>
                                <Amount value={row.amount} currency={row.currency_code} strong />
                            </li>
                        ))}
                    </ul>
                    <div className="mt-3 flex flex-wrap gap-2">
                        <ButtonLink href={`/finance/situation-fin-de-mois?month=${period}`} size="sm">{t('fx.ws.openCharges')}</ButtonLink>
                        <ButtonLink href="/finance/charges-recurrentes" variant="outline" size="sm">{t('fx.f.fin.charges.recurring')}</ButtonLink>
                    </div>
                </section>
            )}

            {estimate && (
                <section aria-labelledby="ws-estimate" className="surface-card border-dashed p-5" data-testid="ws-estimate">
                    <h2 id="ws-estimate" className="text-base font-semibold text-ink">{t('fx.ws.estimate')}</h2>
                    <p className="mb-3 mt-1 text-[13px] text-ink-muted">{t('fx.ws.estimate.help')}</p>
                    <dl className="space-y-1 text-sm">
                        {([[t('fx.ws.expectedIn'), estimate.expected], [t('fx.ws.expectedOut'), estimate.remaining_outflows], [t('fx.ws.projected'), estimate.projected ?? null]] as [string, MoneyValue | null][]).filter(([, value], index) => index < 2 || (can.accounts && value !== null)).map(([label, value]) => (
                            <div key={label} className="flex items-center justify-between gap-3"><dt className="text-ink-muted">{label}</dt><dd><Amount value={value} strong /></dd></div>
                        ))}
                    </dl>
                </section>
            )}

            {!can.accounts && <p className="mt-4 text-[13px] text-ink-muted">{t('fx.ws.noAccountsAccess')}</p>}
        </ApplicationShell>
    );
}
