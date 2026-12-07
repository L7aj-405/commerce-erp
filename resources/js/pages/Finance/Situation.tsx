import { DownloadLink } from "@/components/ui/Button";
import {
    CashFlowChart,
    RankedMoneyChart,
    SalesCollectionsChart,
    busySeries,
    seriesTitle,
    type CurrencySeries,
} from "@/components/dashboard/DashboardCharts";
import FinanceFilters, {
    type FinanceStore,
} from "@/components/finance/FinanceFilters";
import PageHeader from "@/components/ui/PageHeader";
import { MetricCard } from "@/components/ui/MetricCard";
import ApplicationShell from "@/layouts/ApplicationShell";
import { useI18n } from "@/i18n";
import { amountIn, currenciesOf, formatMoney, isMoneyNegative, isMoneyNonZero, isMoneyPositive, type MoneyValue } from "@/utils/format";
import { Head } from "@inertiajs/react";
import type { ReactNode } from "react";

type Situation = {
    period: string;
    label: string;
    ventes: MoneyValue;
    ventes_nettes: MoneyValue;
    facturation: MoneyValue;
    facturation_brute: MoneyValue;
    avoirs: MoneyValue;
    encaissements: MoneyValue;
    remboursements: MoneyValue;
    net_encaisse: MoneyValue;
    creances_debut: MoneyValue;
    creances_fin: MoneyValue;
    obligations_remboursement_debut: MoneyValue;
    obligations_remboursement: MoneyValue;
    position_nette_debut: MoneyValue;
    position_nette_fin: MoneyValue;
    reconciliation: {
        expected_fin: MoneyValue;
        variance: MoneyValue;
        unapplied_payments: MoneyValue;
    };
    customer_position: { expected_fin: MoneyValue; variance: string };
};

type Props = {
    organization: { id: number; name: string };
    period: string;
    storeId: number | null;
    stores: FinanceStore[];
    situation: Situation;
    dashboard: {
        primary: {
            net_collections: MoneyValue;
            receivables: MoneyValue;
            treasury_balance: MoneyValue;
            treasury_projected: MoneyValue;
        };
        secondary: {
            net_sales: MoneyValue;
            net_billing: MoneyValue;
            refunds: MoneyValue;
            remaining_obligations: MoneyValue;
            expected_collections: MoneyValue;
            overdue: MoneyValue;
            shortage: MoneyValue;
        };
        charts: {
            sales_vs_collections: CurrencySeries<{
                label: string;
                sales: string;
                collections: string;
            }>;
            cash_flow: CurrencySeries<{
                label: string;
                incoming: string;
                outgoing: string;
            }>;
            receivables: {
                counts: { unpaid: number; partially_paid: number };
                amounts: { unpaid: MoneyValue; partially_paid: MoneyValue };
            };
            obligations: Array<{
                category: string;
                label: string;
                amount: string;
                currency_code: string;
            }>;
        };
        treasury: {
            mode: "historical" | "current" | "future";
            balance: { complete: boolean; reason: string | null };
            expected: MoneyValue;
            remaining_outflows: MoneyValue;
            overdue: MoneyValue;
            projected: MoneyValue;
            shortage: MoneyValue;
        };
    };
    can: { receivables: boolean; export: boolean };
};

export default function FinanceSituation({
    organization,
    period,
    storeId,
    stores,
    situation,
    dashboard,
    can,
}: Props) {
    const { t } = useI18n();
    const q = (extra: Record<string, string | number | undefined> = {}) => ({
        month: period,
        store_id: storeId ?? "",
        ...extra,
    });

    const hasVariance = isMoneyNonZero(situation.customer_position.variance);
    // The two ranked charts show one currency each.
    const buckets = dashboard.charts.receivables.amounts;
    const receivableSeries = busySeries(
        currenciesOf(buckets.unpaid, buckets.partially_paid).map((currency) => ({
            currency,
            points: [
                { label: t("finance.unpaid"), value: amountIn(buckets.unpaid, currency) },
                { label: t("finance.partiallyPaid"), value: amountIn(buckets.partially_paid, currency) },
            ],
        })),
        (point) => Number(point.value) !== 0,
    );
    const obligationSeries = busySeries(
        [...new Set(dashboard.charts.obligations.map((row) => row.currency_code))].map((currency) => ({
            currency,
            points: dashboard.charts.obligations.filter((row) => row.currency_code === currency).map((row) => ({ label: row.label, value: row.amount })),
        })),
        (point) => Number(point.value) !== 0,
    );

    return (
        <ApplicationShell wide>
            <Head title={t("finance.monthlyOverview")} />
            <PageHeader
                title={t("finance.monthlyOverview")}
                description={`${organization.name} · ${situation.label}`}
                actions={
                    can.export ? (
                        <div className="flex gap-2">
                            <DownloadLink
                                href={`/finance/export/xlsx?${new URLSearchParams(q() as Record<string, string>).toString()}`}
                                variant="secondary"
                                size="sm"
                            >
                                {t("finance.exportXlsx")}
                            </DownloadLink>
                            <DownloadLink
                                href={`/finance/export/pdf?${new URLSearchParams(q() as Record<string, string>).toString()}`}
                                variant="secondary"
                                size="sm"
                            >
                                {t("finance.exportPdf")}
                            </DownloadLink>
                        </div>
                    ) : undefined
                }
            />

            <FinanceFilters
                path="/finance"
                period={period}
                storeId={storeId}
                stores={stores}
            />

            <section
                aria-label={t("finance.primaryIndicators")}
                className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
            >
                <MetricCard
                    label={t("finance.netCollected")}
                    value={formatMoney(dashboard.primary.net_collections)}
                    helper={t("finance.netCollectedHelp")}
                    tone="positive"
                    href={`/finance/ca-encaisse?${new URLSearchParams(q() as Record<string, string>).toString()}`}
                />
                <MetricCard
                    label={t("finance.receivables")}
                    value={
                        can.receivables
                            ? formatMoney(dashboard.primary.receivables)
                            : "—"
                    }
                    helper={
                        can.receivables
                            ? t("finance.receivablesHelp")
                            : t("finance.unauthorized")
                    }
                    tone={
                        isMoneyPositive(dashboard.primary.receivables)
                            ? "warning"
                            : "neutral"
                    }
                    href={
                        can.receivables
                            ? `/finance/creances?${new URLSearchParams(q() as Record<string, string>).toString()}`
                            : undefined
                    }
                />
                <MetricCard
                    label={t("finance.treasuryBalance")}
                    value={
                        dashboard.primary.treasury_balance === null
                            ? t("common.notConfigured")
                            : formatMoney(dashboard.primary.treasury_balance)
                    }
                    helper={
                        dashboard.primary.treasury_balance === null
                            ? t("finance.unconfiguredTreasury")
                            : t("finance.organizationAccounts")
                    }
                    unconfigured={dashboard.primary.treasury_balance === null}
                />
                <MetricCard
                    label={t("finance.monthEndForecast")}
                    value={
                        dashboard.primary.treasury_projected === null
                            ? t("common.unavailable")
                            : formatMoney(dashboard.primary.treasury_projected)
                    }
                    helper={
                        dashboard.primary.treasury_projected === null
                            ? t("finance.forecastUnavailable")
                            : t("finance.forecastFormula")
                    }
                    tone={
                        isMoneyNegative(dashboard.primary.treasury_projected)
                            ? "negative"
                            : "forecast"
                    }
                    unconfigured={dashboard.primary.treasury_projected === null}
                />
            </section>

            <section
                aria-label={t("finance.secondaryIndicators")}
                className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7"
            >
                <MetricCard
                    level="secondary"
                    label={t("finance.netSales")}
                    value={formatMoney(dashboard.secondary.net_sales)}
                />
                <MetricCard
                    level="secondary"
                    label={t("finance.netBilling")}
                    value={formatMoney(dashboard.secondary.net_billing)}
                />
                <MetricCard
                    level="secondary"
                    label={t("finance.refunds")}
                    value={formatMoney(dashboard.secondary.refunds)}
                    tone={
                        isMoneyPositive(dashboard.secondary.refunds)
                            ? "negative"
                            : "neutral"
                    }
                />
                <MetricCard
                    level="secondary"
                    label={t("finance.remainingObligations")}
                    value={formatMoney(
                        dashboard.secondary.remaining_obligations,
                    )}
                    tone={
                        isMoneyPositive(dashboard.secondary.remaining_obligations)
                            ? "negative"
                            : "neutral"
                    }
                />
                <MetricCard
                    level="secondary"
                    label={t("finance.expectedCollections")}
                    value={formatMoney(
                        dashboard.secondary.expected_collections,
                    )}
                    tone={
                        isMoneyPositive(dashboard.secondary.expected_collections)
                            ? "positive"
                            : "neutral"
                    }
                />
                <MetricCard
                    level="secondary"
                    label={t("finance.overdue")}
                    value={formatMoney(dashboard.secondary.overdue)}
                    tone={
                        isMoneyPositive(dashboard.secondary.overdue)
                            ? "negative"
                            : "neutral"
                    }
                />
                <MetricCard
                    level="secondary"
                    label={t("finance.cashShortage")}
                    value={
                        dashboard.secondary.shortage === null
                            ? "—"
                            : formatMoney(dashboard.secondary.shortage)
                    }
                    tone={
                        isMoneyPositive(dashboard.secondary.shortage)
                            ? "negative"
                            : "neutral"
                    }
                />
            </section>

            <div className="mt-6">
                <SalesCollectionsChart
                    series={dashboard.charts.sales_vs_collections}
                />
            </div>

            <div className="mt-5 grid gap-5 xl:grid-cols-[minmax(0,1.5fr)_minmax(320px,1fr)]">
                <CashFlowChart series={dashboard.charts.cash_flow} />
                <div className="grid min-w-0 content-start gap-5">
                    {receivableSeries.map((series) => (
                        <RankedMoneyChart
                            key={series.currency}
                            currency={series.currency}
                            title={seriesTitle(t("finance.receivables"), series.currency, receivableSeries.length > 1)}
                            description={`${dashboard.charts.receivables.counts.unpaid} ${t("finance.unpaid")} · ${dashboard.charts.receivables.counts.partially_paid} ${t("finance.partiallyPaid")}`}
                            points={series.points}
                            emptyLabel={t("finance.noReceivables")}
                        />
                    ))}
                </div>
            </div>

            <div className="mt-5 grid gap-5 xl:grid-cols-[minmax(0,1.4fr)_minmax(320px,1fr)]">
                <div className="grid min-w-0 content-start gap-5">
                    {obligationSeries.map((series) => (
                        <RankedMoneyChart
                            key={series.currency}
                            currency={series.currency}
                            title={seriesTitle(t("finance.obligationsToPay"), series.currency, obligationSeries.length > 1)}
                            description={t("finance.remainingByCategory")}
                            points={series.points}
                            emptyLabel={t("finance.noObligations")}
                        />
                    ))}
                </div>
                <section className="surface-card p-5">
                    <h2 className="font-semibold text-ink">
                        {t("finance.treasuryForecast")}
                    </h2>
                    <p className="mt-1 text-[13px] text-ink-muted">
                        {t("finance.knownDueDatesOnly")}
                    </p>
                    <dl className="mt-5 space-y-3 text-sm">
                        <ForecastRow
                            label={t("finance.currentBalance")}
                            value={dashboard.primary.treasury_balance}
                            unavailable={t("common.notConfigured")}
                        />
                        <ForecastRow
                            label={t("finance.expectedCollections")}
                            value={dashboard.treasury.expected}
                            tone="positive"
                        />
                        <ForecastRow
                            label={t("finance.remainingOutflows")}
                            value={dashboard.treasury.remaining_outflows}
                            tone="negative"
                        />
                        <ForecastRow
                            label={t("finance.overdue")}
                            value={dashboard.treasury.overdue}
                            tone="negative"
                        />
                        <div className="border-t border-line-strong pt-3">
                            <ForecastRow
                                label={t("finance.projectedPosition")}
                                value={dashboard.treasury.projected}
                                unavailable={t("finance.forecastUnavailable")}
                                tone={
                                    isMoneyNegative(dashboard.treasury.projected)
                                        ? "negative"
                                        : "forecast"
                                }
                                strong
                            />
                        </div>
                    </dl>
                </section>
            </div>

            <section className="surface-card mt-8 p-5">
                <h2 className="mb-4 font-semibold text-ink">
                    {t("finance.customerPositionReconciliation")}
                </h2>
                {/* Label/amount pairs: flex keeps every amount on the reading end edge in both directions. */}
                <dl className="w-full max-w-xl space-y-2.5 text-sm">
                        <ReconciliationRow
                            label={t("finance.reconciliation.opening")}
                            value={situation.position_nette_debut}
                        />
                        <ReconciliationRow
                            label={t("finance.reconciliation.netBilling")}
                            value={situation.facturation}
                        />
                        <ReconciliationRow
                            label={t("finance.reconciliation.netCollections")}
                            value={situation.net_encaisse}
                        />
                        <div className="flex items-center justify-between gap-4 border-t border-line-strong pt-2.5 font-semibold text-ink">
                            <dt>{t("finance.reconciliation.closing")}</dt>
                            <dd className="metric-value" dir="ltr">
                                {formatMoney(situation.position_nette_fin)}
                            </dd>
                        </div>
                        <ReconciliationRow
                            label={t("finance.reconciliation.receivables")}
                            value={situation.creances_fin}
                        />
                        <ReconciliationRow
                            label={t("finance.reconciliation.refunds")}
                            value={situation.obligations_remboursement}
                        />
                </dl>
                {hasVariance && (
                    <p className="mt-3 rounded-field bg-raised px-3 py-2 text-[13px] text-ink-muted">
                        {t("finance.reconciliation.variancePrefix")}{" "}
                        {formatMoney(situation.customer_position.variance)} —{" "}
                        {t("finance.reconciliation.varianceHelp").replace(
                            "{amount}",
                            formatMoney(
                                situation.reconciliation.unapplied_payments,
                            ),
                        )}
                    </p>
                )}
            </section>
        </ApplicationShell>
    );
}

function ForecastRow({
    label,
    value,
    unavailable = "—",
    tone = "neutral",
    strong = false,
}: {
    label: string;
    value: MoneyValue;
    unavailable?: string;
    tone?: "neutral" | "positive" | "negative" | "forecast";
    strong?: boolean;
}) {
    const valueTone =
        tone === "positive"
            ? "finance-inflow"
            : tone === "negative"
              ? "finance-outflow"
              : tone === "forecast"
                ? "finance-forecast"
                : "text-ink";
    return (
        <div
            className={`flex items-center justify-between gap-4 ${strong ? "font-semibold" : ""}`}
        >
            <dt className="text-ink-muted">{label}</dt>
            <dd className={`metric-value ${valueTone}`} dir="ltr">
                {value === null ? unavailable : formatMoney(value)}
            </dd>
        </div>
    );
}

function ReconciliationRow({
    label,
    value,
}: {
    label: string;
    value: MoneyValue;
}): ReactNode {
    return (
        <div className="flex items-center justify-between gap-4">
            <dt className="text-ink-muted">{label}</dt>
            <dd className="metric-value text-ink" dir="ltr">
                {formatMoney(value)}
            </dd>
        </div>
    );
}
