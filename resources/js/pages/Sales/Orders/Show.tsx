import { invoicePolicyRefusalText } from '@/utils/invoicePolicyRefusal';
import type { InvoicePolicyRefusal } from '@/utils/invoicePolicyRefusal';
import { accountsFor, choiceProblems, withMethod } from '@/components/payments/paymentChoice';
import CustomerIdentificationNotice from '@/components/customers/CustomerIdentificationNotice';
import type { CustomerAssignment } from '@/components/customers/assignment';
import DatePicker from '@/components/ui/DatePicker';
import { Dialog } from '@/components/ui/Dialog';
import ReturnAvailabilityNotice from '@/components/sales/ReturnAvailabilityNotice';
import { Alert } from '@/components/ui/Alert';
import { useToast } from '@/components/ui/toast';
import { returnPolicyKey, type ReturnState } from '@/utils/returns';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import DocBadge from '@/components/ui/DocBadge';
import { posJson } from '@/pages/Pos/api';
import InfoTip from '@/components/ui/InfoTip';
import SandboxPaymentBadge from '@/components/SandboxPaymentBadge';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Popover } from '@/components/pos/primitives';
import ActivityTimeline from '@/components/timeline/ActivityTimeline';
import { BreakdownRow, Disclosure, ProgressBar, SectionHeading, StatusPill } from '@/components/ui/FinanceVisuals';
import { ClockAlertIcon, FileTextIcon, HistoryIcon, ListIcon, PackageIcon, ReceiptIcon, TriangleAlertIcon, TruckIcon, UndoIcon, UserIcon, WalletIcon } from '@/components/ui/icons';
import SalesLayout from '@/layouts/SalesLayout';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import FulfillmentCard, { type FulfillmentPayload } from './FulfillmentCard';
import ProcurementReadinessCard, { type ProcurementPlan } from './ProcurementReadinessCard';
import { useBusinessToday } from '@/utils/businessDate';
import { formatDate, formatDateTime, formatMoney, formatQuantity } from '@/utils/format';
import {
    deliveryNoteStatusLabel,
    fulfillmentLabel,
    fulfillmentTone,
    invoiceStatusLabel,
    invoiceStatusTone,
    label,
    orderStatusLabel,
    orderStatusTone,
    paymentEntryStatusLabel,
    paymentMethodLabel,
    paymentStatusLabel,
    paymentStatusTone,
} from '@/utils/labels';
import DeliveryQuantities from '@/components/documents/DeliveryQuantities';
import type { DeliveryQuantityRow } from '@/components/documents/DeliveryQuantities';
import PartialInvoicePanel from '@/components/documents/PartialInvoicePanel';
import type { InvoiceQuantityRow } from '@/components/documents/PartialInvoicePanel';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import type { SharedPageProps } from '@/types/app';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { newOperationId } from '@/utils/uuid';
import { confirmFailureMessages } from '@/utils/confirmFailure';

type Allocation = { quantity: string; warehouse: { name: string; code: string }; inventory_reservation: { status: string } | null };
type OutOfStockArticleRef = { id: number; status: string } | null;
type Line = {
    id: number;
    line_type: string;
    product_variant_id: number | null;
    product_name: string;
    variant_name: string | null;
    sku: string | null;
    reference: string | null;
    unit_label: string | null;
    quantity: string;
    unit_price_excl_tax: string;
    discount_amount: string;
    tax_rate: string;
    tax_amount: string;
    total_incl_tax: string;
    purchase_price_snapshot?: string | null;
    cost_total_snapshot?: string | null;
    margin_amount_snapshot?: string | null;
    margin_rate_snapshot?: string | null;
    cost_status?: 'pending' | 'available' | 'missing' | 'unavailable' | null;
    allocations: Allocation[];
    /** Per warehouse, including units already shipped by partial hand-overs. */
    allocation_summary: { quantity: string; warehouse: { name: string; code: string } | null }[];
    out_of_stock_article: OutOfStockArticleRef;
    addendum: { id: number; sequence: number } | null;
    handed_over_quantity?: string | null;
};
type Customer = {
    id: number;
    type: string;
    display_name: string;
    company_name: string | null;
    email: string | null;
    phone: string | null;
    tax_identifier: string | null;
    billing_address: string | null;
} | null;
type Order = {
    id: number;
    sandbox_id?: number | null;
    order_number: string;
    source: string;
    customer_id?: number | null;
    customer_name: string | null;
    customer_company: string | null;
    customer_email: string | null;
    customer_phone: string | null;
    sale_date: string;
    currency_code: string;
    status: string;
    fulfillment_status: string;
    payment_status: string;
    subtotal_excl_tax: string;
    discount_total: string;
    tax_total: string;
    total_incl_tax: string;
    pos_shipping_fee: string;
    notes: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    cancelled_by: { name: string } | null;
    store: { name: string; code: string };
    customer: Customer;
    created_by: { name: string } | null;
    salesperson_id: number | null;
    salesperson_name_snapshot: string | null;
    salesperson: { id: number; name: string } | null;
    lines: Line[];
};
type Account = { id: number; name: string; code: string; type: string; currency_code: string; accepted_methods: string[] };
type Payment = {
    id: number;
    payment_number: string;
    method: string;
    status: string;
    amount: string;
    allocated_amount: string;
    payment_date: string;
    reference: string | null;
    financial_account: Account;
    received_by: { name: string };
};
type Refund = {
    id: number;
    refund_number: string;
    method: string;
    status: string;
    amount: string;
    currency_code: string;
    refund_date: string;
    reason: string;
    original_payment: { id: number; payment_number: string };
    financial_account: { id: number; name: string; code: string; type: string };
    refunded_by: { name: string } | null;
};
type InvoiceDoc = { id: number; sales_order_revision_id: number | null; sales_order_addendum_id: number | null; invoice_number: string | null; version: number; invoice_date: string; status: string; total_incl_tax: string };
type Revision = { id: number; revision_number: number; status: string; reason: string; initiated_at: string | null; initiated_by: string | null; completed_at: string | null; completed_by: string | null; before_total: string; after_total: string | null };
type Addendum = { id: number; sequence: number; before_total: string; added_total: string; after_total: string; fulfilled_at: string | null; created_at: string | null; created_by: string | null; lines: Pick<Line, 'id' | 'product_name' | 'variant_name' | 'quantity' | 'total_incl_tax'>[] };
type ActiveCorrection = { id: number; revision_number: number; reason: string };
type CompletionEligibility = { allowed: boolean; code: string; reason: string | null };
type PaymentEntry = { method: string; financial_account_id: string; amount: string; payment_date: string; reference: string; external_reference: string; notes: string };
type TransferReq = { id: number; request_number: string; status: string; source: string | null; destination: string | null; unit_count: number };
type ProcurementRow = {
    id: number;
    procurement_number: string;
    status: string;
    status_label: string;
    supplier_availability_status: string;
    supplier_availability_label: string;
    supplier: { id: number; name: string } | null;
    sales_order_line_id: number | null;
    product: string;
    quantity: string;
    supplier_reference: string | null;
    expected_at: string | null;
    ordered_at: string | null;
    received_at: string | null;
    receiving_warehouse: { id: number; name: string } | null;
    transfer_request: { id: number; request_number: string; status: string } | null;
    notes: string | null;
    cancellation_reason: string | null;
};
type ProcurementLine = {
    id: number;
    product: string;
    requested: string;
    company_available: string;
    procured: string;
    to_procure: string;
};
type ProcurementData = {
    rows: ProcurementRow[];
    awaiting: boolean;
    can: { manage: boolean; receive: boolean };
    lines: ProcurementLine[];
    suppliers: { id: number; name: string }[];
    warehouses: { id: number; name: string; code: string }[];
};
type CustomerExchange = {
    id: number;
    exchange_number: string;
    status: string;
    settlement_status: string;
    returned_total: string;
    new_items_total: string;
    difference_amount: string;
    created_at: string | null;
    return_number: string | null;
    addendum_sequence: number | null;
};
type FulfillmentRouting = {
    mode: 'pickup' | 'delivery';
    origin: 'showroom' | 'direct';
    explicit: boolean;
    showroom: { id: number; name: string } | null;
    warehouses: { id: number; name: string; is_showroom: boolean; allocated: string; reserved: string }[];
    reserved_outside_showroom: boolean;
};

/** Delivery method × fulfillment origin, and where each customer unit is reserved. */
function FulfillmentRoutingCard({ routing }: { routing: FulfillmentRouting }) {
    const { t } = useI18n();
    const showroom = routing.showroom?.name ?? t('pos.originShowroomFallback');
    return (
        <section className="mb-6 surface-card p-5">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold text-ink">{t('orders.routing.title')}</h2>
                <div className="flex flex-wrap gap-1.5">
                    <span className="rounded-full bg-raised px-2.5 py-1 text-xs font-medium text-ink">
                        {routing.mode === 'delivery' ? t('inventory.trq.modeDelivery') : t('inventory.trq.modePickup')}
                    </span>
                    <span className="rounded-full bg-sage px-2.5 py-1 text-xs font-medium text-ink">
                        {routing.origin === 'direct' ? t('inventory.trq.originDirect') : t('inventory.trq.originShowroom').replace('{warehouse}', showroom)}
                    </span>
                </div>
            </div>
            <p className="mt-2 text-sm text-ink-muted">
                {routing.origin === 'direct' ? t('orders.routing.directHelp') : t('orders.routing.showroomHelp').replace('{warehouse}', showroom)}
                {!routing.explicit && <span className="ms-1 text-ink-faint">{t('orders.routing.legacy')}</span>}
            </p>
            {routing.warehouses.length > 0 && (
                <dl className="mt-3 divide-y divide-line rounded-field border border-line text-sm">
                    {routing.warehouses.map((w) => (
                        <div key={w.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <dt className="text-ink">
                                {w.name}
                                {!w.is_showroom && routing.origin === 'showroom' && Number(w.reserved) > 0 && (
                                    <span className="ms-2 text-xs text-warning">{t('orders.routing.toTransfer').replace('{warehouse}', showroom)}</span>
                                )}
                                {!w.is_showroom && routing.origin === 'direct' && Number(w.reserved) > 0 && (
                                    <span className="ms-2 text-xs text-ink-muted">{t('orders.routing.shipsFromHere')}</span>
                                )}
                            </dt>
                            <dd className="tabular-nums text-ink-muted" dir="ltr">
                                {t('orders.routing.reservedOf').replace('{reserved}', formatQuantity(w.reserved)).replace('{allocated}', formatQuantity(w.allocated))}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
            {routing.reserved_outside_showroom && (
                <p className="mt-2 rounded-field bg-warning-soft px-3 py-2 text-xs text-warning">{t('orders.routing.blocked').replace('{warehouse}', showroom)}</p>
            )}
        </section>
    );
}

type Props = {
    order: Order;
    paymentSummary: { paid: string; collected: string; refunded: string; net: string; remaining: string; status: string };
    payments: Payment[];
    refunds: Refund[];
    financialAccounts: Account[];
    documents: {
        invoices: InvoiceDoc[];
        deliveryNotes: { id: number; delivery_note_number: string | null; delivery_date: string; status: string; scope?: string }[];
        deliveryQuantities?: DeliveryQuantityRow[];
        partialDeliveryNotes?: boolean;
        invoiceQuantities?: InvoiceQuantityRow[];
        invoicingModes?: { partial: boolean; consolidated: boolean; source: string };
        hasFullInvoice?: boolean;
        deliveryNoteInvoicing?: Record<number, { delivered: string; invoiced: string; remaining: string }>;
    };
    awaitingReplenishment: boolean;
    /** POS orders only: delivery method, fulfillment origin and customer reservations per warehouse. */
    fulfillmentRouting: FulfillmentRouting | null;
    procurement: ProcurementData;
    procurementPlan: ProcurementPlan;
    fulfillment: FulfillmentPayload | null;
    transferRequests: TransferReq[];
    revisions: Revision[];
    activeCorrection: ActiveCorrection | null;
    pendingReplacementInvoice: boolean;
    invoiceBlockedReason: string | null;
    invoiceBlockedDetail?: InvoicePolicyRefusal | null;
    partialInvoiceBlocked?: { reason: string; detail: InvoicePolicyRefusal | null } | null;
    // UAT-FIX-01: effective invoicing condition and the server's issuance verdict (CommercialPolicyResolver).
    invoicePolicy: { requirement: string; requirement_source: string; deposit_percent: string | null; timing: string; issue_refusal: string | null; issue_refusal_detail?: InvoicePolicyRefusal | null } | null;
    invoiceStaleAfterCompletion: boolean;
    addenda: Addendum[];
    customerReturns: any[];
    customerExchanges: CustomerExchange[];
    returnPolicy: any | null;
    returnState: ReturnState | null;
    lineReturns: Record<number, LineReturn>;
    exchangeBlockedReason: string | null;
    exchangeDetails: Record<number, ExchangeDetail>;
    financialRecap: FinancialRecap | null;
    commercialSummary: { gross: string; returns: string; net: string; state: 'none' | 'partial' | 'full'; fully_returned: boolean };
    marginSummary: { net_revenue_excl_tax: string; covered_revenue_excl_tax: string; cost_total: string; gross_margin_amount: string; gross_margin_rate: string | null; missing_cost_line_count: number } | null;
    salespersons: { id: number; name: string }[];
    completionEligibility: CompletionEligibility;
    /** POS-specific state (null for non-POS orders). */
    posDraft: { attention: boolean; inactive_hours: number | null; last_activity_at: string | null; lines: number; can_delete: boolean } | null;
    customerAssignment: CustomerAssignment | null;
    can: {
        update: boolean;
        confirm: boolean;
        cancel: boolean;
        fulfill: boolean;
        recordPayment: boolean;
        backdatePayment: boolean;
        createInvoice: boolean;
        createDeliveryNote: boolean;
        reportOutOfStockArticle: boolean;
        correct: boolean;
        completePos: boolean;
        createReturn: boolean;
        createExchange: boolean;
        viewMargin: boolean;
        reassignSalesperson: boolean;
    };
};

const blankPayment = (today: string, remaining = ''): PaymentEntry => ({
    method: '',
    financial_account_id: '',
    amount: remaining,
    payment_date: today,
    reference: '',
    external_reference: '',
    notes: '',
});

const RETURN_TONE: Record<string, 'danger' | 'warning' | 'info'> = { full: 'danger', partial: 'warning', awaiting_reception: 'info' };

/** Compact, non-colour-only return state of one original line: explicit label + delivered / returned / retained counts. */
function LineReturnInfo({ info, currency }: { info?: LineReturn; currency: string }) {
    const { t } = useI18n();
    if (!info) return null;
    const originBadge = info.origin === 'original' ? null : (
        <DocBadge tone="info">{info.origin === 'exchange_replacement' ? `${t('orders.show.originExchange')}${info.origin_exchange ? ` · ${info.origin_exchange}` : ''}` : t('orders.show.originComplement')}</DocBadge>
    );
    if (info.status === 'none' && Number(info.pending_return) <= 0) return originBadge ? <div className="mt-1.5">{originBadge}</div> : null;
    const labelKey = info.status === 'full' ? 'orders.show.lineReturnFull' : info.status === 'partial' ? 'orders.show.lineReturnPartial' : 'orders.show.lineReturnAwaiting';
    return (
        <div className="mt-1.5 rounded-field border border-line bg-raised/50 px-2.5 py-1.5 text-xs" data-testid="line-return-info">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <DocBadge tone={RETURN_TONE[info.status] ?? 'info'}>{t(labelKey)}</DocBadge>
                {originBadge}
                <span>{t('orders.show.lineDelivered')} : <strong dir="ltr">{formatQuantity(info.delivered)}</strong></span>
                <span>{t('orders.show.lineReturned')} : <strong dir="ltr">{formatQuantity(info.returned)}</strong></span>
                <span>{t('orders.show.lineRetained')} : <strong dir="ltr">{formatQuantity(info.retained)}</strong></span>
                {Number(info.pending_return) > 0 && <span>{t('orders.show.linePendingReturn')} : <strong dir="ltr">{formatQuantity(info.pending_return)}</strong></span>}
                {info.returned_value !== undefined && Number(info.returned_value) > 0 && <span>{t('orders.show.lineReturnedValue')} : <strong dir="ltr">{formatMoney(info.returned_value, currency)}</strong></span>}
            </div>
            <div className="mt-1 flex flex-wrap gap-x-3 text-ink-muted">
                {info.returns.map((ref) => (
                    <Link key={`${ref.id}`} href={`/sales/returns/${ref.id}`} className="underline-offset-2 hover:underline">
                        {ref.number}{ref.exchange_number ? ` · ${ref.exchange_number}` : ''} ({formatQuantity(ref.quantity)})
                    </Link>
                ))}
            </div>
        </div>
    );
}

function Card({ label: l, children }: { label: string; children: ReactNode }) {
    return (
        <div className="surface-card px-4 py-3">
            <p className="text-[13px] font-medium text-ink-muted">{l}</p>
            <div className="mt-1 text-sm font-semibold text-ink">{children}</div>
        </div>
    );
}

type LineReturn = {
    ordered: string; delivered: string; returned: string; pending_return: string; retained: string;
    status: 'none' | 'awaiting_reception' | 'partial' | 'full';
    returns: { id: number; number: string; status: string; quantity: string; exchange_number: string | null; value?: string }[];
    returned_value?: string;
    origin: 'original' | 'complement' | 'exchange_replacement';
    origin_exchange: string | null;
};
type FinancialRecap = Record<'initial' | 'additions' | 'gross' | 'returns' | 'net_commercial' | 'collected' | 'refunded' | 'net_collected' | 'outstanding_receivable' | 'refund_obligation' | 'pending_treatment' | 'credit_notes_issued', string>;

type ExchangeDetail = {
    returned_items: { article: string; quantity: string }[];
    replacement_items: { article: string; quantity: string }[];
    return_received: boolean;
    replacement_delivered: boolean;
    return_id: number | null;
    return_number: string | null;
    settlement?: { direction: 'none' | 'payment' | 'refund'; amount: string; balance_due: string; owed_back: string } | null;
    credit_notes?: { id: number | null; number: string; total: string }[];
    payments?: { number: string; amount: string }[];
    refunds?: { number: string; amount: string }[];
};

type OrderTab = 'articles' | 'finance' | 'logistics' | 'documents' | 'history';
const ORDER_TABS: OrderTab[] = ['articles', 'finance', 'logistics', 'documents', 'history'];
const TAB_ICONS: Record<OrderTab, ReactNode> = {
    articles: <PackageIcon size={15} />,
    finance: <WalletIcon size={15} />,
    logistics: <TruckIcon size={15} />,
    documents: <FileTextIcon size={15} />,
    history: <HistoryIcon size={15} />,
};
type PendingAction = { key: string; tab: OrderTab; label: string };

/** Pending actions (always visible) + the tab list. Arrow keys move between tabs. */
function OrderTabs({ tab, onChange, tabs, pending }: { tab: OrderTab; onChange: (tab: OrderTab) => void; tabs: { id: OrderTab; label: string; count?: number }[]; pending: PendingAction[] }) {
    const { t } = useI18n();
    const move = (event: React.KeyboardEvent, index: number) => {
        if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
        const rtl = document.documentElement.dir === 'rtl';
        const step = (event.key === 'ArrowRight') !== rtl ? 1 : -1;
        const next = tabs[(index + step + tabs.length) % tabs.length];
        onChange(next.id);
        document.getElementById(`order-tab-${next.id}`)?.focus();
    };
    return (
        <div className="mb-4 min-w-0">
            {pending.length > 0 && (
                <section aria-label={t('orders.show.pending.title')} className="mb-3 flex flex-wrap items-center gap-2 rounded-card border border-warning/30 bg-warning-soft/40 p-3" data-testid="pending-actions">
                    <span className="flex items-center gap-1.5 text-sm font-semibold text-ink"><TriangleAlertIcon size={15} className="text-warning" />{t('orders.show.pending.title')}</span>
                    {pending.map((item) => (
                        <button key={item.key} type="button" onClick={() => onChange(item.tab)} className="rounded-full border border-warning/40 bg-surface px-3 py-1 text-xs font-medium text-warning hover:bg-warning-soft focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                            {item.label}
                        </button>
                    ))}
                </section>
            )}
            <div role="tablist" aria-label={t('orders.show.tabs.label')} className="flex gap-1 overflow-x-auto overflow-y-hidden rounded-card border border-line bg-raised p-1 shadow-card">
                {tabs.map((item, index) => (
                    <button
                        key={item.id}
                        id={`order-tab-${item.id}`}
                        role="tab"
                        type="button"
                        aria-selected={tab === item.id}
                        tabIndex={tab === item.id ? 0 : -1}
                        onClick={() => onChange(item.id)}
                        onKeyDown={(event) => move(event, index)}
                        className={`flex shrink-0 items-center gap-2 whitespace-nowrap rounded-field px-4 py-2 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent ${tab === item.id ? 'bg-surface text-ink shadow-card ring-1 ring-line-strong' : 'text-ink-muted hover:bg-surface/60 hover:text-ink'}`}
                    >
                        <span aria-hidden="true" className={tab === item.id ? 'text-accent' : 'text-ink-faint'}>{TAB_ICONS[item.id]}</span>
                        {item.label}
                        {item.count !== undefined && item.count > 0 && <span className="ms-1.5 rounded-full bg-raised px-1.5 text-xs text-ink-muted">{item.count}</span>}
                    </button>
                ))}
            </div>
        </div>
    );
}

type RecapOrder = { currency_code: string; subtotal_excl_tax: string; discount_total: string; tax_total: string; total_incl_tax: string; pos_shipping_fee: string };

/**
 * Récapitulatif: the NET commercial total is the headline once returns/additions exist (never the gross).
 * All amounts come from the backend (financialRecap / paymentSummary); the only client-side value is the progress ratio,
 * drawn only when 0 ≤ collected ≤ net. Net tax is never derived: gross HT/TVA stay in a collapsed detail, labelled gross.
 */
function RecapPanel({ order, recap, payment, hasDiscount, hasShipping, net }: { order: RecapOrder; recap: FinancialRecap | null; payment: { paid: string; remaining: string; collected: string; refunded: string; net: string }; hasDiscount: boolean; hasShipping: boolean; net: string }) {
    const { t } = useI18n();
    const cur = order.currency_code;
    const money = (value: string) => formatMoney(value, cur);
    const positive = (value: string) => Number(value) > 0;
    const headline = recap ? recap.net_commercial : order.total_incl_tax;
    const collected = recap ? recap.net_collected : payment.paid;
    const outstanding = recap ? recap.outstanding_receivable : payment.remaining;
    const settled = !positive(outstanding);
    const hasChanges = recap !== null && (positive(recap.additions) || positive(recap.returns));
    return (
        <section aria-label={t('orders.show.summary')} className="surface-card overflow-hidden sm:col-span-2 xl:col-span-1" data-testid="financial-recap">
            <div className="p-5">
                <SectionHeading icon={<ReceiptIcon size={15} />} title={t('orders.show.summary')} />
                <p className="text-[13px] font-medium text-ink-muted">{recap ? t('orders.show.recapNetHero') : t('orders.show.totalInclTax')}</p>
                <p className="metric-value mt-0.5 text-3xl font-semibold tracking-tight text-ink" dir="ltr">{money(headline)}</p>
                {recap && <p className="text-[12px] text-ink-muted">{t('orders.show.recapAfterReturns')}</p>}

                <dl className="mt-4 grid grid-cols-2 gap-3 text-sm">
                    <div className="rounded-field bg-raised p-3">
                        <dt className="flex items-center gap-1.5 text-[13px] text-ink-muted"><WalletIcon size={14} />{recap ? t('orders.show.recapNetCollected') : t('orders.show.paid')}</dt>
                        <dd className="metric-value mt-1 text-base font-semibold text-ink" dir="ltr">{money(collected)}</dd>
                    </div>
                    <div className={`rounded-field p-3 ${settled ? 'bg-success-soft' : 'bg-warning-soft'}`}>
                        <dt className={`flex items-center gap-1.5 text-[13px] ${settled ? 'text-success' : 'text-warning'}`}><ClockAlertIcon size={14} />{recap ? t('orders.show.recapReceivable') : t('orders.show.remaining')}</dt>
                        <dd className={`metric-value mt-1 text-base font-semibold ${settled ? 'text-success' : 'text-warning'}`} dir="ltr">{settled ? t('orders.show.settled') : money(outstanding)}</dd>
                    </div>
                </dl>
                <div className="mt-3">
                    <ProgressBar value={collected} max={headline} label={t('orders.show.collectionProgress')} tone={settled ? 'positive' : 'info'} />
                </div>
                {recap && positive(recap.refund_obligation) && (
                    <p className="mt-3 flex items-center justify-between gap-2 rounded-field bg-danger-soft px-3 py-2 text-sm font-medium text-danger" role="status">
                        <span className="flex items-center gap-1.5"><UndoIcon size={14} />{t('orders.show.recapRefundObligation')}</span>
                        <span className="metric-value" dir="ltr">{money(recap.refund_obligation)}</span>
                    </p>
                )}
            </div>

            {recap && (
                <div className="border-t border-line bg-raised/40 px-5 py-3">
                    <p className="text-[12px] font-semibold uppercase tracking-wide text-ink-muted">{t('orders.show.commercialBreakdown')}</p>
                    <dl className="mt-1">
                        <BreakdownRow label={t('orders.show.recapInitial')} value={money(recap.initial)} />
                        {positive(recap.additions) && <BreakdownRow label={`+ ${t('orders.show.recapAdditions')}`} value={money(recap.additions)} />}
                        {positive(recap.returns) && <BreakdownRow label={`− ${t('orders.show.recapReturns')}`} value={money(recap.returns)} />}
                        <BreakdownRow label={t('orders.show.recapNetCommercial')} value={money(recap.net_commercial)} strong />
                    </dl>
                    {(positive(recap.refunded) || positive(recap.pending_treatment) || positive(recap.credit_notes_issued)) && (
                        <dl className="mt-2 border-t border-line pt-2">
                            <BreakdownRow label={t('orders.show.recapCollected')} value={money(recap.collected)} />
                            {positive(recap.refunded) && <BreakdownRow label={`− ${t('orders.show.recapRefunded')}`} value={money(recap.refunded)} />}
                            {positive(recap.refunded) && <BreakdownRow label={t('orders.show.recapNetCollected')} value={money(recap.net_collected)} strong />}
                            {positive(recap.pending_treatment) && <BreakdownRow label={t('orders.show.recapPendingTreatment')} value={money(recap.pending_treatment)} tone="warning" />}
                            {positive(recap.credit_notes_issued) && <BreakdownRow label={t('orders.show.recapCreditNotes')} value={money(recap.credit_notes_issued)} />}
                        </dl>
                    )}
                </div>
            )}

            <div className="border-t border-line px-5 pb-4 pt-1">
                <Disclosure summary={hasChanges ? t('orders.show.grossDetail') : t('orders.show.taxDetail')}>
                    <dl>
                        <BreakdownRow label={t('orders.show.grossExclTax')} value={money(order.subtotal_excl_tax)} />
                        {hasDiscount && <BreakdownRow label={t('orders.show.discountExclTax')} value={`- ${money(order.discount_total)}`} />}
                        {hasDiscount && <BreakdownRow label={t('orders.show.totalExclTax')} value={money(net)} />}
                        <BreakdownRow label={t('orders.show.tax')} value={money(order.tax_total)} />
                        {hasShipping && <BreakdownRow label={t('orders.show.delivery')} value={money(order.pos_shipping_fee)} />}
                        <BreakdownRow label={hasChanges ? t('orders.show.recapGrossTtc') : t('orders.show.totalInclTax')} value={money(order.total_incl_tax)} strong />
                    </dl>
                    {hasChanges && <p className="pb-1 text-[12px] text-ink-muted">{t('orders.show.recapGrossNote')}</p>}
                </Disclosure>
            </div>
        </section>
    );
}

export default function ShowOrder({ exchangeBlockedReason, exchangeDetails, lineReturns, financialRecap, order, customerAssignment, paymentSummary, payments, refunds, financialAccounts, documents, awaitingReplenishment, fulfillmentRouting, procurement, procurementPlan, fulfillment, transferRequests, revisions, activeCorrection, pendingReplacementInvoice, invoiceBlockedReason, invoiceBlockedDetail, partialInvoiceBlocked, invoicePolicy, invoiceStaleAfterCompletion, addenda, customerReturns, customerExchanges, returnPolicy, returnState, commercialSummary, marginSummary, salespersons, completionEligibility, posDraft, can }: Props) {
    const { t } = useI18n();
    const { tenant } = usePage<SharedPageProps>().props;
    const canOpenReturns = tenant.permissions.includes('sales_returns.view');
    const businessToday = useBusinessToday();
    const [confirmCancel, setConfirmCancel] = useState(false);
    const [resuming, setResuming] = useState(false);
    const [resumeError, setResumeError] = useState('');
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState('');
    const confirmDialog = useConfirm();
    const cancellation = useForm({ reason: '' });
    const createInvoice = useForm({});
    // UAT-FIX-02 T09: a refused invoice creation (key "order") is always shown, never a silent return to the order.
    const toast = useToast();
    const postCreateInvoice = () =>
        createInvoice.post(`/sales/orders/${order.id}/invoices`, {
            onError: (errors) => {
                const message = String(errors.order ?? Object.values(errors)[0] ?? '');
                if (message) toast.error(message);
            },
        });
    // PUR-02 P-19: a refused confirmation is toasted and stays visible next to the button.
    const [confirming, setConfirming] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const postConfirm = () => {
        setConfirming(true);
        setConfirmErrors([]);
        router.post(`/sales/orders/${order.id}/confirm`, {}, {
            preserveScroll: true,
            onError: (errors) => {
                const messages = confirmFailureMessages(errors);
                setConfirmErrors(messages);
                if (messages[0]) toast.error(messages[0]);
            },
            onFinish: () => setConfirming(false),
        });
    };
    const correctionForm = useForm({ reason: '' });
    const [showCorrection, setShowCorrection] = useState(false);
    const [showSalespersonCorrection, setShowSalespersonCorrection] = useState(false);
    const salespersonForm = useForm({ salesperson_id: order.salesperson_id, reason: '' });
    const paymentForm = useForm<{ client_operation_id: string; payments: PaymentEntry[] }>({
        client_operation_id: newOperationId(),
        payments: [blankPayment(businessToday, paymentSummary.remaining)],
    });

    const activeInvoice = documents.invoices.find((i) => i.status !== 'cancelled') ?? null;
    const currentRevision = revisions.at(-1) ?? null;
    const correctionOrderError = (correctionForm.errors as Record<string, string>).order;
    const activeDeliveryNote = documents.deliveryNotes.find((n) => n.status !== 'cancelled') ?? null;
    // Test Mode (Phase 3): a Test draft order produces non-official Test documents.
    const documentableStatus = order.status === 'confirmed' || (order.sandbox_id != null && order.status === 'draft');
    // CP-03: with partial delivery notes allowed, another note can be created while quantities remain undocumented.
    const undocumentedRemains = (documents.deliveryQuantities ?? []).some((row) => Number(row.remaining) > 0);
    const canCreateDeliveryNoteForOrder = documents.partialDeliveryNotes
        ? documentableStatus && order.fulfillment_status !== 'cancelled' && undocumentedRemains && can.createDeliveryNote
        : documentableStatus && order.fulfillment_status === 'unfulfilled' && !activeDeliveryNote && can.createDeliveryNote;
    const isCompany = (order.customer?.type ?? 'individual') === 'company' || !!order.customer_company;
    const net = (Number(order.subtotal_excl_tax) - Number(order.discount_total)).toFixed(4);
    const hasDiscount = Number(order.discount_total) > 0;
    const hasShipping = Number(order.pos_shipping_fee) > 0;

    // Exactly one primary action, chosen by what the order needs next. Visibility
    // conditions below are unchanged; only the visual emphasis is decided here.
    const showContinueCorrection = Boolean(activeCorrection && can.update);
    const showConfirm = order.status === 'draft' && !activeCorrection && Boolean(can.confirm);
    const showComplete = Boolean(can.completePos);
    const showContinueInvoice = Boolean(activeInvoice && activeInvoice.status === 'draft');
    const wantsInvoice = documentableStatus && (!activeInvoice || Boolean(pendingReplacementInvoice)) && Boolean(can.createInvoice);
    const showCreateInvoice = wantsInvoice && !invoiceBlockedReason;
    const primaryAction = showContinueCorrection
        ? 'correction'
        : showConfirm
          ? 'confirm'
          : showComplete
            ? 'complete'
            : showContinueInvoice
              ? 'continueInvoice'
              : showCreateInvoice
                ? 'createInvoice'
                : null;
    const variantFor = (key: string) => (primaryAction === key ? 'primary' : 'secondary');

    const cancel = (event: FormEvent) => {
        event.preventDefault();
        cancellation.post(`/sales/orders/${order.id}/cancel`, { preserveScroll: true, onSuccess: () => setConfirmCancel(false) });
    };
    const startCorrection = (event: FormEvent) => {
        event.preventDefault();
        correctionForm.post(`/sales/orders/${order.id}/corrections`);
    };
    const reassignSalesperson = (event: FormEvent) => {
        event.preventDefault();
        salespersonForm.patch(`/sales/orders/${order.id}/salesperson`, {
            preserveScroll: true,
            onSuccess: () => setShowSalespersonCorrection(false),
        });
    };
    const [paymentAttempted, setPaymentAttempted] = useState(false);
    const paymentProblems = choiceProblems(paymentForm.data.payments, financialAccounts);
    const recordPayments = (event: FormEvent) => {
        event.preventDefault();
        setPaymentAttempted(true);
        // Checked here for a clear message; the server validates every row again.
        if (paymentProblems.length > 0) return;
        paymentForm.post(`/sales/orders/${order.id}/payments`, {
            preserveScroll: true,
            onSuccess: () => {
                setPaymentAttempted(false);
                paymentForm.setData({ client_operation_id: newOperationId(), payments: [blankPayment(businessToday)] });
            },
        });
    };
    const setEntry = (index: number, key: keyof PaymentEntry, value: string) =>
        paymentForm.setData(
            'payments',
            paymentForm.data.payments.map((entry, position) => (position === index ? { ...entry, [key]: value } : entry)),
        );

    // Reopen this POS draft as the terminal's active cart (same server path as the POS held-sales drawer).
    const resumeInPos = async () => {
        setResuming(true);
        setResumeError('');
        try {
            await posJson(`/pos/drafts/${order.id}/resume`, { method: 'POST' });
            router.visit('/pos');
        } catch {
            setResumeError(t('orders.show.posResumeFailed'));
            setResuming(false);
        }
    };

    // Tabbed working area. The commercial summary and the pending actions stay visible above/beside every tab.
    const initialTab = (typeof window !== 'undefined' ? window.location.hash.replace('#', '') : '') as OrderTab;
    const [tab, setTab] = useState<OrderTab>(ORDER_TABS.includes(initialTab) ? initialTab : 'articles');
    const changeTab = (next: OrderTab) => {
        setTab(next);
        window.history.replaceState(null, '', `#${next}`);
    };
    const pendingReturns = customerReturns.filter((item) => item.status === 'draft').length;
    const openExchanges = customerExchanges.filter((item) => ['awaiting_return_receipt', 'awaiting_replacement', 'awaiting_settlement'].includes(item.status));
    const pending: PendingAction[] = [
        ...(pendingReturns > 0 ? [{ key: 'returns', tab: 'documents' as OrderTab, label: t('orders.show.pending.returns').replace('{count}', String(pendingReturns)) }] : []),
        ...(openExchanges.length > 0 ? [{ key: 'exchanges', tab: 'documents' as OrderTab, label: t('orders.show.pending.exchanges').replace('{count}', String(openExchanges.length)) }] : []),
        ...(financialRecap && Number(financialRecap.outstanding_receivable) > 0 && order.status !== 'cancelled' ? [{ key: 'receivable', tab: 'finance' as OrderTab, label: t('orders.show.pending.receivable') }] : []),
        ...(financialRecap && Number(financialRecap.refund_obligation) > 0 ? [{ key: 'refund', tab: 'finance' as OrderTab, label: t('orders.show.pending.refund') }] : []),
        ...(financialRecap && Number(financialRecap.pending_treatment) > 0 ? [{ key: 'treatment', tab: 'finance' as OrderTab, label: t('orders.show.pending.treatment') }] : []),
        ...(order.status === 'confirmed' && order.fulfillment_status !== 'fulfilled' ? [{ key: 'delivery', tab: 'logistics' as OrderTab, label: t('orders.show.pending.delivery') }] : []),
    ];
    const tabItems: { id: OrderTab; label: string; count?: number }[] = [
        { id: 'articles', label: t('orders.show.tabs.articles'), count: order.lines.length },
        { id: 'finance', label: t('orders.show.tabs.finance') },
        { id: 'logistics', label: t('orders.show.tabs.logistics') },
        { id: 'documents', label: t('orders.show.tabs.documents'), count: documents.invoices.length + customerReturns.length + customerExchanges.length + documents.deliveryNotes.length },
        { id: 'history', label: t('orders.show.tabs.history') },
    ];


    return (
        <SalesLayout>
            <Head title={order.order_number} />

            {posDraft?.attention && order.status === 'draft' && (
                <Alert tone="warning" className="mb-4 px-4 py-3" title={t('orders.show.posInactiveTitle')}>
                    <p>{t('orders.show.posInactiveBody').replace('{hours}', String(posDraft.inactive_hours ?? 24))}</p>
                    {resumeError && <p className="mt-1 text-danger">{resumeError}</p>}
                    <div className="mt-2 flex flex-wrap gap-2">
                        {can.update && <Button type="button" variant="secondary" loading={resuming} onClick={() => void resumeInPos()}>{t('orders.show.posResume')}</Button>}
                        {can.cancel && <Button type="button" variant="danger" onClick={() => setConfirmCancel(true)}>{t('orders.show.cancelOrder')}</Button>}
                    </div>
                </Alert>
            )}

            {posDraft?.can_delete && order.status === 'cancelled' && (
                <Alert tone="info" className="mb-4 px-4 py-3">
                    <p>{t('orders.show.deleteHelp')}</p>
                    {deleteError && <p className="mt-1 text-danger">{deleteError}</p>}
                    <div className="mt-2">
                        <Button
                            type="button"
                            variant="danger"
                            loading={deleting}
                            onClick={async () => {
                                if (!(await confirmDialog({ title: t('orders.show.deleteConfirm'), danger: true }))) return;
                                setDeleting(true);
                                setDeleteError('');
                                router.delete(`/sales/orders/${order.id}`, {
                                    onError: (errors) => setDeleteError(String(errors.order ?? Object.values(errors)[0] ?? '')),
                                    onFinish: () => setDeleting(false),
                                });
                            }}
                        >
                            {t('orders.show.deleteOrder')}
                        </Button>
                    </div>
                </Alert>
            )}

            <div className="mb-6">
                <ButtonLink href="/sales/orders" variant="ghost" size="sm" className="-ms-2 mb-1">
                    <svg aria-hidden="true" className="directional-icon rtl:rotate-180" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 6 8 12l6 6" /></svg>
                    {t('orders.show.back')}
                </ButtonLink>
                <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-2xl font-semibold tracking-[-0.02em] text-ink [overflow-wrap:anywhere] sm:text-page"><bdi>{order.order_number}</bdi></h1>
                    <p className="mt-1 text-sm text-ink-muted">
                        {formatDate(order.sale_date)} · {order.store.name}
                    </p>
                    <div className="mt-2 flex flex-wrap items-center gap-1.5" aria-label={t('common.status')}>
                        <DocBadge tone={orderStatusTone(order.status)}>{label(orderStatusLabel, order.status)}</DocBadge>
                        <DocBadge tone={fulfillment?.logistics_state === 'delivered' ? 'positive' : fulfillment?.logistics_state === 'shipped' ? 'info' : fulfillmentTone(order.fulfillment_status)}>
                            {fulfillment ? t(`fulfillment.logistics.${fulfillment.logistics_state}` as TranslationKey) : label(fulfillmentLabel, order.fulfillment_status)}
                        </DocBadge>
                        <DocBadge tone={paymentStatusTone(paymentSummary.status)}>{label(paymentStatusLabel, paymentSummary.status)}</DocBadge>
                        {/* Net return position, beside (never instead of) the physical fulfillment status. */}
                        {commercialSummary.state !== 'none' && <DocBadge tone={commercialSummary.fully_returned ? 'danger' : 'warning'}>{commercialSummary.fully_returned ? t('orders.show.fullyReturned') : t('orders.show.partialReturn')}</DocBadge>}
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {showContinueCorrection ? (
                        <ButtonLink href={`/sales/orders/${order.id}/edit`} variant={variantFor('correction')}>
                            {t('orders.show.continueCorrection')}
                        </ButtonLink>
                    ) : order.status === 'draft' && can.update ? (
                        <ButtonLink href={`/sales/orders/${order.id}/edit`} variant="secondary">
                            {t('common.edit')}
                        </ButtonLink>
                    ) : null}
                    {showConfirm && (
                        <Button variant={variantFor('confirm')} loading={confirming} onClick={postConfirm}>{t('common.confirm')}</Button>
                    )}

                    {order.status === 'confirmed' && order.fulfillment_status === 'unfulfilled' && can.correct && !documents.deliveryNotes.some((note) => note.status === 'issued') && (
                        <Button variant="secondary" onClick={() => setShowCorrection(true)}>{t('orders.show.correctOrder')}</Button>
                    )}
                    {order.status === 'confirmed' && order.fulfillment_status === 'unfulfilled' && can.correct && documents.deliveryNotes.some((note) => note.status === 'issued') && (
                        <span className="max-w-xs self-center text-[13px] text-ink-muted">{t('orders.show.correctionBlockedByDeliveryNote')}</span>
                    )}

                    {showComplete && (
                        <ButtonLink href={`/sales/orders/${order.id}/completion`} variant={variantFor('complete')}>
                            {t('orders.show.completeOrder')}
                        </ButtonLink>
                    )}
                    {!can.completePos && order.source === 'pos' && completionEligibility.code !== 'missing_permission' && (
                        <span className="inline-flex items-center gap-1">
                            <Button variant="secondary" disabled>
                                {t('orders.show.completeOrder')}
                            </Button>
                            {completionEligibility.reason && (
                                <InfoTip label={t('orders.show.completeUnavailable')}>{completionEligibility.reason}</InfoTip>
                            )}
                        </span>
                    )}
                    {can.createReturn && (
                        <ButtonLink href={`/sales/orders/${order.id}/returns/create`} variant="secondary">
                            {t('orders.show.returnItems')}
                        </ButtonLink>
                    )}
                    {can.createExchange && (
                        <ButtonLink href={`/sales/orders/${order.id}/exchanges/create`} variant="secondary">
                            {t('orders.show.exchangeItems')}
                        </ButtonLink>
                    )}
                    {!can.createExchange && exchangeBlockedReason && (
                        <p className="basis-full text-xs text-ink-muted" role="note" data-testid="exchange-blocked-reason">
                            <strong>{t('orders.show.exchangeItems')} :</strong> {exchangeBlockedReason}
                        </p>
                    )}

                    {showCreateInvoice && (
                        <Button
                            variant={variantFor('createInvoice')}
                            loading={createInvoice.processing}
                            loadingText={t('common.creating')}
                            onClick={postCreateInvoice}
                        >
                            {pendingReplacementInvoice ? t('orders.show.generateNewInvoice') : t('orders.show.createInvoice')}
                        </Button>
                    )}
                    {showContinueInvoice && activeInvoice && (
                        <ButtonLink href={`/invoices/${activeInvoice.id}`} variant={variantFor('continueInvoice')}>
                            {t('orders.show.continueInvoice')}
                        </ButtonLink>
                    )}
                    {activeInvoice && activeInvoice.status === 'issued' && !activeCorrection && !pendingReplacementInvoice && (
                        <>
                            <ButtonLink href={`/invoices/${activeInvoice.id}`} variant="secondary">
                                {t('orders.show.invoice')} <bdi>{activeInvoice.invoice_number}</bdi>
                            </ButtonLink>
                            <a
                                href={`/invoices/${activeInvoice.id}/pdf`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex min-h-10 items-center gap-2 rounded-field border border-line-strong bg-surface px-4 text-sm font-semibold text-ink shadow-xs transition-soft hover:bg-sage"
                            >
                                PDF
                            </a>
                        </>
                    )}

                    {canCreateDeliveryNoteForOrder && (
                        <Button variant="secondary" onClick={() => router.post(`/sales/orders/${order.id}/delivery-notes`)}>
                            {t('orders.show.createDeliveryNote')}
                        </Button>
                    )}
                    {confirmErrors.length > 0 && (
                        <Alert tone="danger" className="basis-full" onDismiss={() => setConfirmErrors([])}>
                            {confirmErrors.map((message) => <p key={message}>{message}</p>)}
                        </Alert>
                    )}
                </div>
                </div>
            </div>

            <Dialog
                open={showCorrection && Boolean(can.correct)}
                onClose={() => setShowCorrection(false)}
                dismissible={!correctionForm.processing}
                size="md"
                title={t('orders.show.correctOrder')}
                description={t('orders.show.correctionHelp')}
            >
                    <form onSubmit={startCorrection} className="space-y-4 p-4 sm:p-6">
                        <div>
                            <label htmlFor="correction-reason" className="mb-1 block text-sm font-medium text-ink">{t('orders.show.correctionReason')}</label>
                            <textarea
                                id="correction-reason"
                                required
                                data-autofocus
                                value={correctionForm.data.reason}
                                onChange={(event) => correctionForm.setData('reason', event.target.value)}
                                placeholder={t('orders.show.correctionPlaceholder')}
                                aria-invalid={correctionForm.errors.reason ? true : undefined}
                                className="control-base min-h-28 px-3 py-2 text-sm"
                            />
                        </div>
                        {correctionForm.errors.reason && <p className="text-sm text-danger">{correctionForm.errors.reason}</p>}
                        {correctionOrderError && <p className="text-sm text-danger">{correctionOrderError}</p>}
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" variant="secondary" onClick={() => setShowCorrection(false)}>{t('common.cancel')}</Button>
                            <Button type="submit" loading={correctionForm.processing} loadingText={t('common.opening')}>{t('orders.show.startCorrection')}</Button>
                        </div>
                    </form>
            </Dialog>

            <Dialog
                open={showSalespersonCorrection && Boolean(can.reassignSalesperson)}
                onClose={() => setShowSalespersonCorrection(false)}
                dismissible={!salespersonForm.processing}
                size="md"
                title={t('orders.show.reassignSalesperson')}
                description={t('orders.show.reassignHelp')}
            >
                    <form onSubmit={reassignSalesperson} className="space-y-4 p-4 sm:p-6">
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-ink">{t('orders.show.salesperson')}</span>
                            <select data-autofocus value={salespersonForm.data.salesperson_id ?? ''} onChange={(e) => salespersonForm.setData('salesperson_id', e.target.value ? Number(e.target.value) : null)} className="control-select h-11">
                                <option value="">{t('orders.show.unassigned')}</option>
                                {salespersons.map((salesperson) => <option key={salesperson.id} value={salesperson.id}>{salesperson.name}</option>)}
                            </select>
                        </label>
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-ink">{t('common.reason')}</span>
                            <textarea required value={salespersonForm.data.reason} onChange={(e) => salespersonForm.setData('reason', e.target.value)} className="control-base min-h-24 px-3 py-2 text-sm" />
                        </label>
                        {Object.values(salespersonForm.errors).map((error) => error && <p key={error} className="text-sm text-danger">{error}</p>)}
                        <div className="flex justify-end gap-2">
                            <Button type="button" variant="secondary" onClick={() => setShowSalespersonCorrection(false)}>{t('common.cancel')}</Button>
                            <Button type="submit" loading={salespersonForm.processing}>{t('orders.show.confirmReassignment')}</Button>
                        </div>
                    </form>
            </Dialog>

            {order.status === 'confirmed' && order.fulfillment_status === 'fulfilled' && (
                <div className="mb-6 rounded-field border border-line bg-raised/60 px-4 py-3 text-sm text-ink-muted">
                    {t('orders.show.fulfilledLockHelp')}
                </div>
            )}

            {order.status === 'cancelled' && (
                <section className="mb-6 rounded-card border border-danger/30 bg-danger-soft/40 p-5">
                    <h2 className="font-semibold text-danger">{t('orders.show.cancelledOrder')}</h2>
                    <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-3">
                        <div><dt className="text-ink-faint">{t('common.reason')}</dt><dd className="text-ink">{order.cancellation_reason ?? '—'}</dd></div>
                        <div><dt className="text-ink-faint">{t('orders.show.cancelledBy')}</dt><dd className="text-ink">{order.cancelled_by?.name ?? t('orders.show.deletedUser')}</dd></div>
                        <div><dt className="text-ink-faint">{t('orders.show.cancellationDate')}</dt><dd className="text-ink">{order.cancelled_at ? formatDate(order.cancelled_at) : '—'}</dd></div>
                    </dl>
                    <div className="mt-4 grid gap-3 sm:grid-cols-3">
                        <Card label={t('orders.show.collected')}>{formatMoney(paymentSummary.collected, order.currency_code)}</Card>
                        <Card label={t('orders.show.refunded')}>{formatMoney(paymentSummary.refunded, order.currency_code)}</Card>
                        <Card label={t('orders.show.netCollected')}>{formatMoney(paymentSummary.net, order.currency_code)}</Card>
                    </div>
                </section>
            )}

            {customerReturns.length > 0 && (
                <section aria-label={t('orders.show.returns')} className="mb-4 surface-card p-4" data-testid="returns-section">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <SectionHeading icon={<UndoIcon size={15} />} title={t('orders.show.returns')} />
                        {commercialSummary.state !== 'none' && (
                            <StatusPill tone={commercialSummary.fully_returned ? 'danger' : 'warning'}>{commercialSummary.fully_returned ? t('orders.show.fullyReturned') : t('orders.show.partialReturn')}</StatusPill>
                        )}
                    </div>
                    {returnState && <div className="mb-3"><ReturnAvailabilityNotice state={returnState} /></div>}
                    <ul className="divide-y divide-line rounded-field border border-line">
                        {customerReturns.map((item) => {
                            const label = ({ draft: t('returns.draft'), received: t('returns.received'), cancelled: t('returns.cancelled') } as Record<string, string>)[item.status] ?? item.status;
                            const body = (
                                <>
                                    <span className="flex min-w-0 flex-wrap items-center gap-2">
                                        <bdi className="font-semibold text-ink">{item.return_number}</bdi>
                                        <StatusPill tone={item.status === 'received' ? 'positive' : item.status === 'cancelled' ? 'neutral' : 'warning'}>{label}</StatusPill>
                                    </span>
                                    <span className="metric-value text-sm font-semibold text-ink" dir="ltr" title={t('orders.show.returnImpact')}>-{formatMoney(item.total_incl_tax, order.currency_code)}</span>
                                </>
                            );
                            return (
                                <li key={item.id}>
                                    {canOpenReturns ? (
                                        <Link href={`/sales/returns/${item.id}`} className="flex items-center justify-between gap-3 px-3 py-2 hover:bg-raised focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent">{body}</Link>
                                    ) : (
                                        <div className="flex items-center justify-between gap-3 px-3 py-2">{body}</div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                    {!financialRecap && (
                        <p className="mt-2 text-[13px] text-ink-muted">
                            {t('orders.show.initialSale')} <strong dir="ltr">{formatMoney(commercialSummary.gross, order.currency_code)}</strong> · {t('orders.show.returns')} <strong dir="ltr">-{formatMoney(commercialSummary.returns, order.currency_code)}</strong> · {t('orders.show.commercialNet')} <strong dir="ltr">{formatMoney(commercialSummary.net, order.currency_code)}</strong>
                        </p>
                    )}
                    {returnPolicy && returnState === 'available' && <p className="mt-2 text-xs text-ink-muted">{t(returnPolicyKey(returnPolicy.status))} · {t('orders.show.deadline')} {returnPolicy.deadline ? formatDateTime(returnPolicy.deadline) : '—'}</p>}
                </section>
            )}

            {/* Two columns from xl: working content on the main track, the commercial
                summary (totals, balance, customer, salesperson, margin) beside it. */}
            <div className="order-detail grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_22rem] 2xl:grid-cols-[minmax(0,1fr)_26rem]">
            <aside aria-label={t('orders.show.summary')} className="grid gap-4 sm:grid-cols-2 xl:col-start-2 xl:row-start-1 xl:grid-cols-1">
                <RecapPanel
                    order={order}
                    recap={financialRecap}
                    payment={paymentSummary}
                    hasDiscount={hasDiscount}
                    hasShipping={hasShipping}
                    net={net}
                />

                {/* Customer + salesperson */}
                <section className="surface-card p-5">
                    <SectionHeading icon={<UserIcon size={15} />} title={t('common.customer')} />
                    <div className="mt-2 space-y-0.5 text-sm text-ink-muted">
                        <p className="font-medium text-ink">
                            {isCompany
                                ? order.customer?.company_name ?? order.customer_company ?? order.customer_name
                                : order.customer_name ?? t('common.counterCustomer')}
                        </p>
                        {isCompany && order.customer_name && <p>{t('orders.show.contact')} : {order.customer_name}</p>}
                        {(order.customer?.tax_identifier ?? null) && <p>ICE : {order.customer?.tax_identifier}</p>}
                        {(order.customer?.phone ?? order.customer_phone) && (
                            <p>{t('orders.show.phone')} : <bdi>{order.customer?.phone ?? order.customer_phone}</bdi></p>
                        )}
                        {(order.customer?.email ?? order.customer_email) && <p className="break-all">{order.customer?.email ?? order.customer_email}</p>}
                        {(order.customer?.billing_address ?? null) && <p className="whitespace-pre-line">{order.customer?.billing_address}</p>}
                    </div>
                    {customerAssignment && (
                        <div className="mt-3">
                            <CustomerIdentificationNotice assignment={customerAssignment} source="sales_order" />
                        </div>
                    )}
                    <div className="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3 text-sm">
                        <div className="min-w-0">
                            <p className="text-ink-muted">{t('orders.show.salesperson')}</p>
                            <p className="truncate font-medium text-ink">{order.salesperson_name_snapshot ?? order.salesperson?.name ?? t('orders.show.unassigned')}</p>
                        </div>
                        {can.reassignSalesperson && order.status === 'confirmed' && (
                            <Button size="sm" variant="secondary" onClick={() => setShowSalespersonCorrection(true)}>
                                {t('orders.show.reassign')}
                            </Button>
                        )}
                    </div>
                </section>

                {can.viewMargin && marginSummary && (() => {
                    // A missing cost is NOT a zero cost: with no costed revenue, cost and margin are unavailable, never "0".
                    const costKnown = Number(marginSummary.covered_revenue_excl_tax) > 0;
                    const partial = costKnown && marginSummary.missing_cost_line_count > 0;
                    const na = t('orders.show.marginUnavailable');
                    const rate = marginSummary.gross_margin_rate === null || !costKnown ? null : Number(marginSummary.gross_margin_rate);
                    return (
                        <section aria-label={t('orders.show.grossMargin')} className="surface-card p-5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <SectionHeading icon={<ReceiptIcon size={15} />} title={t('orders.show.grossMargin')} />
                                {marginSummary.missing_cost_line_count > 0 && (
                                    <StatusPill tone="warning" icon={<TriangleAlertIcon size={12} />}>{t('orders.show.missingCosts').replace('{count}', String(marginSummary.missing_cost_line_count))}</StatusPill>
                                )}
                            </div>
                            <p className="metric-value text-2xl font-semibold text-ink" dir="ltr">{costKnown ? formatMoney(marginSummary.gross_margin_amount, order.currency_code) : na}</p>
                            <p className="text-[12px] text-ink-muted">{t('orders.show.grossMarginShort')}{partial ? ` · ${t('orders.show.marginPartial')}` : ''}</p>
                            {rate !== null && rate >= 0 && rate <= 100 && <div className="mt-3"><ProgressBar value={String(rate)} max="100" label={t('orders.show.marginRate')} tone={rate < 10 ? 'warning' : 'positive'} /></div>}
                            {rate !== null && (rate < 0 || rate > 100) && <p className="mt-2 text-sm font-medium text-ink" dir="ltr">{t('orders.show.marginRate')} : {formatQuantity(marginSummary.gross_margin_rate as string)}%</p>}
                            <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                                <Stat term={t('orders.show.coveredRevenue')} value={formatMoney(marginSummary.covered_revenue_excl_tax, order.currency_code)} />
                                <Stat term={t('orders.show.purchaseCost')} value={costKnown ? formatMoney(marginSummary.cost_total, order.currency_code) : na} />
                            </dl>
                        </section>
                    );
                })()}
            </aside>

            <div className="min-w-0 xl:col-start-1 xl:row-start-1">
            <OrderTabs tab={tab} onChange={changeTab} tabs={tabItems} pending={pending} />
            <div hidden={tab !== 'articles'}>
            {/* Product lines */}
            <section aria-label={t('orders.show.lines')} className="surface-card mb-6 min-w-0 overflow-hidden">
                <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={t('orders.show.lines')}>
                <table className="erp-table min-w-[720px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('common.product')}</th>
                            <th className="num px-4 py-2.5">{t('common.quantityShort')}</th>
                            <th className="num px-4 py-2.5">{t('orders.show.unitPriceExclTax')}</th>
                            <th className="num px-4 py-2.5">{t('orders.show.discountExclTax')}</th>
                            <th className="num px-4 py-2.5">{t('orders.show.tax')}</th>
                            <th className="num px-4 py-2.5">{t('orders.show.totalInclTax')}</th>
                            {can.viewMargin && <th className="num px-4 py-2.5">{t('orders.show.marginExclTax')}</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {order.lines.map((line) => (
                            <tr key={line.id}>
                                <td className="px-4 py-3">
                                    <div className="font-medium text-ink">{line.product_name}</div>
                                    <div className="text-xs text-ink-muted">
                                        {[line.variant_name, line.reference ?? line.sku].filter(Boolean).join(' · ')}
                                    </div>
                                    <div className="mt-0.5 text-xs text-ink-faint">
                                        {Number(line.handed_over_quantity ?? 0) <= 0
                                            ? (line.addendum
                                                ? t('orders.show.addendumPending').replace('{sequence}', String(line.addendum.sequence))
                                                : t('orders.show.initialPending'))
                                            : Number(line.handed_over_quantity) < Number(line.quantity)
                                                ? (line.addendum
                                                    ? t('orders.show.addendumPartial').replace('{sequence}', String(line.addendum.sequence))
                                                    : t('orders.show.initialPartial')).replace('{delivered}', formatQuantity(line.handed_over_quantity as string))
                                                : (line.addendum
                                                    ? t('orders.show.addendumDelivered').replace('{sequence}', String(line.addendum.sequence))
                                                    : t('orders.show.initialDelivered'))}
                                    </div>
                                    <LineReturnInfo info={lineReturns?.[line.id]} currency={order.currency_code} />
                                    {line.allocation_summary.length > 0 && (
                                        <div className="mt-0.5 text-xs text-ink-faint">
                                            {line.allocation_summary
                                                .map((a) => `${formatQuantity(a.quantity)} · ${a.warehouse?.name ?? '—'}`)
                                                .join('  ·  ')}
                                        </div>
                                    )}
                                </td>
                                <td className="num px-4 py-3" dir="ltr">
                                    {formatQuantity(line.quantity)} {line.unit_label ?? ''}
                                </td>
                                <td className="num px-4 py-3" dir="ltr">
                                    {formatMoney(line.unit_price_excl_tax, order.currency_code)}
                                </td>
                                <td className="num px-4 py-3" dir="ltr">
                                    {Number(line.discount_amount) > 0
                                        ? `- ${formatMoney(line.discount_amount, order.currency_code)}`
                                        : '—'}
                                </td>
                                <td className="num px-4 py-3" dir="ltr">{formatQuantity(line.tax_rate)}%</td>
                                <td className="num px-4 py-3 font-semibold text-ink" dir="ltr">
                                    {formatMoney(line.total_incl_tax, order.currency_code)}
                                </td>
                                {can.viewMargin && (
                                    <td className="num px-4 py-3" dir="ltr">
                                        {line.cost_status === 'available' && line.margin_amount_snapshot !== null
                                            ? formatMoney(line.margin_amount_snapshot, order.currency_code)
                                            : <span className="text-warning">{t('common.unavailable')}</span>}
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
                </div>
            </section>

            </div>
            <div hidden={tab !== 'logistics'}>
            {fulfillmentRouting && <FulfillmentRoutingCard routing={fulfillmentRouting} />}

            {/* Internal replenishment / transfer requests */}
            {transferRequests.length > 0 && (
                <section className="mb-6 surface-card p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-base font-semibold text-ink">{t('orders.show.replenishment')}</h2>
                        {awaitingReplenishment && (
                            <span className="rounded-full bg-warning-soft px-2.5 py-1 text-xs font-medium text-warning">{t('orders.show.toReplenish')}</span>
                        )}
                    </div>
                    <ul className="mt-3 space-y-1.5 text-sm">
                        {transferRequests.map((r) => (
                            <li key={r.id} className="flex flex-wrap items-center justify-between gap-2">
                                <Link href={`/inventory/transfer-requests/${r.id}`} className="font-medium text-ink underline">
                                    {r.request_number}
                                </Link>
                                <span className="text-ink-muted">
                                    {r.source} → {r.destination} · {formatQuantity(r.unit_count)} u.
                                </span>
                                <span className="text-ink-muted">{t((`transferRequests.status.${r.status}`) as Parameters<typeof t>[0])}</span>
                            </li>
                        ))}
                    </ul>
                    {awaitingReplenishment && (
                        <p className="mt-2 text-xs text-ink-faint">
                            {t('orders.show.replenishmentHelp')}
                        </p>
                    )}
                </section>
            )}

            {/* Supplier procurement / special orders — a domain of its own,
                deliberately not mixed with the internal transfer requests above. */}
            <ProcurementReadinessCard orderId={order.id} plan={procurementPlan} />
            {fulfillment && <FulfillmentCard orderId={order.id} data={fulfillment} />}
            <ProcurementPanel order={order} data={procurement} />

            {/* Articles hors stock — a Custom (not-yet-catalogued) line flagged for
                the catalogue team to source or create. Separate queue: see
                /procurement/out-of-stock-articles. Never mixed with the supplier
                procurement panel above (distinct business problems). */}
            <OutOfStockArticlePanel order={order} canReport={can.reportOutOfStockArticle} />

            </div>
            <div hidden={tab !== 'articles'}>
            {revisions.length > 0 && (
                <section className="mb-6 surface-card p-5">
                    <h2 className="text-base font-semibold text-ink">{t('orders.show.correctionHistory')}</h2>
                    <div className="mt-3 space-y-3">
                        {revisions.map((revision) => (
                            <div key={revision.revision_number} className="rounded-field border border-line bg-raised/50 p-3 text-sm">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="font-medium text-ink">{t('orders.show.correction')} {revision.revision_number}</span>
                                    <span className="text-ink-muted">{revision.initiated_by ?? t('common.user')} · {revision.initiated_at ? formatDate(revision.initiated_at) : '—'}</span>
                                </div>
                                <p className="mt-1 text-ink-muted">{revision.reason}</p>
                                <p className="mt-1 text-xs text-ink-faint">
                                    {formatMoney(revision.before_total, order.currency_code)} → {revision.after_total ? formatMoney(revision.after_total, order.currency_code) : t('common.inProgress')}
                                </p>
                            </div>
                        ))}
                    </div>
                </section>
            )}

            {addenda.length > 0 && (
                <section aria-label={t('orders.show.addendumHistory')} className="mb-6 surface-card p-5">
                    <SectionHeading icon={<ListIcon size={15} />} title={t('orders.show.addendumHistory')} />
                    <ol className="space-y-2">
                        <li className="flex items-center justify-between gap-3 rounded-field border border-line bg-raised/50 px-3 py-2 text-sm">
                            <span className="font-medium text-ink">{t('orders.show.initialOrder')}</span>
                            <span className="metric-value text-ink-muted" dir="ltr">{formatMoney(addenda[0].before_total, order.currency_code)}</span>
                        </li>
                        {addenda.map((addendum) => {
                            const exchange = customerExchanges.find((item) => item.addendum_sequence === addendum.sequence);
                            return (
                                <li key={addendum.id} className="rounded-field border border-line bg-raised/50 p-3 text-sm">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="flex flex-wrap items-center gap-2 font-medium text-ink">
                                            {t('orders.show.addendum')} #{addendum.sequence}
                                            <StatusPill tone={exchange ? 'info' : 'neutral'}>{exchange ? <>{t('orders.show.exchangeReplacementTag')} · <bdi>{exchange.exchange_number}</bdi></> : t('orders.show.posComplement')}</StatusPill>
                                        </span>
                                        <span className="text-ink-muted">{addendum.created_by ?? t('common.user')} · {addendum.fulfilled_at ? formatDate(addendum.fulfilled_at) : '—'}</span>
                                    </div>
                                    <p className="mt-1 text-ink-muted" dir="auto">{addendum.lines.map((line) => `${line.product_name} × ${formatQuantity(line.quantity)}`).join(' · ')}</p>
                                    <p className="metric-value mt-1.5 flex flex-wrap items-center gap-x-2 text-xs text-ink-muted" dir="ltr">
                                        <span>{formatMoney(addendum.before_total, order.currency_code)}</span>
                                        <span aria-hidden="true">→</span>
                                        <strong className="text-ink">{formatMoney(addendum.after_total, order.currency_code)}</strong>
                                        <span>(+ {formatMoney(addendum.added_total, order.currency_code)})</span>
                                    </p>
                                </li>
                            );
                        })}
                    </ol>
                </section>
            )}

            </div>
            <div hidden={tab !== 'documents'}>
            {customerExchanges.length > 0 && (
                <section className="mb-6 surface-card p-5">
                    <h2 className="text-base font-semibold text-ink">{t('orders.show.exchangeHistory')}</h2>
                    <div className="mt-3 divide-y divide-line">
                        {customerExchanges.map((exchange) => {
                            const detail = exchangeDetails?.[exchange.id];
                            const settlement = detail?.settlement;
                            return (
                                <div key={exchange.id} className="grid gap-3 py-3 text-sm" data-testid="exchange-card">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <p className="font-medium text-ink">
                                            <Link href={`/sales/exchanges/${exchange.id}`} className="underline-offset-2 hover:underline"><bdi>{exchange.exchange_number}</bdi></Link>
                                            {' · '}<DocBadge tone={exchange.status === 'completed' ? 'positive' : exchange.status === 'cancelled' ? 'danger' : 'warning'}>{t(`orders.show.exchangeStatus.${exchange.status}` as TranslationKey)}</DocBadge>
                                        </p>
                                        <p className="text-xs text-ink-muted">
                                            {t('orders.show.return')} {detail?.return_id ? <Link href={`/sales/returns/${detail.return_id}`} className="underline-offset-2 hover:underline"><bdi>{exchange.return_number ?? '—'}</bdi></Link> : <bdi>{exchange.return_number ?? '—'}</bdi>}
                                            {exchange.addendum_sequence ? ` · ${t('orders.show.addendum')} #${exchange.addendum_sequence}` : ''}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap gap-2 text-xs" data-testid="exchange-links">
                                        <ButtonLink href={`/sales/exchanges/${exchange.id}`} size="sm" variant="outline">{t('orders.show.viewExchange')}</ButtonLink>
                                        {detail?.return_id && <ButtonLink href={`/sales/returns/${detail.return_id}`} size="sm" variant="outline">{t('orders.show.viewReturn')}</ButtonLink>}
                                        {(detail?.credit_notes ?? []).filter((c) => c.id).map((c) => <ButtonLink key={c.number} href={`/credit-notes/${c.id}`} size="sm" variant="outline">{t('orders.show.viewCreditNote')} <bdi>{c.number}</bdi></ButtonLink>)}
                                        {documents.invoices.filter((invoice) => invoice.id).slice(0, 1).map((invoice) => <ButtonLink key={invoice.id} href={`/invoices/${invoice.id}`} size="sm" variant="outline">{t('orders.show.viewInvoice')}</ButtonLink>)}
                                    </div>
                                    {detail && (
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="rounded-field border border-line bg-raised/50 px-3 py-2">
                                                <p className="text-xs font-medium text-ink-muted">{t('orders.show.exchangeReturned')} · {detail.return_received ? t('orders.show.exchangeReceived') : t('orders.show.linePendingReturn')}</p>
                                                <ul className="mt-1 space-y-0.5">{detail.returned_items.map((item, index) => <li key={index} dir="auto">{item.article} <span dir="ltr">× {formatQuantity(item.quantity)}</span></li>)}</ul>
                                            </div>
                                            <div className="rounded-field border border-line bg-raised/50 px-3 py-2">
                                                <p className="text-xs font-medium text-ink-muted">{t('orders.show.exchangeReplacement')} · {detail.replacement_delivered ? t('orders.show.exchangeDelivered') : t('orders.show.exchangeNotDelivered')}</p>
                                                <ul className="mt-1 space-y-0.5">{detail.replacement_items.map((item, index) => <li key={index} dir="auto">{item.article} <span dir="ltr">× {formatQuantity(item.quantity)}</span></li>)}</ul>
                                            </div>
                                        </div>
                                    )}
                                    <div className="flex flex-wrap gap-x-5 gap-y-1 text-xs text-ink-muted">
                                        <span>{t('orders.show.return')} : <strong dir="ltr">{formatMoney(exchange.returned_total, order.currency_code)}</strong></span>
                                        <span>{t('orders.show.newItems')} : <strong dir="ltr">{formatMoney(exchange.new_items_total, order.currency_code)}</strong></span>
                                        <span>{t('orders.show.exchangePriceDifference')} : <strong className="text-ink" dir="ltr">{Number(exchange.difference_amount) < 0 ? '−' : ''}{formatMoney(Math.abs(Number(exchange.difference_amount)), order.currency_code)}</strong></span>
                                    </div>
                                    {detail?.settlement !== undefined && (
                                        <div className="space-y-1 text-xs text-ink-muted" data-testid="exchange-settlement">
                                            {settlement && settlement.direction === 'payment' && <p>{t('orders.show.exchangeToCollect')} : <strong dir="ltr">{formatMoney(settlement.amount, order.currency_code)}</strong></p>}
                                            {settlement && settlement.direction === 'refund' && <p>{t('orders.show.exchangeToRefund')} : <strong dir="ltr">{formatMoney(settlement.amount, order.currency_code)}</strong></p>}
                                            {settlement && <p>{t('orders.show.exchangeCustomerBalance')} : <strong dir="ltr">{formatMoney(settlement.balance_due, order.currency_code)}</strong></p>}
                                            {settlement && <p>{t('orders.show.exchangeOwedBack')} : <strong dir="ltr">{formatMoney(settlement.owed_back, order.currency_code)}</strong></p>}
                                            {(detail.payments ?? []).map((p) => <p key={p.number}>{t('orders.show.exchangePayment')} <bdi>{p.number}</bdi> : <strong dir="ltr">{formatMoney(p.amount, order.currency_code)}</strong></p>)}
                                            {(detail.refunds ?? []).map((r) => <p key={r.number}>{t('orders.show.exchangeRefund')} <bdi>{r.number}</bdi> : <strong dir="ltr">{formatMoney(r.amount, order.currency_code)}</strong></p>)}
                                            {(detail.credit_notes ?? []).map((c) => <p key={c.number}>{t('orders.show.exchangeCreditNote')} {c.id ? <Link href={`/credit-notes/${c.id}`} className="underline-offset-2 hover:underline"><bdi>{c.number}</bdi></Link> : <bdi>{c.number}</bdi>} : <strong dir="ltr">{formatMoney(c.total, order.currency_code)}</strong></p>)}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </section>
            )}

            {/* Invoice history */}
            <section className="mb-6 surface-card p-5">
                <h2 className="text-base font-semibold text-ink">{t('orders.show.relatedInvoices')}</h2>
                {pendingReplacementInvoice && (
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-field border border-warning/30 bg-warning-soft/50 p-4">
                        <div>
                            <p className="font-semibold text-ink">{invoiceStaleAfterCompletion ? t('orders.show.completedAfterInvoice') : t('orders.show.correctedNeedsInvoice')}</p>
                            <p className="mt-1 text-sm text-ink-muted">{t('orders.show.historicalInvoiceHelp')}</p>
                        </div>
                        {documentableStatus && can.createInvoice && !invoiceBlockedReason && (
                            <Button
                                loading={createInvoice.processing}
                                loadingText={t('common.creating')}
                                onClick={postCreateInvoice}
                            >
                                {t('orders.show.generateNewVersion')}
                            </Button>
                        )}
                    </div>
                )}
                {wantsInvoice && invoiceBlockedReason && (
                    <div className="mt-3">
                        <Alert tone="warning">{invoicePolicyRefusalText(t, invoiceBlockedDetail, invoiceBlockedReason)}</Alert>
                    </div>
                )}
                {!invoiceBlockedReason && createInvoice.hasErrors && (
                    <div className="mt-3">
                        <Alert tone="danger">{String((createInvoice.errors as Record<string, string>).order ?? Object.values(createInvoice.errors)[0] ?? '')}</Alert>
                    </div>
                )}
                {/* UAT-FIX-03 FIX-08: once a draft exists, the order still says why it cannot be issued yet. */}
                {invoicePolicy && ((wantsInvoice && !invoiceBlockedReason) || (showContinueInvoice && invoicePolicy.issue_refusal)) && (
                    <div className="mt-3" data-testid="order-invoice-policy">
                        {invoicePolicy.issue_refusal ? (
                            <Alert tone="info">
                                <span className="font-semibold">{t('orders.show.invoicePolicy.blocked')}</span> {invoicePolicyRefusalText(t, invoicePolicy.issue_refusal_detail, invoicePolicy.issue_refusal)}
                            </Alert>
                        ) : (
                            <p className="text-sm text-ink-muted">
                                {t('orders.show.invoicePolicy.ready').replace(
                                    '{condition}',
                                    `${t(`fc2.terms.invoicing.${invoicePolicy.requirement}` as TranslationKey)}${invoicePolicy.deposit_percent ? ` (${invoicePolicy.deposit_percent} %)` : ''} — ${t(`invoicePolicy.refusal.source.${invoicePolicy.requirement_source}` as TranslationKey)}`,
                                )}
                            </p>
                        )}
                    </div>
                )}
                {documents.invoices.length === 0 && !pendingReplacementInvoice && (
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm text-ink-muted">{t('orders.show.noInvoice')}</p>
                        {documentableStatus && can.createInvoice && !invoiceBlockedReason && (
                            <Button loading={createInvoice.processing} loadingText={t('common.creating')} onClick={postCreateInvoice}>
                                {t('orders.show.createAnInvoice')}
                            </Button>
                        )}
                    </div>
                )}
                {/* UAT-FIX-01 T15/T16: partial and consolidated invoicing live with the invoices (CP-04 backend), not only under
                    delivery notes, which are hidden when the order has none. */}
                {documents.invoicingModes?.partial && !documents.hasFullInvoice && (
                    <div className="mt-4" id="partial-invoicing">
                        {documents.invoiceQuantities && documents.invoiceQuantities.some((row) => Number(row.available) > 0) ? (
                            <PartialInvoicePanel orderId={order.id} customerId={order.customer_id ?? null} rows={documents.invoiceQuantities} modes={documents.invoicingModes}
                                deliveryNotes={documents.deliveryNotes} noteInvoicing={documents.deliveryNoteInvoicing} blockedReason={invoicePolicyRefusalText(t, partialInvoiceBlocked?.detail, partialInvoiceBlocked?.reason ?? null)} canCreate={order.status === 'confirmed' && Boolean(can.createInvoice)} />
                        ) : documentableStatus && can.createInvoice && (
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-field border border-line p-4">
                                <p className="text-sm text-ink-muted">{documents.invoiceQuantities?.some((row) => Number(row.delivered) > 0) ? t('cp4.nothing') : t('cp4.notDeliveredYet')}</p>
                                {documents.invoicingModes.consolidated && order.customer_id && (
                                    <Link href={`/customers/${order.customer_id}/consolidated-invoice`} className="text-sm font-medium underline">{t('cp4.consolidate')}</Link>
                                )}
                            </div>
                        )}
                    </div>
                )}
                {documents.invoices.length > 0 && (
                    <ul className="mt-4 divide-y divide-line border-t border-line text-sm">
                        {documents.invoices.map((invoice) => {
                            const isPreviousCommercialState = currentRevision !== null
                                && invoice.sales_order_revision_id !== currentRevision.id
                                && invoice.status === 'issued';
                            const isPreCompletionVersion = invoiceStaleAfterCompletion
                                && invoice.status === 'issued'
                                && invoice.sales_order_addendum_id !== addenda.at(-1)?.id;
                            const isCurrentRevisionDraft = currentRevision !== null
                                && invoice.sales_order_revision_id === currentRevision.id
                                && invoice.status === 'draft';

                            return (
                                <li key={invoice.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Link href={`/invoices/${invoice.id}`} className="font-medium text-ink underline">
                                                {invoice.invoice_number ? <>{t('orders.show.invoice')} <bdi>{invoice.invoice_number}</bdi></> : t('orders.show.draftInvoice')}
                                            </Link>
                                            <DocBadge tone={invoiceStatusTone(invoice.status)}>{label(invoiceStatusLabel, invoice.status)}</DocBadge>
                                        </div>
                                        <p className="mt-1 text-xs font-medium text-ink-muted">{t('orders.show.version')} {invoice.version}</p>
                                        {(isPreviousCommercialState || isPreCompletionVersion) && <p className="mt-1 text-xs text-warning">{t('orders.show.completedAfterInvoice')}</p>}
                                        {invoice.status === 'issued' && !isPreviousCommercialState && !isPreCompletionVersion && <p className="mt-1 text-xs text-ink-muted">{t('orders.show.currentInvoice')}</p>}
                                        {isCurrentRevisionDraft && <p className="mt-1 text-xs text-ink-muted">{t('orders.show.reviewInvoiceBeforeIssue')}</p>}
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <span className="tabular-nums text-ink-muted">{formatMoney(invoice.total_incl_tax, order.currency_code)}</span>
                                        <Link href={`/invoices/${invoice.id}`} className="inline-flex min-h-9 items-center rounded-field border border-line-strong bg-surface px-3 text-ink hover:bg-raised">
                                            {invoice.status === 'draft' ? t('common.continue') : t('common.view')}
                                        </Link>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </section>

            </div>
            <div hidden={tab !== 'finance'}>
            {/* Payment history */}
            <section className="mb-6">
                <h2 className="mb-2 text-base font-semibold text-ink">{t('orders.show.paymentHistory')}<SandboxPaymentBadge inline /></h2>
                <div className="surface-card overflow-x-auto">
                    <table className="erp-table min-w-[720px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-4 py-2.5">{t('common.date')}</th>
                                <th className="px-4 py-2.5">{t('orders.show.method')}</th>
                                <th className="px-4 py-2.5">{t('orders.show.account')}</th>
                                <th className="px-4 py-2.5">{t('common.reference')}</th>
                                <th className="num px-4 py-2.5">{t('common.amount')}</th>
                                <th className="px-4 py-2.5">{t('common.status')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line">
                            {payments.map((payment) => (
                                <tr key={payment.id}>
                                    <td className="px-4 py-3 text-ink-muted">{formatDate(payment.payment_date)}</td>
                                    <td className="px-4 py-3">{label(paymentMethodLabel, payment.method)}</td>
                                    <td className="px-4 py-3 text-ink-muted">{payment.financial_account?.name ?? '—'}</td>
                                    <td className="px-4 py-3 text-ink-muted">
                                        {payment.reference ? `${payment.reference} · ` : ''}
                                        {/* The payment page holds the correction action and its history. */}
                                        <Link href={`/payments/${payment.id}`} className="underline">
                                            <bdi>{payment.payment_number}</bdi>
                                        </Link>
                                    </td>
                                    <td className="num px-4 py-3" dir="ltr">
                                        {formatMoney(payment.allocated_amount, order.currency_code)}
                                    </td>
                                    <td className="px-4 py-3">
                                        <DocBadge tone={payment.status === 'posted' ? 'positive' : 'danger'}>
                                            {label(paymentEntryStatusLabel, payment.status)}
                                        </DocBadge>
                                    </td>
                                </tr>
                            ))}
                            {payments.length === 0 && (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-ink-muted">
                                        {t('orders.show.noPayment')}
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            </section>

            {refunds.length > 0 && (
                <section className="mb-6">
                    <h2 className="mb-2 text-base font-semibold text-ink">{t('orders.show.refundHistory')}</h2>
                    <div className="surface-card overflow-x-auto">
                        <table className="erp-table min-w-[760px] text-sm">
                            <thead>
                                <tr>
                                    <th className="px-4 py-2.5">{t('common.date')}</th>
                                    <th className="px-4 py-2.5">{t('orders.show.refund')}</th>
                                    <th className="px-4 py-2.5">{t('orders.show.originalPayment')}</th>
                                    <th className="px-4 py-2.5">{t('orders.show.methodAccount')}</th>
                                    <th className="px-4 py-2.5">{t('common.reason')}</th>
                                    <th className="num px-4 py-2.5">{t('orders.show.outflow')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line">
                                {refunds.map((refund) => (
                                    <tr key={refund.id}>
                                        <td className="px-4 py-3 text-ink-muted">{formatDate(refund.refund_date)}</td>
                                        <td className="px-4 py-3 font-medium text-ink">{refund.refund_number}</td>
                                        <td className="px-4 py-3 text-ink-muted">{refund.original_payment.payment_number}</td>
                                        <td className="px-4 py-3 text-ink-muted">{label(paymentMethodLabel, refund.method)} · {refund.financial_account.name}</td>
                                        <td className="px-4 py-3 text-ink-muted">{refund.reason}</td>
                                        <td className="num px-4 py-3 font-medium text-danger" dir="ltr">− {formatMoney(refund.amount, order.currency_code)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {/* Record payment (kept, secondary) */}
            {can.recordPayment && order.status === 'confirmed' && paymentSummary.remaining !== '0.0000' && (
                <details className="group mb-6 surface-card p-5">
                    {/* Native disclosure kept; styled as a visible secondary action with the balance next to it. */}
                    <summary className="flex cursor-pointer list-none flex-wrap items-center gap-3 [&::-webkit-details-marker]:hidden">
                        <span className="inline-flex min-h-10 items-center gap-2 rounded-field border border-line-strong bg-surface px-4 text-sm font-semibold text-ink shadow-xs transition-soft hover:bg-sage group-open:bg-sage">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" className="transition-transform group-open:rotate-45"><path d="M12 5v14M5 12h14" /></svg>
                            {t('orders.show.recordPayment')}
                        </span>
                        <span className="text-sm text-ink-muted">
                            {t('orders.show.remaining')} : <strong className="metric-value text-warning">{formatMoney(paymentSummary.remaining, order.currency_code)}</strong>
                        </span>
                    </summary>
                    <form onSubmit={recordPayments} className="mt-4 space-y-3">
                        {paymentForm.data.payments.map((entry, index) => (
                            <div key={index} className="grid gap-3 rounded-field bg-raised p-4 md:grid-cols-6">
                                <label className="text-sm">
                                    {t('orders.show.method')}
                                    <select
                                        value={entry.method}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'payments',
                                                paymentForm.data.payments.map((row, position) => (position === index ? withMethod(row, e.target.value, financialAccounts) : row)),
                                            )
                                        }
                                        aria-invalid={paymentAttempted && paymentProblems.some((p) => p.index === index && p.field === 'method') ? true : undefined}
                                        className="control-select mt-1"
                                    >
                                        <option value="">{t('payfix.method')}</option>
                                        <option value="cash">{t('paymentMethods.cash')}</option>
                                        <option value="card">{t('paymentMethods.card')}</option>
                                        <option value="bank_transfer">{t('paymentMethods.bank_transfer')}</option>
                                        <option value="cheque">{t('paymentMethods.cheque')}</option>
                                    </select>
                                </label>
                                <label className="text-sm md:col-span-2">
                                    {t('orders.show.account')}
                                    <select
                                        value={entry.financial_account_id}
                                        onChange={(e) => setEntry(index, 'financial_account_id', e.target.value)}
                                        aria-invalid={paymentAttempted && paymentProblems.some((p) => p.index === index && p.field === 'account') ? true : undefined}
                                        className="control-select mt-1"
                                    >
                                        <option value="">{t('common.choose')}</option>
                                        {accountsFor(entry.method, financialAccounts).map((account) => (
                                            <option key={account.id} value={account.id}>
                                                {account.code} · {account.name}
                                            </option>
                                        ))}
                                    </select>
                                    {entry.method && financialAccounts.length > 0 && accountsFor(entry.method, financialAccounts).length === 0 && (
                                        <span className="mt-1 block text-xs text-warning">{t('orders.show.noCompatibleAccount')}</span>
                                    )}
                                </label>
                                <label className="text-sm">
                                    {t('common.amount')}
                                    <input
                                        required
                                        inputMode="decimal"
                                        value={entry.amount}
                                        onChange={(e) => setEntry(index, 'amount', e.target.value)}
                                        className="control-input mt-1"
                                    />
                                </label>
                                <label className="text-sm">
                                    {t('common.date')}
                                    <DatePicker required disabled={!can.backdatePayment} value={entry.payment_date} onChange={(value) => setEntry(index, 'payment_date', value)} />
                                </label>
                                <label className="text-sm">
                                    {t('common.reference')}
                                    <input
                                        maxLength={255}
                                        value={entry.reference}
                                        onChange={(e) => setEntry(index, 'reference', e.target.value)}
                                        className="control-input mt-1"
                                    />
                                </label>
                                {paymentForm.data.payments.length > 1 && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            paymentForm.setData(
                                                'payments',
                                                paymentForm.data.payments.filter((_, position) => position !== index),
                                            )
                                        }
                                        className="text-start text-sm text-danger"
                                    >
                                        {t('common.remove')}
                                    </button>
                                )}
                            </div>
                        ))}
                        <div aria-live="assertive">
                            {paymentAttempted &&
                                [...new Set(paymentProblems.map((problem) => (problem.field === 'method' ? t('payfix.selectMethod') : t('payfix.entryAccount').replace('{number}', String(problem.index + 1)))))].map((message) => (
                                    <p key={message} className="text-sm text-danger">{message}</p>
                                ))}
                        </div>
                        {Object.values(paymentForm.errors).map(
                            (error) => error && <p key={error} className="text-sm text-danger">{error}</p>,
                        )}
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={() => paymentForm.setData('payments', [...paymentForm.data.payments, blankPayment(businessToday)])}
                                className="rounded-field border border-line-strong px-4 py-2 text-sm"
                            >
                                {t('orders.show.addMethod')}
                            </button>
                            <Button
                                type="submit"
                                loading={paymentForm.processing}
                                loadingText={t('common.saving')}
                                disabled={financialAccounts.length === 0}
                            >
                                {t('common.save')}
                            </Button>
                        </div>
                        {financialAccounts.length === 0 && (
                            <p className="text-sm text-warning">
                                {t('orders.show.createAccountFirst')}
                            </p>
                        )}
                    </form>
                </details>
            )}

            </div>
            <div hidden={tab !== 'documents'}>
            {/* Delivery notes */}
            {(documents.deliveryNotes.length > 0 || canCreateDeliveryNoteForOrder) && (
                <section className="mb-6 surface-card p-5">
                    <h2 className="text-base font-semibold text-ink">{t('orders.show.deliveryNotes')}</h2>
                    <ul className="mt-2 space-y-1 text-sm">
                        {documents.deliveryNotes.map((note) => (
                            <li key={note.id}>
                                <Link href={`/delivery-notes/${note.id}`} className="text-ink underline">
                                    {note.delivery_note_number ?? t('common.draft')}
                                </Link>{' '}
                                <span className="text-ink-muted">· {label(deliveryNoteStatusLabel, note.status)}</span>
                            </li>
                        ))}
                        {documents.deliveryNotes.length === 0 && <li className="text-ink-muted">{t('orders.show.noDeliveryNote')}</li>}
                    </ul>
                    {documents.partialDeliveryNotes && documents.deliveryQuantities && documents.deliveryQuantities.length > 0 && (
                        <div className="mt-4"><DeliveryQuantities rows={documents.deliveryQuantities} /></div>
                    )}
                </section>
            )}

            </div>
            <div hidden={tab !== 'articles'}>
            {order.notes && (
                <section className="mb-6 surface-card p-5">
                    <h2 className="text-base font-semibold text-ink">{t('common.notes')}</h2>
                    <p className="mt-2 whitespace-pre-line text-sm text-ink-muted">{order.notes}</p>
                </section>
            )}
            </div>
            <div hidden={tab !== 'history'}>
                {tab === 'history' && <ActivityTimeline subject="sales_order" id={order.id} />}
            </div>

            </div>
            </div>

            {/* Danger zone */}
            {can.cancel && order.status !== 'cancelled' && order.fulfillment_status === 'unfulfilled' && (
                <div className="mt-8 border-t border-line pt-4">
                    <Button variant="danger" onClick={() => setConfirmCancel(true)}>
                        {t('orders.show.cancelOrder')}
                    </Button>
                    <Dialog
                        open={confirmCancel}
                        onClose={() => setConfirmCancel(false)}
                        dismissible={!cancellation.processing}
                        danger
                        size="md"
                        title={t('orders.show.cancelOrder')}
                        description={`${t('orders.show.order')} ${order.order_number} · ${t('common.total')} ${formatMoney(order.total_incl_tax, order.currency_code)} · ${t('orders.show.deliveryState')} : ${label(fulfillmentLabel, order.fulfillment_status)}`}
                    >
                        <form onSubmit={cancel} className="space-y-4 p-4 sm:p-6">
                            {paymentSummary.collected !== '0.0000' && (
                                <div className="rounded-field border border-warning/30 bg-warning-soft p-3 text-sm text-ink">
                                    <p>{t('orders.show.collectedAmount')} : <strong>{formatMoney(paymentSummary.collected, order.currency_code)}</strong></p>
                                    <p>{t('orders.show.refundAmount')} : <strong>{formatMoney(paymentSummary.net, order.currency_code)}</strong></p>
                                    <p className="mt-1 text-xs text-ink-muted">{t('orders.show.refundHelp')}</p>
                                </div>
                            )}
                            <label htmlFor="cancellation-reason" className="block text-sm font-medium text-ink">{t('orders.show.cancellationReason')}</label>
                            <textarea
                                id="cancellation-reason"
                                required
                                data-autofocus
                                value={cancellation.data.reason}
                                onChange={(e) => cancellation.setData('reason', e.target.value)}
                                placeholder={t('orders.show.cancellationPlaceholder')}
                                aria-invalid={cancellation.errors.reason ? true : undefined}
                                className="control-base min-h-24 px-3 py-2 text-sm"
                            />
                            {cancellation.errors.reason && <p className="text-sm text-danger">{cancellation.errors.reason}</p>}
                            {(cancellation.errors as Record<string, string>).order && <p className="text-sm text-danger">{(cancellation.errors as Record<string, string>).order}</p>}
                            <div className="flex flex-wrap justify-end gap-2">
                                <Button type="button" variant="secondary" onClick={() => setConfirmCancel(false)} disabled={cancellation.processing}>
                                    {t('common.back')}
                                </Button>
                                <Button type="submit" variant="danger-solid" loading={cancellation.processing} loadingText={t('orders.show.cancelling')}>
                                    {paymentSummary.net !== '0.0000' ? t('orders.show.cancelAndRefund') : t('orders.show.confirmCancellation')}
                                </Button>
                            </div>
                        </form>
                    </Dialog>
                </div>
            )}
        </SalesLayout>
    );
}

/** Stacked label/value — for compact metric grids where a side-by-side Row would wrap. */
function Stat({ term, value }: { term: string; value: string }) {
    return (
        <div className="min-w-0">
            <dt className="text-[13px] text-ink-muted">{term}</dt>
            <dd className="metric-value mt-0.5 font-semibold text-ink">{value}</dd>
        </div>
    );
}

function Row({ term, value }: { term: string; value: string }) {
    return (
        <div className="flex justify-between text-ink-muted">
            <dt>{term}</dt>
            <dd className="tabular-nums text-ink">{value}</dd>
        </div>
    );
}

const PROC_STATUS_CLASS: Record<string, string> = {
    pending_supplier: 'bg-warning-soft text-warning',
    supplier_confirmed: 'bg-info-soft text-info',
    ordered: 'bg-accent-soft text-accent',
    partially_received: 'bg-warning-soft text-warning',
    received: 'bg-success-soft text-success',
    completed: 'bg-success-soft text-success',
    cancelled: 'bg-sage text-ink-muted',
    unavailable: 'bg-danger-soft text-danger',
};

function OutOfStockArticlePanel({ order, canReport }: { order: Order; canReport: boolean }) {
    const { t } = useI18n();
    const unresolvedLines = order.lines.filter((l) => l.line_type === 'custom' && l.product_variant_id === null);
    if (unresolvedLines.length === 0) return null;

    const flag = (lineId: number) => router.post(`/sales/orders/${order.id}/out-of-stock-articles`, { sales_order_line_id: lineId }, { preserveScroll: true });

    return (
        <section className="mb-6 surface-card p-5">
            <h2 className="text-base font-semibold text-ink">{t('orders.show.outOfCatalog')}</h2>
            <ul className="mt-3 space-y-2">
                {unresolvedLines.map((line) => (
                    <li key={line.id} className="rounded-field border border-line p-3 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="font-medium text-ink">
                                {line.product_name} · {formatQuantity(line.quantity)} u.
                            </span>
                            {line.out_of_stock_article ? (
                                <span
                                    className={`rounded-full px-2.5 py-1 text-xs font-medium ${
                                        line.out_of_stock_article.status === 'resolved'
                                            ? 'bg-success-soft text-success'
                                            : 'bg-warning-soft text-warning'
                                    }`}
                                >
                                    {line.out_of_stock_article.status === 'resolved' ? t('common.resolved') : t('orders.show.reportedPending')}
                                </span>
                            ) : canReport ? (
                                <button
                                    type="button"
                                    onClick={() => flag(line.id)}
                                    className="rounded-field bg-primary px-3 py-1.5 text-xs font-medium text-primary-fg hover:bg-primary-hover"
                                >
                                    {t('orders.show.reportForCatalog')}
                                </button>
                            ) : null}
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function ProcurementPanel({ order, data }: { order: Order; data: ProcurementData }) {
    const { t } = useI18n();
    const [addLine, setAddLine] = useState<number | null>(null);
    const toProcureLines = data.lines.filter((l) => Number(l.to_procure) > 0);
    if (data.rows.length === 0 && toProcureLines.length === 0 && !data.awaiting) return null;

    return (
        <section className="mb-6 surface-card p-5">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold text-ink">{t('orders.show.supplierProcurement')}</h2>
                {data.awaiting && (
                    <span className="rounded-full bg-warning-soft px-2.5 py-1 text-xs font-medium text-warning">
                        {t('orders.show.toProcureSupplier')}
                    </span>
                )}
            </div>

            {/* Draft coverage breakdown + raise action */}
            {order.status === 'draft' && data.can.manage && toProcureLines.length > 0 && (
                <div className="mt-3 space-y-2">
                    {data.suppliers.length === 0 && (
                        <p className="rounded-field bg-warning-soft/50 px-3 py-2 text-xs text-warning">
                            {t('orders.show.noActiveSupplier')}
                        </p>
                    )}
                    {toProcureLines.map((line) => (
                        <div key={line.id} className="rounded-field border border-line bg-raised p-3 text-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="font-medium text-ink">{line.product}</span>
                                <span className="text-xs text-ink-muted">
                                    {t('orders.show.requested')} {formatQuantity(line.requested)} · {t('orders.show.companyStock')} {formatQuantity(line.company_available)} ·
                                    {t('orders.show.toReplenish')} <strong className="text-ink">{formatQuantity(line.to_procure)}</strong>
                                </span>
                            </div>
                            {data.suppliers.length > 0 &&
                                (addLine === line.id ? (
                                    <RaiseProcurementForm
                                        orderId={order.id}
                                        line={line}
                                        suppliers={data.suppliers}
                                        onDone={() => setAddLine(null)}
                                    />
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => setAddLine(line.id)}
                                        className="mt-2 rounded-field bg-primary px-3 py-1.5 text-xs font-medium text-primary-fg hover:bg-primary-hover"
                                    >
                                        {t('orders.show.procureFromSupplier')}
                                    </button>
                                ))}
                        </div>
                    ))}
                </div>
            )}

            {/* Existing procurement rows */}
            {data.rows.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {data.rows.map((row) => (
                        <li key={row.id} className="rounded-field border border-line p-3 text-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <span className="font-medium text-ink">{row.procurement_number}</span>{' '}
                                    <span className="text-ink-muted">
                                        · {row.product} · {formatQuantity(row.quantity)} u.
                                    </span>
                                </div>
                                <span
                                    className={`rounded-full px-2.5 py-1 text-xs font-medium ${
                                        PROC_STATUS_CLASS[row.status] ?? 'bg-sage text-ink-muted'
                                    }`}
                                >
                                    {t((`orders.show.procurementStatus.${row.status}`) as Parameters<typeof t>[0])}
                                </span>
                            </div>
                            <div className="mt-1 text-xs text-ink-muted">
                                {row.supplier?.name ?? '—'}
                                {row.supplier_reference ? ` · ${t('orders.show.refShort')} ${row.supplier_reference}` : ''}
                                {row.expected_at ? ` · ${t('orders.show.estimatedReceipt')} ${formatDate(row.expected_at)}` : ''}
                                {row.ordered_at ? ` · ${t('orders.show.ordered')} ${formatDate(row.ordered_at)}` : ''}
                                {row.received_at
                                    ? ` · ${t('orders.show.received')} ${formatDate(row.received_at)} ${t('orders.show.at')} ${row.receiving_warehouse?.name ?? '—'}`
                                    : ''}
                            </div>
                            {row.transfer_request && (
                                <p className="mt-1 text-xs text-ink-faint">
                                    {t('orders.show.internalTransfer')}{' '}
                                    <Link
                                        href={`/inventory/transfer-requests/${row.transfer_request.id}`}
                                        className="underline"
                                    >
                                        {row.transfer_request.request_number}
                                    </Link>{' '}
                                    {t('orders.show.toShowroom')}
                                </p>
                            )}
                            {row.cancellation_reason && (
                                <p className="mt-1 text-xs text-ink-faint">{t('common.reason')} : {row.cancellation_reason}</p>
                            )}
                            <ProcurementRowActions row={row} data={data} />
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function RaiseProcurementForm({
    orderId,
    line,
    suppliers,
    onDone,
}: {
    orderId: number;
    line: ProcurementLine;
    suppliers: { id: number; name: string }[];
    onDone: () => void;
}) {
    const { t } = useI18n();
    const form = useForm({
        sales_order_line_id: line.id,
        supplier_id: suppliers[0]?.id ?? 0,
        quantity: line.to_procure,
        supplier_reference: '',
        expected_at: '',
        notes: '',
    });
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`/sales/orders/${orderId}/procurements`, { preserveScroll: true, onSuccess: onDone });
            }}
            className="mt-2 grid gap-2 sm:grid-cols-2"
        >
            <label className="text-xs">
                {t('common.supplier')}
                <select
                    value={form.data.supplier_id}
                    onChange={(e) => form.setData('supplier_id', Number(e.target.value))}
                    className="control-select mt-1 w-full"
                >
                    {suppliers.map((s) => (
                        <option key={s.id} value={s.id}>
                            {s.name}
                        </option>
                    ))}
                </select>
            </label>
            <label className="text-xs">
                {t('common.quantity')}
                <input
                    inputMode="decimal"
                    value={form.data.quantity}
                    onChange={(e) => form.setData('quantity', e.target.value)}
                    className="control-input mt-1 w-full"
                />
            </label>
            <label className="text-xs">
                {t('orders.show.supplierReferenceOptional')}
                <input
                    value={form.data.supplier_reference}
                    onChange={(e) => form.setData('supplier_reference', e.target.value)}
                    className="control-input mt-1 w-full"
                />
            </label>
            <label className="text-xs">
                {t('orders.show.estimatedReceiptOptional')}
                <DatePicker value={form.data.expected_at} onChange={(value) => form.setData('expected_at', value)} />
            </label>
            {Object.values(form.errors).map((err) => err && <p key={err} className="text-xs text-danger sm:col-span-2">{err}</p>)}
            <div className="flex gap-2 sm:col-span-2">
                <button
                    type="submit"
                    disabled={form.processing}
                    className="rounded-field bg-primary px-3 py-1.5 text-xs font-medium text-primary-fg hover:bg-primary-hover disabled:opacity-50"
                >
                    {t('orders.show.createProcurement')}
                </button>
                <button type="button" onClick={onDone} className="rounded-field px-3 py-1.5 text-xs text-ink-muted">
                    {t('common.cancel')}
                </button>
            </div>
        </form>
    );
}

function ProcurementRowActions({ row, data }: { row: ProcurementRow; data: ProcurementData }) {
    const { t } = useI18n();
    const [open, setOpen] = useState<'supplier' | 'cancel' | null>(null);
    const supplierForm = useForm({ supplier_id: data.suppliers[0]?.id ?? 0 });
    const cancelForm = useForm({ reason: '', acknowledge_ordered: false });
    const done = { preserveScroll: true, onSuccess: () => setOpen(null) };

    const canManage = data.can.manage;
    const isEditable = row.status === 'pending_supplier' || row.status === 'supplier_confirmed';

    if (row.status === 'cancelled' || row.status === 'unavailable' || row.status === 'received' || row.status === 'completed') {
        return null;
    }

    return (
        <div className="mt-2 flex flex-wrap gap-2">
            {/* Ordering and receipt go through the purchase order (Approvisionnement card → « Créer la commande fournisseur », then the purchase order page). */}
            {canManage && isEditable && data.suppliers.length > 0 && (
                <ActionButton onClick={() => setOpen(open === 'supplier' ? null : 'supplier')}>{t('orders.show.changeSupplier')}</ActionButton>
            )}
            {canManage && (row.status === 'pending_supplier' || row.status === 'supplier_confirmed' || row.status === 'ordered') && (
                <ActionButton onClick={() => setOpen(open === 'cancel' ? null : 'cancel')} danger>
                    {t('common.cancel')}
                </ActionButton>
            )}

            {open === 'supplier' && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        supplierForm.patch(`/procurement/${row.id}/supplier`, done);
                    }}
                    className="mt-1 w-full grid gap-2 rounded-field bg-raised p-3 sm:grid-cols-2"
                >
                    <label className="text-xs">
                        {t('orders.show.newSupplier')}
                        <select
                            value={supplierForm.data.supplier_id}
                            onChange={(e) => supplierForm.setData('supplier_id', Number(e.target.value))}
                            className="control-select mt-1 w-full"
                        >
                            {data.suppliers.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <FormErrors errors={supplierForm.errors} />
                    <SubmitRow processing={supplierForm.processing} onCancel={() => setOpen(null)} label={t('common.replace')} />
                </form>
            )}

            {open === 'cancel' && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        cancelForm.post(`/procurement/${row.id}/cancel`, done);
                    }}
                    className="mt-1 w-full grid gap-2 rounded-field bg-danger-soft/40 p-3"
                >
                    <label className="text-xs">
                        {t('common.reason')}
                        <input
                            value={cancelForm.data.reason}
                            onChange={(e) => cancelForm.setData('reason', e.target.value)}
                            className="control-input mt-1 w-full"
                        />
                    </label>
                    {row.status === 'ordered' && (
                        <label className="flex items-center gap-2 text-xs text-danger">
                            <input
                                type="checkbox"
                                checked={cancelForm.data.acknowledge_ordered}
                                onChange={(e) => cancelForm.setData('acknowledge_ordered', e.target.checked)}
                            />
                            {t('orders.show.confirmAbandonSupplierOrder')}
                        </label>
                    )}
                    <FormErrors errors={cancelForm.errors} />
                    <SubmitRow processing={cancelForm.processing} onCancel={() => setOpen(null)} label={t('orders.show.cancelProcurement')} danger />
                </form>
            )}
        </div>
    );
}

function ActionButton({ children, onClick, primary, danger }: { children: ReactNode; onClick: () => void; primary?: boolean; danger?: boolean }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={`rounded-field px-3 py-1.5 text-xs font-medium ${
                primary
                    ? 'bg-primary text-primary-fg hover:bg-primary-hover'
                    : danger
                      ? 'border border-danger/40 text-danger hover:bg-danger-soft'
                      : 'border border-line-strong text-ink hover:bg-raised'
            }`}
        >
            {children}
        </button>
    );
}

function FormErrors({ errors }: { errors: Partial<Record<string, string>> }) {
    const list = Object.values(errors).filter(Boolean) as string[];
    if (list.length === 0) return null;
    return (
        <div className="sm:col-span-2">
            {list.map((err) => (
                <p key={err} className="text-xs text-danger">
                    {err}
                </p>
            ))}
        </div>
    );
}

function SubmitRow({ processing, onCancel, label, danger }: { processing: boolean; onCancel: () => void; label: string; danger?: boolean }) {
    const { t } = useI18n();
    return (
        <div className="flex gap-2 sm:col-span-2">
            <button
                type="submit"
                disabled={processing}
                className={`rounded-field px-3 py-1.5 text-xs font-medium text-primary-fg disabled:opacity-50 ${
                    danger ? 'bg-danger hover:bg-danger/90' : 'bg-primary hover:bg-primary-hover'
                }`}
            >
                {label}
            </button>
            <button type="button" onClick={onCancel} className="rounded-field px-3 py-1.5 text-xs text-ink-muted">
                {t('common.close')}
            </button>
        </div>
    );
}
