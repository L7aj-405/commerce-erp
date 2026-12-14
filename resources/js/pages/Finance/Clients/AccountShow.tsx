import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import { AdvanceAllocator, OpeningBalanceForm, SettlementForm, TermsForm } from '@/components/finance/CustomerAccountForms';
import type { CommercialConditions } from '@/components/finance/CustomerAccountForms';
import type { FinAccount, OpenOrder } from '@/components/finance/CustomerAccountForms';
import { InstallmentsTable, PromisesPanel, ScheduleEditor } from '@/components/finance/CustomerCollectionPlan';
import type { PlanInstallment, Promise_ } from '@/components/finance/CustomerCollectionPlan';
import { SectionTabs, UNAVAILABLE, useQueryParams, useSection } from '@/components/finance/FinanceClientsKit';
import { SegmentedBar, SubTabs } from '@/components/finance/FinanceUi';
import { Alert } from '@/components/ui/Alert';
import { BreakdownRow, Disclosure, partsEqualWhole, ProgressBar, SectionHeading, StackedBar, StatusPill, validShare } from '@/components/ui/FinanceVisuals';
import InfoTip from '@/components/ui/InfoTip';
import { BanknoteIcon, FileTextIcon, ShieldCheckIcon, TriangleAlertIcon, WalletIcon } from '@/components/ui/icons';
import { Button, ButtonLink, DownloadLink } from '@/components/ui/Button';
import { Sheet } from '@/components/ui/Sheet';
import DocBadge from '@/components/ui/DocBadge';
import { MetricCard } from '@/components/ui/MetricCard';
import PageHeader from '@/components/ui/PageHeader';
import StatusBadge from '@/components/ui/StatusBadge';
import { TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate, formatMoney } from '@/utils/format';
import { invoiceStatusLabel, label, paymentEntryStatusLabel, paymentMethodLabel } from '@/utils/labels';
import { Head, Link, router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';

type Position = {
    currency_code: string | null; mixed_currency: boolean;
    invoiced_gross: string | null; credited: string | null; net_invoiced: string | null; paid: string | null;
    receivable: string | null; total_to_collect?: string | null; net_sales?: string | null; net_collected?: string | null; overdue: string | null; overdue_invoices: string | null; overdue_unbilled: string | null; unbilled: string | null; refund_obligation: string | null;
    opening_balance: string | null; advances_available: string | null; pending_instruments: string | null;
    credit_enabled: boolean; credit_limit: string | null; credit_exposure: string | null; available_credit: string | null; payment_term_days: number | null;
    financial_status: string;
    bands: Record<string, string | null> | null; unbilled_bands: Record<string, string | null> | null;
    by_currency: Record<string, { receivable: string; unbilled: string; overdue: string; opening_balance: string; total_to_collect: string; refund_obligation: string; advances_available: string; pending_instruments: string }> | null;
};
type InvoiceRow = { id: number; invoice_number: string; version: number; invoice_date: string; due_date: string | null; status: string; subtotal_excl_tax: string; tax_total: string; total_incl_tax: string };
type PaymentRow = { id: number; payment_number: string; payment_date: string; method: string; status: string; amount: string; customer_id: number | null; allocated: string; advance_left: string };
type StatementRow = { date: string; type: string; reference: string; description: string; debit: string; credit: string; balance: string; doc_type: string | null; doc_id: number | null };
type Statement = {
    currency_code: string | null; opening: string; closing: string; total_debit: string; total_credit: string; rows: StatementRow[]; mixed_currency: boolean;
    page: number; pages: number; total_rows: number; per_page: number;
    breakdown: { commercial_balance: string; invoiced_receivable: string; unbilled: string; advances_available: string; refund_obligation: string; credit_notes_without_received_return: number } | null;
} | null;
type Props = {
    customer: { id: number; display_name: string; company_name: string | null; email: string | null; phone: string | null; status: string; type: string };
    position: Position;
    can: { commercialProfile: boolean; openingBalance: boolean; terms: boolean; settlements: boolean; creditOverride: boolean; export: boolean; schedules?: boolean; consolidatedInvoice?: boolean };
    forecast?: { by_currency: Record<string, Record<string, string>>; installments: PlanInstallment[]; instruments: { id: number; type: string; number: string; amount: string; currency_code: string; expected_date: string | null; maturity_date: string | null; state: string }[] };
    promises?: Promise_[];
    invoices?: InvoiceRow[]; invoicesCount?: number;
    openingTargets?: { id: number; reference: string; currency_code: string; outstanding: string }[];
    payments?: PaymentRow[]; paymentsCount?: number; openOrders?: OpenOrder[]; accounts?: FinAccount[];
    statement?: Statement; period?: { from: string; to: string };
    terms?: Record<string, string | number | boolean | null> | null;
    invoicingPolicy?: { effective: string; default: string };
    commercialConditions?: CommercialConditions;
    openings?: { id: number; effective_date: string; amount: string; currency_code: string; reference: string; reason: string; status: string }[];
    exceptions?: { id: number; authorized_amount: string; reason: string; consumed_at: string | null; expires_on: string | null }[];
    enforcement?: string;
};

const SECTIONS = ['summary', 'invoices', 'payments', 'schedule', 'statement', 'terms'] as const;
type Section = (typeof SECTIONS)[number];
const SECTION_LABEL: Record<Section, TranslationKey> = {
    summary: 'fc.acct.tab.summary', invoices: 'fc.acct.tab.invoices', payments: 'fc.acct.tab.payments',
    schedule: 'fc.acct.tab.schedule', statement: 'fc.acct.tab.statement', terms: 'fc.acct.tab.terms',
};
/** UX-R06: three tabs over the same six sections (so every legacy `?section=` link and its data loading keep working). */
const TAB_OF: Record<Section, 'situation' | 'movements' | 'followup'> = { summary: 'situation', statement: 'movements', invoices: 'movements', payments: 'movements', schedule: 'followup', terms: 'followup' };
const TAB_ENTRY: Record<'situation' | 'movements' | 'followup', Section> = { situation: 'summary', movements: 'statement', followup: 'schedule' };
const SUBSECTIONS: Record<'movements' | 'followup', Section[]> = { movements: ['statement', 'invoices', 'payments'], followup: ['schedule', 'terms'] };
const STATUS_TONE: Record<string, 'positive' | 'neutral' | 'warning' | 'danger'> = { normal: 'positive', watch: 'warning', overdue: 'warning', over_limit: 'danger', blocked: 'danger' };

/** FC-02 — customer account: six tabs, all figures from the shared viewer-scoped position service. */
export default function FinanceClientsAccountShow(props: Props) {
    const { t } = useI18n();
    const { customer, position, can } = props;
    const section = useSection(SECTIONS, 'summary');
    const shows = useFinanceFeature();
    // A direct link to the schedule of a level that hides both tools still shows the page it asked for.
    const anyPlan = shows('fin.collection.schedules') || shows('fin.collection.promises');
    const cur = position.currency_code ?? 'MAD';
    const money = (value: string | null | undefined) => (value === null || value === undefined ? UNAVAILABLE : formatMoney(value, cur));
    const flash = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const query = useQueryParams();
    const tabPath = `/finance/clients/comptes/${customer.id}`;
    // Tab links keep the return context and dates the member arrived with; only the section changes and the page resets.
    const withSection = (key: Section) => {
        const next = new URLSearchParams(query);
        next.set('section', key);
        next.delete('page');
        return next.toString();
    };

    // Contextual links carry the customer's id; on a phone they fold into one disclosure instead of taking three rows of the screen.
    const links = (
        <>
            {can.commercialProfile && <ButtonLink href={`/sales/customers/${customer.id}`} variant="outline" size="sm">{t('fc.acct.commercialProfile')}</ButtonLink>}
            {can.consolidatedInvoice && <ButtonLink href={`/customers/${customer.id}/consolidated-invoice`} variant="outline" size="sm">{t('cp4.consolidate')}</ButtonLink>}
            <ButtonLink href={`/finance/clients/avances?customer_id=${customer.id}`} variant="outline" size="sm">{t('p3.acct.advances')}</ButtonLink>
            <ButtonLink href="/finance/clients/credit" variant="outline" size="sm">{t('p3.acct.risk')}</ButtonLink>
        </>
    );

    return (
        <ApplicationShell wide>
            <Head title={`${customer.display_name} — ${t('fc.accounts.title')}`} />
            <PageHeader
                title={customer.display_name}
                description={[customer.company_name && customer.company_name !== customer.display_name ? customer.company_name : null, customer.phone ?? customer.email].filter(Boolean).join(' · ')}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <DocBadge tone={STATUS_TONE[position.financial_status] ?? 'neutral'}>{t(`fc2.status.${position.financial_status}` as TranslationKey)}</DocBadge>
                        <div className="hidden items-center gap-2 sm:flex">{links}</div>
                    </div>
                }
            />
            {position.mixed_currency && <div className="mb-4"><Alert tone="warning">{t('fc2.mixedCurrency')}</Alert></div>}
            {flash.reason && <div className="mb-4"><Alert tone="danger">{flash.reason}</Alert></div>}
            <div className="mb-3 sm:hidden"><Disclosure summary={t('fin.acct.links')}><div className="mt-2 flex flex-wrap gap-2">{links}</div></Disclosure></div>
            <SectionTabs
                fit
                sections={(['situation', 'movements', 'followup'] as const).map((key) => ({ key, label: t(`fin.acct.tab.${key}` as TranslationKey), href: `${tabPath}?${withSection(TAB_ENTRY[key])}` }))}
                active={TAB_OF[section]}
                label={t('fin.acct.tabs')}
            />
            {TAB_OF[section] !== 'situation' && (
                <SubTabs label={t('fin.acct.tabs')} active={section} items={SUBSECTIONS[TAB_OF[section] as 'movements' | 'followup'].filter((key) => key !== 'schedule' || section === 'schedule' || shows('fin.collection.schedules') || shows('fin.collection.promises')).map((key) => ({ key, label: t(SECTION_LABEL[key]), href: `${tabPath}?${withSection(key)}` }))} />
            )}

            {section === 'summary' && (position.mixed_currency && position.by_currency ? <MixedSummary byCurrency={position.by_currency} /> : <Summary position={position} money={money} />)}
            {section === 'invoices' && <Invoices rows={props.invoices ?? []} count={props.invoicesCount ?? 0} currency={cur} />}
            {section === 'payments' && <Payments {...props} currency={cur} />}
            {section === 'schedule' && <Schedule customerId={customer.id} orders={props.openOrders ?? []} position={position} currency={cur} installments={props.forecast?.installments ?? []} promises={props.promises ?? []} canManage={Boolean(can.schedules)} showSchedules={!anyPlan || shows('fin.collection.schedules')} showPromises={!anyPlan || shows('fin.collection.promises')} />}
            {section === 'statement' && <StatementTab customerId={customer.id} statement={props.statement ?? null} period={props.period} canExport={can.export} />}
            {section === 'terms' && (
                <div className="space-y-4">
                    {shows('fin.customers.terms') && (can.terms ? <TermsForm customerId={customer.id} terms={props.terms ?? null} invoicingPolicy={props.invoicingPolicy} conditions={props.commercialConditions} /> : <Alert tone="info">{t('fc2.readOnly')}</Alert>)}
                    <p className="text-[13px] text-ink-muted">{t('fc2.terms.enforcement')} : <strong>{props.enforcement ?? 'off'}</strong></p>
                    {can.openingBalance && <OpeningBalanceForm customerId={customer.id} currency={cur} />}
                    <Openings customerId={customer.id} rows={props.openings ?? []} canManage={can.openingBalance} />
                </div>
            )}
        </ApplicationShell>
    );
}

function Group({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
    return (
        <section aria-label={title} className="surface-card p-4">
            <SectionHeading icon={icon} title={title} />
            <dl className="divide-y divide-line">{children}</dl>
        </section>
    );
}

/** Several currencies: one independent block per currency (its own total, composition and outside-debt amounts); nothing is added across blocks. */
function MixedSummary({ byCurrency }: { byCurrency: NonNullable<Position['by_currency']> }) {
    const { t } = useI18n();
    return (
        <div className="space-y-5">
            {Object.entries(byCurrency).map(([currency, c]) => {
                const m = (v: string) => formatMoney(v, currency);
                return (
                    <section key={currency} aria-label={`${t('fin.acct.perCurrency')} ${currency}`} className="surface-card p-5">
                        <p className="text-[13px] text-ink-muted">{t('fin.acct.owed')} · {currency}</p>
                        <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-1">
                            <p className="text-3xl font-semibold tracking-tight text-ink tabular-nums" dir="ltr">{m(c.total_to_collect)}</p>
                            <p className="text-[13px] text-ink-muted">{t('fc2.col.overdue')} : <strong className={Number(c.overdue) > 0 ? 'text-danger' : 'text-ink'} dir="ltr">{m(c.overdue)}</strong></p>
                        </div>
                        <div className="mt-4">
                            <StackedBar
                                label={`${t('fc.vis.composition')} ${currency}`}
                                total={c.total_to_collect}
                                segments={([
                                    { key: 'receivable', label: t('fc2.col.receivable'), value: c.receivable, tone: 'warning', display: m(c.receivable) },
                                    { key: 'unbilled', label: t('fc2.col.unbilled'), value: c.unbilled, tone: 'info', display: m(c.unbilled) },
                                    { key: 'opening', label: t('fc2.summary.opening'), value: Number(c.opening_balance) > 0 ? c.opening_balance : '0.0000', tone: 'neutral', display: m(c.opening_balance) },
                                ] as const).filter((segment) => Number(segment.value) !== 0)}
                            />
                        </div>
                        {/* Only what exists in this currency: columns of zero rows bury the real figures. */}
                        {[c.advances_available, c.refund_obligation, c.pending_instruments].some((v) => Number(v) !== 0) && (
                            <dl className="mt-4 divide-y divide-line border-t border-line">
                                {Number(c.advances_available) !== 0 && <BreakdownRow label={t('fc2.col.advances')} value={m(c.advances_available)} />}
                                {Number(c.refund_obligation) !== 0 && <BreakdownRow label={t('fc2.col.refundObligation')} value={m(c.refund_obligation)} tone={Number(c.refund_obligation) > 0 ? 'warning' : undefined} />}
                                {Number(c.pending_instruments) !== 0 && <BreakdownRow label={t('fc2.col.instruments')} value={m(c.pending_instruments)} />}
                            </dl>
                        )}
                    </section>
                );
            })}
            {Object.values(byCurrency).some((c) => [c.advances_available, c.refund_obligation, c.pending_instruments].some((v) => Number(v) !== 0)) && (
                <p className="text-[13px] text-ink-muted">{t('fin.acct.outside.help')}</p>
            )}
        </div>
    );
}

function Summary({ position, money }: { position: Position; money: (v: string | null | undefined) => string }) {
    const shows = useFinanceFeature();
    const { t } = useI18n();
    const positive = (v: string | null | undefined) => v != null && Number(v) > 0;
    const credit = position.credit_enabled && position.credit_limit != null && Number(position.credit_limit) > 0 && position.credit_exposure != null;
    const creditExceeded = credit && Number(position.credit_exposure) > Number(position.credit_limit);
    const tip = (key: TranslationKey) => <InfoTip label={t(key)}>{t(key)}</InfoTip>;
    const collectionShare = validShare(position.net_collected, position.net_sales);
    const coverageShare = validShare(position.net_invoiced, position.net_sales);
    const collectionNote =
        position.net_sales == null || position.net_collected == null ? t('fc.vis.notComputable')
        : Number(position.net_sales) <= 0 ? t('fc.vis.noSales')
        : collectionShare === null ? t('fc.vis.overCollected') : null;

    const warnings = [
        positive(position.overdue) && { key: 'overdue', tone: 'danger' as const, label: t('fc.vis.alertOverdue'), amount: money(position.overdue) },
        creditExceeded && { key: 'credit', tone: 'danger' as const, label: t('fc.vis.alertCredit') },
        positive(position.refund_obligation) && { key: 'refund', tone: 'warning' as const, label: t('fc.vis.alertRefund'), amount: money(position.refund_obligation) },
        positive(position.pending_instruments) && { key: 'instruments', tone: 'info' as const, label: t('fc.vis.alertInstruments'), amount: money(position.pending_instruments) },
    ].filter(Boolean) as { key: string; tone: 'danger' | 'warning' | 'info'; label: string; amount?: string }[];

    return (
        <div className="space-y-5">
            {/* 1. One answer first: what is still to collect, how it breaks down, and the warnings that matter. */}
            <section aria-label={t('fc.vis.overview')} className="surface-card p-5">
                <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
                    <div>
                        <p className="text-[13px] text-ink-muted">{t('fin.acct.owed')}</p>
                        <p className="text-3xl font-semibold tracking-tight text-ink tabular-nums" dir="ltr">{money(position.total_to_collect)}</p>
                    </div>
                    <p className="text-[13px] text-ink-muted">{t('fc2.col.overdue')} : <strong className={positive(position.overdue) ? 'text-danger' : 'text-ink'} dir="ltr">{money(position.overdue)}</strong></p>
                </div>
                <div className="mt-4">
                    <StackedBar
                        label={t('fc.vis.composition')}
                        total={position.total_to_collect}
                        segments={[
                            { key: 'receivable', label: t('fc2.col.receivable'), value: position.receivable, tone: 'warning' as const, display: money(position.receivable) },
                            { key: 'unbilled', label: t('fc2.col.unbilled'), value: position.unbilled, tone: 'info' as const, display: money(position.unbilled) },
                            { key: 'opening', label: t('fc2.summary.opening'), value: position.opening_balance, tone: 'neutral' as const, display: money(position.opening_balance) },
                        ].filter((part) => part.value === null || Number(part.value) !== 0)}
                    />
                    {!partsEqualWhole([position.receivable, position.unbilled, position.opening_balance], position.total_to_collect) && position.total_to_collect != null && (
                        <p className="mt-2 text-[12px] text-ink-muted">{t('fc.vis.compositionPartial')}</p>
                    )}
                </div>
                {warnings.length > 0 && (
                    <ul className="mt-4 flex flex-wrap gap-2" aria-label={t('fc.vis.alertOverdue')} data-testid="finance-warnings">
                        {warnings.map((w) => (
                            <li key={w.key}><StatusPill tone={w.tone} icon={<TriangleAlertIcon size={13} />}>{w.label}{w.amount && <> · <bdi dir="ltr">{w.amount}</bdi></>}</StatusPill></li>
                        ))}
                    </ul>
                )}
            </section>

            {/* 2. Collection and invoicing progress, separately; each drawn only when its relationship is valid. */}
            <section className="grid gap-4 md:grid-cols-2" data-testid="finance-visuals">
                <div className="surface-card p-4">
                    <SectionHeading icon={<WalletIcon size={15} />} title={t('fc.vis.collection')} />
                    {collectionShare !== null ? (
                        <ProgressBar value={position.net_collected} max={position.net_sales} label={t('fc.vis.collectionOf')} caption={`${money(position.net_collected)} / ${money(position.net_sales)}`} tone="positive" />
                    ) : <p className="text-[13px] text-ink-muted">{collectionNote}</p>}
                </div>
                <div className="surface-card p-4">
                    <SectionHeading icon={<FileTextIcon size={15} />} title={t('fc.vis.coverage')} />
                    {coverageShare !== null ? (
                        <ProgressBar value={position.net_invoiced} max={position.net_sales} label={t('fc.vis.coverageOf')} caption={`${money(position.net_invoiced)} / ${money(position.net_sales)}`} tone="info" />
                    ) : <p className="text-[13px] text-ink-muted">{position.net_sales != null && position.net_invoiced != null && Number(position.net_sales) <= 0 ? t('fc.vis.noSales') : t('fc.vis.notComputable')}</p>}
                </div>
            </section>
            {shows('fin.risk.credit') && (credit ? (
                <div className="surface-card p-4">
                    <SectionHeading icon={<ShieldCheckIcon size={15} />} title={t('fc.vis.creditUse')} />
                    <ProgressBar value={creditExceeded ? position.credit_limit : position.credit_exposure} max={position.credit_limit} label={t('fc.vis.creditUseOf')} tone={creditExceeded || Number(position.credit_exposure) / Number(position.credit_limit) >= 0.9 ? 'danger' : 'info'} caption={`${money(position.credit_exposure)} / ${money(position.credit_limit)}`} />
                    {creditExceeded && <p role="alert" className="mt-1 text-[13px] font-medium text-danger">{t('fc.vis.creditExceeded')}</p>}
                </div>
            ) : (
                <p className="flex items-center gap-2 px-1 text-[13px] text-ink-muted"><ShieldCheckIcon size={15} aria-hidden="true" />{position.credit_enabled ? t('fc.vis.creditNone') : t('fin.acct.creditOff')}</p>
            ))}

            {/* 3. Money that sits OUTSIDE the debt: never deducted from it. Only the amounts that exist. */}
            {[position.advances_available, position.refund_obligation, position.pending_instruments].every((v) => v !== null && v !== undefined && Number(v) === 0) ? (
                <p className="flex items-center gap-2 px-1 text-[13px] text-ink-muted"><BanknoteIcon size={15} aria-hidden="true" />{t('fin.acct.outside.none')}</p>
            ) : (
                <section className="surface-card p-4">
                    <SectionHeading icon={<BanknoteIcon size={15} />} title={t('fin.acct.outside')} />
                    <p className="-mt-1 mb-2 text-[13px] text-ink-muted">{t('fin.acct.outside.help')}</p>
                    <dl className="divide-y divide-line">
                        {(position.advances_available === null || Number(position.advances_available) !== 0) && <BreakdownRow label={t('fc2.col.advances')} value={money(position.advances_available)} hint={tip('fc2.help.advances')} />}
                        {(position.refund_obligation === null || Number(position.refund_obligation) !== 0) && <BreakdownRow label={t('fc2.col.refundObligation')} value={money(position.refund_obligation)} tone={positive(position.refund_obligation) ? 'warning' : undefined} />}
                        {(position.pending_instruments === null || Number(position.pending_instruments) !== 0) && <BreakdownRow label={t('fc2.col.instruments')} value={money(position.pending_instruments)} hint={tip('fc2.help.instruments')} />}
                    </dl>
                </section>
            )}

            {/* 4. Every other existing indicator stays reachable, one click away. */}
            <Disclosure summary={t('fin.acct.more')}>
                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <Group icon={<FileTextIcon size={15} />} title={t('fc.vis.groupInvoicing')}>
                        <BreakdownRow label={t('fc2.summary.netSales')} value={money(position.net_sales)} hint={tip('fc2.help.netSales')} />
                        <BreakdownRow label={t('fc2.col.netInvoiced')} value={money(position.net_invoiced)} hint={tip('fc2.help.netInvoiced')} />
                        <BreakdownRow label={t('fc2.col.unbilled')} value={money(position.unbilled)} hint={tip('fc2.help.unbilled')} />
                        <BreakdownRow label={t('fc.vis.grossInvoiced')} value={money(position.invoiced_gross)} />
                        <BreakdownRow label={t('fc.vis.credited')} value={money(position.credited)} />
                    </Group>
                    <Group icon={<WalletIcon size={15} />} title={t('fc.vis.groupCollection')}>
                        <BreakdownRow label={t('fc2.summary.netCollected')} value={money(position.net_collected)} hint={tip('fc2.help.netCollected')} />
                        <BreakdownRow label={t('fc.acct.m.paid')} value={money(position.paid)} hint={tip('fc2.help.paid')} />
                        <BreakdownRow label={t('fc2.col.receivable')} value={money(position.receivable)} hint={tip('fc.acct.m.outstanding.help')} />
                        <BreakdownRow label={t('fc.vis.overdueInvoices')} value={money(position.overdue_invoices)} />
                        <BreakdownRow label={t('fc.vis.overdueUnbilled')} value={money(position.overdue_unbilled)} />
                        <BreakdownRow label={t('fc.vis.groupOpening')} value={money(position.opening_balance)} />
                    </Group>
                    <Group icon={<ShieldCheckIcon size={15} />} title={t('fc.vis.groupCredit')}>
                        <BreakdownRow label={t('fc2.summary.exposure')} value={money(position.credit_exposure)} hint={tip('fc2.help.exposure')} tone={creditExceeded ? 'danger' : undefined} />
                        <BreakdownRow label={t('fc2.summary.limit')} value={position.credit_enabled ? money(position.credit_limit) : UNAVAILABLE} />
                        <BreakdownRow label={t('fc2.col.available')} value={money(position.available_credit)} strong />
                    </Group>
                </div>
            </Disclosure>
            <p className="text-[13px] text-ink-muted">{t('fc.acct.scopeNote')}</p>
        </div>
    );
}

/** Unbilled balance by age as ONE bar; only the bands that hold money are listed. */
function UnbilledAging({ bands, currency }: { bands: Record<string, string | null>; currency: string }) {
    const { t } = useI18n();
    const held = Object.entries(bands).filter(([, value]) => value !== null && Number(value) > 0);
    if (held.length === 0) return null;
    return (
        <section className="surface-card mt-4 p-4" aria-label={t('fin.acct.agingTitle')}>
            <h3 className="mb-3 text-sm font-semibold text-ink">{t('fin.acct.agingTitle')}</h3>
            <SegmentedBar
                currency={currency}
                label={t('fin.acct.agingTitle')}
                segments={held.map(([band, value]) => ({ key: band, label: t(`fc2.band.${band}` as TranslationKey), value, tone: band === 'not_due' ? 'info' : band === 'undated' ? 'muted' : 'danger' }))}
            />
        </section>
    );
}

function Invoices({ rows, count, currency }: { rows: InvoiceRow[]; count: number; currency: string }) {
    const returnTo = usePage().url;
    const { t } = useI18n();
    return (
        <TableShell label={t('fc.acct.tab.invoices')} state={rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc.acct.noInvoices')}>
            <table className="erp-table min-w-[820px]">
                <thead><tr>
                    <th className="px-4 py-2.5">{t('finance.billing.invoiceNumber')}</th><th className="px-4 py-2.5">{t('common.date')}</th><th className="px-4 py-2.5">{t('fc2.due')}</th>
                    <th className="px-4 py-2.5">{t('common.status')}</th><th className="num px-4 py-2.5">{t('fc2.ht')}</th><th className="num px-4 py-2.5">{t('fc2.tva')}</th><th className="num px-4 py-2.5">{t('fc.acct.ttc')}</th>
                </tr></thead>
                <tbody>
                    {rows.map((i) => (
                        <tr key={i.id}>
                            <td className="px-4 py-2.5 font-medium">
                                <Link href={`/documents/open/invoice/${i.id}`} method="post" data={{ fc_return: returnTo }} as="button" className="text-start hover:underline">{i.invoice_number}{i.version > 1 && <span className="ms-1 text-ink-faint">v{i.version}</span>}</Link>
                            </td>
                            <td className="px-4 py-2.5 text-ink-muted">{formatBusinessDate(i.invoice_date)}</td>
                            <td className="px-4 py-2.5 text-ink-muted">{formatBusinessDate(i.due_date, UNAVAILABLE)}</td>
                            <td className="px-4 py-2.5"><StatusBadge status={i.status}>{label(invoiceStatusLabel, i.status)}</StatusBadge></td>
                            <td className="num px-4 py-2.5" dir="ltr">{formatMoney(i.subtotal_excl_tax, currency)}</td>
                            <td className="num px-4 py-2.5" dir="ltr">{formatMoney(i.tax_total, currency)}</td>
                            <td className="num px-4 py-2.5" dir="ltr">{formatMoney(i.total_incl_tax, currency)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
            {count > rows.length && <p className="px-4 py-3 text-[13px] text-ink-muted">{t('fc.acct.recentOnly')}</p>}
        </TableShell>
    );
}

function Payments(props: Props & { currency: string }) {
    const returnTo = usePage().url;
    const { t } = useI18n();
    const { customer, can, currency } = props;
    const rows = props.payments ?? [];
    const orders = props.openOrders ?? [];
    // UX-20: arriving from « Nouveau règlement » (?new=1) opens the settlement form straight away: no second start action.
    const query = useQueryParams();
    const [drawer, setDrawer] = useState(() => query.get('new') === '1' && Boolean(can.settlements));
    // A server-side validation error keeps the drawer open (it is only closed on success), so the user can correct and resubmit.
    return (
        <>
            {can.settlements && (props.accounts?.length ?? 0) > 0 && (
                <>
                    <div className="mb-4 flex justify-end">
                        <Button type="button" onClick={() => setDrawer(true)}>{t('fc2.settle.new')}</Button>
                    </div>
                    <Sheet open={drawer} onClose={() => setDrawer(false)} title={t('fc2.settle.title')} widthClassName="max-w-3xl">
                        <SettlementForm customerId={customer.id} accounts={props.accounts ?? []} orders={orders} embedded onDone={() => setDrawer(false)} onCancel={() => setDrawer(false)} />
                    </Sheet>
                </>
            )}
            {can.settlements && (props.accounts?.length ?? 0) === 0 && <div className="mb-4"><Alert tone="info">{t('fc2.settle.noAccount')}</Alert></div>}
            <TableShell label={t('fc.acct.tab.payments')} state={rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc.acct.noPayments')}>
                <table className="erp-table min-w-[820px]">
                    <thead><tr>
                        <th className="px-4 py-2.5">{t('fc.acct.paymentNumber')}</th><th className="px-4 py-2.5">{t('common.date')}</th><th className="px-4 py-2.5">{t('fc.acct.method')}</th>
                        <th className="px-4 py-2.5">{t('common.status')}</th><th className="num px-4 py-2.5">{t('common.amount')}</th><th className="num px-4 py-2.5">{t('fc2.settle.allocated')}</th><th className="px-4 py-2.5">{t('fc2.advance')}</th>
                    </tr></thead>
                    <tbody>
                        {rows.map((p) => (
                            <tr key={p.id}>
                                <td className="px-4 py-2.5 font-medium"><Link href={`/documents/open/payment/${p.id}`} method="post" data={{ fc_return: returnTo }} as="button" className="text-start hover:underline">{p.payment_number}</Link></td>
                                <td className="px-4 py-2.5 text-ink-muted">{formatBusinessDate(p.payment_date)}</td>
                                <td className="px-4 py-2.5 text-ink-muted">{label(paymentMethodLabel, p.method)}</td>
                                <td className="px-4 py-2.5"><StatusBadge status={p.status}>{label(paymentEntryStatusLabel, p.status)}</StatusBadge></td>
                                <td className="num px-4 py-2.5" dir="ltr">{formatMoney(p.amount, currency)}</td>
                                <td className="num px-4 py-2.5" dir="ltr">{formatMoney(p.allocated, currency)}</td>
                                <td className="px-4 py-2.5">
                                    {p.customer_id && p.status === 'posted' && Number(p.advance_left) > 0 ? (
                                        can.settlements ? <AdvanceAllocator customerId={customer.id} paymentId={p.id} left={p.advance_left} orders={orders} currency={currency} openings={props.openingTargets ?? []} /> : formatMoney(p.advance_left, currency)
                                    ) : UNAVAILABLE}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {(props.paymentsCount ?? 0) > rows.length && <p className="px-4 py-3 text-[13px] text-ink-muted">{t('fc.acct.recentOnly')}</p>}
            </TableShell>
        </>
    );
}

function Schedule({ customerId, orders, position, currency, installments, promises, canManage, showSchedules, showPromises }: { customerId: number; orders: OpenOrder[]; position: Position; currency: string; installments: PlanInstallment[]; promises: Promise_[]; canManage: boolean; showSchedules: boolean; showPromises: boolean }) {
    const returnTo = usePage().url;
    const { t } = useI18n();
    return (
        <>
            <TableShell label={t('fc.acct.tab.schedule')} state={orders.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc2.schedule.empty')}>
                <table className="erp-table min-w-[560px]">
                    <thead><tr><th className="px-4 py-2.5">{t('fc2.settle.order')}</th><th className="px-4 py-2.5">{t('common.date')}</th><th className="px-4 py-2.5">{t('fc2.due')}</th><th className="num px-4 py-2.5">{t('fc2.settle.remaining')}</th><th /></tr></thead>
                    <tbody>
                        {orders.map((o) => (
                            <tr key={o.id}>
                                <td className="px-4 py-2.5 font-medium"><Link href={`/documents/open/sales_order/${o.id}`} method="post" data={{ fc_return: returnTo }} as="button" className="text-start hover:underline">{o.order_number}</Link></td>
                                <td className="px-4 py-2.5 text-ink-muted">{o.sale_date}</td>
                                <td className={`px-4 py-2.5 ${o.is_overdue ? 'text-danger' : 'text-ink-muted'}`}>{o.due_date ? formatBusinessDate(o.due_date) : t('fc2.undated')}{o.is_overdue && ` · ${t('fc2.col.overdue')}`}</td>
                                <td className="num px-4 py-2.5" dir="ltr">{formatMoney(o.remaining, currency)}</td>
                                <td className="px-4 py-2.5 text-end">{canManage && showSchedules && <ScheduleEditor customerId={customerId} order={o} currency={currency} />}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
            {showSchedules && <p className="mt-3 text-[13px] text-ink-muted">{t('fc2.schedule.note')}</p>}
            {installments.length > 0 ? (
                <div className="mt-5"><InstallmentsTable rows={installments} /></div>
            ) : (
                showSchedules && <p className="mt-3 text-[13px] text-ink-muted">{t('fin.acct.noInstallments')}</p>
            )}
            {position.bands && <UnbilledAging bands={position.unbilled_bands ?? position.bands} currency={currency} />}
            {showPromises && <PromisesPanel customerId={customerId} promises={promises} orders={orders} canManage={canManage} currency={currency} />}
        </>
    );
}

function StatementTab({ customerId, statement, period, canExport }: { customerId: number; statement: Statement; period?: { from: string; to: string }; canExport: boolean }) {
    const returnTo = usePage().url;
    const { t } = useI18n();
    const params = useQueryParams();
    const [from, setFrom] = useState(period?.from ?? '');
    const [to, setTo] = useState(period?.to ?? '');
    const go = () => router.get(`/finance/clients/comptes/${customerId}`, { section: 'statement', from, to }, { preserveState: true, preserveScroll: true });
    const q = new URLSearchParams({ from: period?.from ?? from, to: period?.to ?? to }).toString();
    const cur = statement?.currency_code ?? 'MAD';
    void params;
    return (
        <>
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <label className="text-sm">{t('accountMovements.filter.dateFrom')}<input type="date" className="control-input mt-1 block h-10 px-3" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
                <label className="text-sm">{t('accountMovements.filter.dateTo')}<input type="date" className="control-input mt-1 block h-10 px-3" value={to} onChange={(e) => setTo(e.target.value)} /></label>
                <Button onClick={go} variant="outline">{t('accountMovements.filter.apply')}</Button>
                {canExport && statement && !statement.mixed_currency && (
                    <>
                        <DownloadLink href={`/finance/clients/comptes/${customerId}/releve/pdf?${q}`} variant="secondary" size="sm">PDF</DownloadLink>
                        <DownloadLink href={`/finance/clients/comptes/${customerId}/releve/xlsx?${q}`} variant="secondary" size="sm">Excel</DownloadLink>
                    </>
                )}
            </div>
            {statement === null && <Alert tone="info">{t('fc2.statement.forbidden')}</Alert>}
            {statement?.mixed_currency && <Alert tone="warning">{t('fc2.mixedCurrency')}</Alert>}
            {statement && !statement.mixed_currency && (
                <TableShell label={t('fc.acct.tab.statement')} state="ready">
                    <table className="erp-table min-w-[820px]">
                        <thead><tr><th className="px-4 py-2.5">{t('common.date')}</th><th className="px-4 py-2.5">{t('fc2.col.type')}</th><th className="px-4 py-2.5">{t('fc2.col.reference')}</th><th className="px-4 py-2.5">{t('fc.acct.tab.statement')}</th>
                            <th className="num px-4 py-2.5">{t('fc2.debit')}</th><th className="num px-4 py-2.5">{t('fc2.credit')}</th><th className="num px-4 py-2.5">{t('fc2.balance')}</th></tr></thead>
                        <tbody>
                            <tr className="font-semibold"><td className="px-4 py-2.5" colSpan={6}>{t('fc2.statement.opening')}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(statement.opening, cur)}</td></tr>
                            {statement.rows.map((r, i) => (
                                <tr key={`${r.type}-${i}`}>
                                    <td className="px-4 py-2.5 text-ink-muted">{r.date}</td>
                                    <td className="px-4 py-2.5">{t(`fc2.stmt.${r.type}` as TranslationKey)}</td>
                                    <td className="px-4 py-2.5 font-medium">{r.doc_type && r.doc_id ? <Link href={`/documents/open/${r.doc_type}/${r.doc_id}`} method="post" data={{ fc_return: returnTo }} as="button" className="text-start hover:underline">{r.reference}</Link> : r.reference}</td>
                                    <td className="px-4 py-2.5 text-ink-muted">{r.description}</td>
                                    <td className="num px-4 py-2.5" dir="ltr">{Number(r.debit) === 0 ? '' : formatMoney(r.debit, cur)}</td>
                                    <td className="num px-4 py-2.5" dir="ltr">{Number(r.credit) === 0 ? '' : formatMoney(r.credit, cur)}</td>
                                    <td className="num px-4 py-2.5" dir="ltr">{formatMoney(r.balance, cur)}</td>
                                </tr>
                            ))}
                            <tr className="font-semibold"><td className="px-4 py-2.5" colSpan={4}>{t('fc2.statement.closing')}</td>
                                <td className="num px-4 py-2.5" dir="ltr">{formatMoney(statement.total_debit, cur)}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(statement.total_credit, cur)}</td><td className="num px-4 py-2.5" dir="ltr">{formatMoney(statement.closing, cur)}</td></tr>
                        </tbody>
                    </table>
                    {statement.pages > 1 && (
                        <div className="flex items-center justify-between gap-3 px-4 py-3 text-sm text-ink-muted">
                            <span>{statement.total_rows} {t('fc6.page.rows')} · {t('fc6.page.of')} {statement.page}/{statement.pages}</span>
                            <span className="flex gap-2">
                                <Button variant="outline" size="sm" disabled={statement.page <= 1} onClick={() => router.get(`/finance/clients/comptes/${customerId}`, { section: 'statement', from, to, page: statement.page - 1 }, { preserveState: true, preserveScroll: true })}>{t('fc6.page.prev')}</Button>
                                <Button variant="outline" size="sm" disabled={statement.page >= statement.pages} onClick={() => router.get(`/finance/clients/comptes/${customerId}`, { section: 'statement', from, to, page: statement.page + 1 }, { preserveState: true, preserveScroll: true })}>{t('fc6.page.next')}</Button>
                            </span>
                        </div>
                    )}
                </TableShell>
            )}
            {statement?.breakdown && !statement.mixed_currency && (
                <section aria-label={t('fc6.stmt.breakdown')} className="surface-card mt-4 p-4">
                    <h3 className="mb-2 text-sm font-semibold text-ink">{t('fc6.stmt.breakdown')}</h3>
                    <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                        {([['fc6.stmt.commercial', statement.breakdown.commercial_balance], ['fc6.stmt.invoiced', statement.breakdown.invoiced_receivable], ['fc6.stmt.unbilled', statement.breakdown.unbilled],
                            ['fc6.stmt.advances', statement.breakdown.advances_available], ['fc6.stmt.refund', statement.breakdown.refund_obligation]] as [TranslationKey, string][]).map(([label, value]) => (
                            <div key={label}><dt className="text-[13px] text-ink-muted">{t(label)}</dt><dd className="num font-semibold" dir="ltr">{formatMoney(value, cur)}</dd></div>
                        ))}
                    </dl>
                    {statement.breakdown.credit_notes_without_received_return > 0 && <div className="mt-3"><Alert tone="warning">{t('fc6.stmt.cnWarning')} ({statement.breakdown.credit_notes_without_received_return})</Alert></div>}
                </section>
            )}
            <p className="mt-3 text-[13px] text-ink-muted">{t('fc2.statement.note')}</p>
        </>
    );
}

function Openings({ customerId, rows, canManage }: { customerId: number; rows: NonNullable<Props['openings']>; canManage: boolean }) {
    const { t } = useI18n();
    const reverse = (id: number) => {
        const reason = window.prompt(t('fc2.opening.reversePrompt'));
        if (reason && reason.trim()) router.post(`/finance/clients/comptes/${customerId}/solde-ouverture/${id}/inverser`, { reason }, { preserveScroll: true });
    };
    return (
        <TableShell label={t('fc2.opening.title')} state={rows.length === 0 ? 'empty' : 'ready'} emptyTitle={t('fc2.opening.empty')}>
            <table className="erp-table min-w-[640px]">
                <thead><tr><th className="px-4 py-2.5">{t('common.date')}</th><th className="px-4 py-2.5">{t('fc2.col.reference')}</th><th className="px-4 py-2.5">{t('fc2.opening.reason')}</th><th className="num px-4 py-2.5">{t('common.amount')}</th><th className="px-4 py-2.5">{t('common.status')}</th><th /></tr></thead>
                <tbody>
                    {rows.map((o) => (
                        <tr key={o.id} className={o.status === 'reversed' ? 'opacity-60' : undefined}>
                            <td className="px-4 py-2.5">{formatBusinessDate(o.effective_date)}</td><td className="px-4 py-2.5 font-medium">{o.reference}</td><td className="px-4 py-2.5 text-ink-muted">{o.reason}</td>
                            <td className="num px-4 py-2.5" dir="ltr">{formatMoney(o.amount, o.currency_code)}</td>
                            <td className="px-4 py-2.5">{o.status === 'reversed' ? t('fc2.opening.reversed') : t('fc2.opening.posted')}</td>
                            <td className="px-4 py-2.5 text-end">{canManage && o.status === 'posted' && <Button size="sm" variant="outline" onClick={() => reverse(o.id)}>{t('fc2.opening.reverse')}</Button>}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </TableShell>
    );
}
