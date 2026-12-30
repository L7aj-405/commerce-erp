import { invoicePolicyRefusalText } from '@/utils/invoicePolicyRefusal';
import type { InvoicePolicyRefusal } from '@/utils/invoicePolicyRefusal';
import DatePicker from '@/components/ui/DatePicker';
import { Dialog } from '@/components/ui/Dialog';
import DocBadge from '@/components/ui/DocBadge';
import SandboxDocumentBadge from '@/components/SandboxDocumentBadge';
import CustomerIdentificationNotice from '@/components/customers/CustomerIdentificationNotice';
import type { CustomerAssignment } from '@/components/customers/assignment';
import { Button, ButtonLink } from '@/components/ui/Button';
import SendDocumentEmailModal from '@/components/documents/SendDocumentEmailModal';
import SourcedInvoiceSettlement from '@/components/documents/SourcedInvoiceSettlement';
import type { SourcedInvoiceInfo } from '@/components/documents/SourcedInvoiceSettlement';
import StampDocumentAction from '@/components/documents/StampDocumentAction';
import ActivityTimeline from '@/components/timeline/ActivityTimeline';
import { useI18n } from '@/i18n';
import SalesLayout from '@/layouts/SalesLayout';
import { formatDate, formatDateTime, formatMoney, formatQuantity } from '@/utils/format';
import { invoiceStatusLabel, invoiceStatusTone, label } from '@/utils/labels';
import { whatsappLink, type WhatsAppDestination } from '@/utils/whatsapp';
import { carryFinanceReturn, safeFinanceReturn } from '@/utils/financeReturn';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';

type Line = {
    id: number;
    product_variant_id: number | null;
    description: string;
    product_name: string | null;
    variant_name: string | null;
    sku: string | null;
    reference: string | null;
    unit_label: string | null;
    quantity: string;
    unit_price_excl_tax: string;
    discount_type: 'none' | 'fixed' | 'percentage';
    discount_value: string;
    subtotal_excl_tax: string;
    discount_amount: string;
    taxable_amount: string;
    tax_name: string | null;
    tax_rate: string;
    tax_amount: string;
    total_incl_tax: string;
};
type TotalsSnapshot = {
    subtotal_excl_tax: string;
    discount_total: string;
    tax_total: string;
    total_incl_tax: string;
};
type CorrectionComparison = {
    original: TotalsSnapshot;
    correction: TotalsSnapshot;
    delta_incl_tax: string;
};
type Seller = {
    legal_name?: string;
    trade_name?: string;
    address?: string;
    phone?: string;
    fax?: string;
    email?: string;
    tax_identifier?: string;
};
type Invoice = {
    sandbox_id?: number | null;
    id: number;
    invoice_number: string | null;
    version: number;
    status: string;
    invoice_date: string;
    /** W4.4: business-local due date stamped at issue. */
    due_date: string | null;
    customer_name: string | null;
    customer_company: string | null;
    customer_email: string | null;
    customer_phone: string | null;
    customer_tax_identifier: string | null;
    billing_address: string | null;
    representative_name: string | null;
    payment_method_summary: string | null;
    notes: string | null;
    subtotal_excl_tax: string;
    discount_total: string;
    tax_total: string;
    total_incl_tax: string;
    currency_code: string;
    issued_at: string | null;
    cancellation_reason: string | null;
    correction_reason: string | null;
    seller_snapshot: Seller | null;
    store: { name: string; code: string };
    sales_order: { id: number; order_number: string };
    lines: Line[];
    issued_by: { name: string } | null;
};
type Sharing = {
    pdfUrl: string;
    email: string | null;
    phone: string | null;
    whatsappDestination: WhatsAppDestination;
    whatsappMessage: string;
    defaultSubject: string;
    attachmentName: string;
};
type HistoryEntry = {
    id: number;
    invoice_number: string | null;
    version: number;
    status: string;
    issued_at: string | null;
    reason: string | null;
    is_current: boolean;
};
type Props = {
    invoice: Invoice;
    /** Set while the source order is "Client comptoir". */
    customerAssignment: CustomerAssignment | null;
    invoiceIdentified: boolean;
    /** The customer fields of this draft cannot name someone: identification is required for that. */
    identityLocked: boolean;
    /** Set when a payment was corrected after this invoice was issued and its printed method is now wrong. */
    paymentReview: { recorded: string | null; current: string | null; can_correct_order: boolean } | null;
    hasDiscount: boolean;
    accentColor: string;
    previewUrl: string;
    isCorrection: boolean;
    isReplacement: boolean;
    correctionComparison: CorrectionComparison | null;
    history: HistoryEntry[];
    isCurrentVersion: boolean;
    currentVersion: HistoryEntry | null;
    orderExpandedAfterInvoice: boolean;
    relatedOrderPaymentSummary: { paid: string; collected: string; refunded: string; net: string; remaining: string; status: string };
    sourced?: SourcedInvoiceInfo | null;
    issueBlockedReason: string | null;
    issuePolicyBlock: string | null;
    issuePolicyRefusal?: InvoicePolicyRefusal | null;
    /** UAT-FIX-01: every source order that does not meet its own invoicing condition (a consolidated draft names each). */
    issuePolicyRefusals?: { order_id: number; order_number: string | null; refusal: InvoicePolicyRefusal; message: string }[];
    creditNotes: { id: number; credit_note_number: string; credit_note_date: string; total_incl_tax: string }[];
    creditSummary: { credited: string; pending: string; net: string; receivable: string; refund_obligation: string; state: 'none' | 'partial' | 'full' };
    sharing: Sharing | null;
    mailConfigured: boolean;
    stamp: { applied: boolean; appliedAt: string | null; unavailable: boolean };
    can: {
        updateDraft: boolean;
        issue: boolean;
        backdate: boolean;
        email: boolean;
        configureMail: boolean;
        stamp: boolean;
        viewOrder: boolean;
        recordPayment: boolean;
    };
};

export default function InvoiceShow({
    invoice,
    customerAssignment,
    invoiceIdentified,
    identityLocked,
    paymentReview,
    hasDiscount,
    accentColor,
    previewUrl,
    isCorrection,
    isReplacement,
    correctionComparison,
    history,
    isCurrentVersion,
    currentVersion,
    orderExpandedAfterInvoice,
    relatedOrderPaymentSummary,
    sourced = null,
    issueBlockedReason,
    issuePolicyBlock,
    issuePolicyRefusal,
    issuePolicyRefusals = [],
    creditNotes,
    creditSummary,
    sharing,
    mailConfigured,
    stamp,
    can,
}: Props) {
    const { direction, t } = useI18n();
    const isDraft = invoice.status === 'draft';
    const isIssued = invoice.status === 'issued';
    const isSuperseded = invoice.status === 'superseded';
    const currency = invoice.currency_code;
    const seller = invoice.seller_snapshot ?? {};
    const [confirmCancel, setConfirmCancel] = useState(false);
    const previousVersion = history.find((entry) => entry.version === invoice.version - 1) ?? null;

    const form = useForm({
        invoice_date: invoice.invoice_date.slice(0, 10),
        customer_name: invoice.customer_name ?? '',
        customer_company: invoice.customer_company ?? '',
        customer_email: invoice.customer_email ?? '',
        customer_phone: invoice.customer_phone ?? '',
        customer_tax_identifier: invoice.customer_tax_identifier ?? '',
        billing_address: invoice.billing_address ?? '',
        representative_name: invoice.representative_name ?? '',
        payment_method_summary: invoice.payment_method_summary ?? '',
        notes: invoice.notes ?? '',
    });
    const issueForm = useForm({});
    const cancellation = useForm({ reason: '' });
    // CP-02: the server decides (customer policy, deposit, timing); never a client-side "remaining > 0" rule.
    const issueBlockedByPayment = isDraft && Boolean(issuePolicyBlock);
    // UAT-FIX-01: a consolidated draft is blocked by ANY of its orders; each failing order is named with its own condition.
    const multiOrderPolicy = (sourced?.orders?.length ?? 0) > 1 && issuePolicyRefusals.length > 0;
    // A locked field stays editable while it still holds text, so an older draft can be cleared.
    const locked = (field: 'customer_name' | 'customer_company' | 'customer_tax_identifier' | 'customer_email' | 'customer_phone' | 'billing_address') =>
        identityLocked && !invoice[field];
    const officialUnlinked = !isDraft && !invoiceIdentified && Boolean(invoice.customer_name || invoice.customer_company);

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.patch(`/invoices/${invoice.id}`, { preserveScroll: true });
    };
    // UAT-FIX-03 FIX-08: a policy refusal returned by the issue POST is worded like the panel, not as the raw server sentence.
    const issueErrorText = (error: string) => {
        const refused = issuePolicyRefusals.find((r) => error.endsWith(r.message));
        if (!refused) return error;
        const text = invoicePolicyRefusalText(t, refused.refusal, refused.message);
        return multiOrderPolicy ? `${refused.order_number} : ${text}` : text;
    };
    // Recording a payment only answers a payment condition, never a delivery one.
    const paymentRefusal = issuePolicyRefusals.length === 0 || issuePolicyRefusals.some((r) => r.refusal.code === 'after_deposit' || r.refusal.code === 'after_full_payment');
    const [confirmIssue, setConfirmIssue] = useState(false);
    const issue = () => issueForm.post(`/invoices/${invoice.id}/issue`, { preserveScroll: true, onSuccess: () => setConfirmIssue(false) });
    const cancel = (event: FormEvent) => {
        event.preventDefault();
        cancellation.post(`/invoices/${invoice.id}/cancel`, { preserveScroll: true, onSuccess: () => setConfirmCancel(false) });
    };
    const net = (Number(invoice.subtotal_excl_tax) - Number(invoice.discount_total)).toFixed(4);
    // UX-21: the Finance page that opened this document (and its filters) travels to every linked document; one return action (the shell's bar).
    const pageUrl = usePage().url;
    const keep = (href: string) => carryFinanceReturn(href, pageUrl);
    const cameFromFinance = safeFinanceReturn(new URLSearchParams(pageUrl.includes('?') ? pageUrl.slice(pageUrl.indexOf('?') + 1) : '').get('fc_return')) !== null;
    // A deduction never shows "-0,00".
    const deduct = (value: string | number) => (Number(value) === 0 ? formatMoney(0, currency) : `−${formatMoney(value, currency)}`);

    return (
        <SalesLayout>
            <Head title={invoice.invoice_number ?? `${t('invoices.invoice')} ${t('invoices.draft')}`} />

            <div className="mb-6">
                {!cameFromFinance && <ButtonLink href="/invoices" variant="ghost" size="sm" className="-ms-2 mb-1">
                    <svg aria-hidden="true" className="directional-icon rtl:rotate-180" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 6 8 12l6 6" /></svg>
                    {t('invoices.title')}
                </ButtonLink>}
                <div className="flex flex-wrap items-center gap-2">
                    <h1 className="me-1 min-w-0 text-2xl font-semibold tracking-[-0.02em] text-ink [overflow-wrap:anywhere] sm:text-page">
                        {t('invoices.invoice')} <bdi>{invoice.invoice_number ?? t('invoices.draft')}</bdi>
                    </h1>
                    <DocBadge tone={invoiceStatusTone(invoice.status)}>{label(invoiceStatusLabel, invoice.status)}</DocBadge>
                    <SandboxDocumentBadge kind="invoice" sandboxId={invoice.sandbox_id} />
                </div>
                <p className="mt-1 text-sm font-medium text-ink">
                    {t('invoices.version')} {invoice.version} · {isCurrentVersion ? t('invoices.current') : isSuperseded ? t('invoices.replaced') : t('invoices.draft')}
                </p>
                <p className="text-sm text-ink-muted">
                    {t('invoices.order')}{' '}
                    <Link href={keep(`/sales/orders/${invoice.sales_order.id}`)} className="font-medium text-ink underline-offset-2 hover:text-accent hover:underline">
                        <bdi>{invoice.sales_order.order_number}</bdi>
                    </Link>{' '}
                    · {invoice.store.name}
                </p>
            </div>

            {isReplacement && previousVersion && (
                <div className="mb-4 rounded-card border border-line bg-sage/50 px-4 py-2.5 text-sm text-ink">
                    {isDraft ? t('invoices.newVersionOf') : t('invoices.replacesVersion')}{' '}
                    <Link href={keep(`/invoices/${previousVersion.id}`)} className="font-medium underline">
                        {t('invoices.invoice')} <bdi>{previousVersion.invoice_number ?? t('invoices.draft')}</bdi> · V{previousVersion.version}
                    </Link>
                    {invoice.correction_reason && <> — {invoice.correction_reason}</>}
                </div>
            )}

            {isSuperseded && currentVersion && (
                <div className="mb-4 rounded-card border border-warning/30 bg-warning-soft/50 px-4 py-2.5 text-sm text-warning">
                    {t('invoices.supersededNotice')}{' '}
                    <Link href={keep(`/invoices/${currentVersion.id}`)} className="font-medium underline">
                        {t('invoices.viewCurrentVersion')} — V{currentVersion.version}
                    </Link>
                    .
                </div>
            )}

            {orderExpandedAfterInvoice && (
                <div className="mb-4 rounded-card border border-warning/30 bg-warning-soft/50 px-4 py-2.5 text-sm text-ink">
                    <p className="font-medium">{t('invoices.orderCompletedAfter')}</p>
                    <p className="mt-1 text-ink-muted">{t('invoices.historicalVersionHelp')}</p>
                    {can.viewOrder && <Link href={keep(`/sales/orders/${invoice.sales_order.id}`)} className="mt-2 inline-block font-medium underline">{t('invoices.openOrder')}</Link>}
                </div>
            )}

            {paymentReview && (
                <div role="status" className="mb-4 rounded-card border border-warning/30 bg-warning-soft/50 px-4 py-3 text-sm text-ink">
                    <p className="font-semibold">{t('payfix.reviewTitle')}</p>
                    <p className="mt-1">
                        {t('payfix.reviewBody').replace('{recorded}', paymentReview.recorded ?? '—').replace('{current}', paymentReview.current ?? '—')}
                    </p>
                    <p className="mt-1 text-ink-muted">{paymentReview.can_correct_order ? t('payfix.reviewByOrder') : t('payfix.reviewBlocked')}</p>
                </div>
            )}

            {customerAssignment && (isDraft || officialUnlinked) && (
                <section aria-labelledby="invoice-customer-status" className="surface-card mb-4 flex flex-wrap items-center justify-between gap-3 p-4 text-sm">
                    <div className="min-w-0 flex-1 basis-64">
                        <h2 id="invoice-customer-status" className="font-semibold text-ink">
                            {t('common.customer')} : {customerAssignment.current_name ?? t('assign.statusAnonymous')}
                        </h2>
                        <p className="mt-0.5 text-ink-muted">{isDraft ? t('assign.explain') : t('assign.officialUnlinked')}</p>
                    </div>
                    <div className="max-w-xl">
                        <CustomerIdentificationNotice assignment={customerAssignment} source="invoice" invoiceId={invoice.id} />
                    </div>
                </section>
            )}

            <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
                {/* LEFT — document (always rendered as light paper, like the PDF) */}
                <div className="min-w-0 space-y-4">
                    <section className="doc-paper overflow-x-auto rounded-card border border-line bg-surface p-4 sm:p-6">
                        <div className="flex flex-wrap justify-between gap-6">
                            <div className="text-sm">
                                <p className="text-base font-semibold uppercase text-ink">{seller.legal_name ?? '—'}</p>
                                {seller.trade_name && <p className="text-ink-muted">{seller.trade_name}</p>}
                                {seller.address && <p className="text-ink-muted">{seller.address}</p>}
                                {seller.tax_identifier && <p className="text-ink-muted">ICE : {seller.tax_identifier}</p>}
                                {seller.phone && <p className="text-ink-muted">{t('invoices.phoneShort')} : <bdi>{seller.phone}</bdi></p>}
                                {seller.email && <p className="text-ink-muted">{seller.email}</p>}
                            </div>
                            <div className="min-w-52 border p-3 text-sm" style={{ borderColor: accentColor }}>
                                <p className="text-[13px] font-medium" style={{ color: accentColor }}>
                                    Destinataire
                                </p>
                                <p className="font-medium text-ink">
                                    {invoice.customer_company || invoice.customer_name || '—'}
                                </p>
                                {invoice.customer_company && invoice.customer_name && (
                                    <p className="text-ink-muted">{invoice.customer_name}</p>
                                )}
                                {invoice.billing_address && (
                                    <p className="whitespace-pre-line text-ink-muted">{invoice.billing_address}</p>
                                )}
                                {invoice.customer_phone && <p className="text-ink-muted">{t('invoices.phoneShort')} : <bdi>{invoice.customer_phone}</bdi></p>}
                                {invoice.customer_tax_identifier && (
                                    <p className="text-ink-muted">ICE : {invoice.customer_tax_identifier}</p>
                                )}
                            </div>
                        </div>

                        <h2
                            className="my-5 text-center text-2xl font-bold uppercase tracking-[0.15em]"
                            style={{ color: accentColor }}
                        >
                            {t('invoices.invoice')}
                        </h2>

                        <table className="mb-5 w-full border-collapse text-center text-sm">
                            <thead>
                                <tr style={{ background: accentColor }} className="text-white">
                                    <th className="px-2 py-1.5 font-normal">{t('invoices.invoice')} N°</th><th className="px-2 py-1.5 font-normal">{t('invoices.representative')}</th><th className="px-2 py-1.5 font-normal">{t('invoices.paymentTerms')}</th><th className="px-2 py-1.5 font-normal">{t('invoices.date')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr className="font-medium text-ink [&>td]:border [&>td]:border-line [&>td]:px-2 [&>td]:py-1.5">
                                    <td>{invoice.invoice_number ?? t('invoices.draft')}</td>
                                    <td>{invoice.representative_name || '—'}</td>
                                    <td>{invoice.payment_method_summary || '—'}</td>
                                    <td>{formatDate(invoice.invoice_date)}</td>
                                </tr>
                            </tbody>
                        </table>

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[640px] border-collapse text-sm">
                                <thead>
                                    <tr style={{ background: accentColor }} className="text-white [&>th]:px-2 [&>th]:py-2 [&>th]:font-normal">
                                        <th className="text-start">{t('invoices.reference')}</th><th className="text-start">{t('invoices.designation')}</th><th>{t('invoices.presentation')}</th><th className="text-end">{t('invoices.quantity')}</th>
                                        <th className="text-end">{t('invoices.unitPriceExcl')}</th>
                                        <th className="text-end">{t('invoices.lineTotalExcl')}</th>
                                        {hasDiscount && <th className="text-end">{t('invoices.discountExcl')}</th>}<th className="text-end">{t('invoices.totalIncl')}</th>
                                    </tr>
                                </thead>
                                <tbody className="[&>tr>td]:border [&>tr>td]:border-line [&>tr>td]:px-2 [&>tr>td]:py-1.5">
                                    {invoice.lines.map((line) => (
                                        <tr key={line.id}>
                                            <td>{line.reference ?? line.sku ?? '—'}</td>
                                            <td>
                                                <span className="font-medium text-ink">
                                                    {line.product_name ?? line.description}
                                                </span>
                                                {line.variant_name && (
                                                    <span className="block text-xs text-ink-muted">{line.variant_name}</span>
                                                )}
                                            </td>
                                            <td className="text-center">{line.unit_label ?? t('invoices.unit')}</td>
                                            <td className="text-right tabular-nums">{formatQuantity(line.quantity)}</td>
                                            <td className="text-right tabular-nums">
                                                {formatMoney(line.unit_price_excl_tax, currency)}
                                            </td>
                                            <td className="text-right tabular-nums">
                                                {formatMoney(line.taxable_amount, currency)}
                                            </td>
                                            {hasDiscount && (
                                                <td className="text-right tabular-nums">
                                                    {Number(line.discount_amount) > 0
                                                        ? formatMoney(line.discount_amount, currency)
                                                        : '—'}
                                                </td>
                                            )}
                                            <td className="text-right font-medium tabular-nums text-ink">
                                                {formatMoney(line.total_incl_tax, currency)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="mt-4 flex flex-col gap-2 rounded-field border border-line bg-raised/60 p-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                            <p className="text-ink-muted">{t('invoices.linesManagedFromOrder')}</p>
                        </div>

                        <div className="mt-4 ml-auto max-w-xs space-y-1 text-sm">
                            {hasDiscount ? (
                                <>
                                    <SummaryRow term={t('invoices.grossExcl')} value={formatMoney(invoice.subtotal_excl_tax, currency)} />
                                    <SummaryRow term={t('invoices.discountExcl')} value={`- ${formatMoney(invoice.discount_total, currency)}`} />
                                    <SummaryRow term={t('invoices.totalExcl')} value={formatMoney(net, currency)} />
                                </>
                            ) : (
                                <SummaryRow term={t('invoices.totalExcl')} value={formatMoney(invoice.subtotal_excl_tax, currency)} />
                            )}
                            <SummaryRow term={t('invoices.vat')} value={formatMoney(invoice.tax_total, currency)} />
                            <div
                                className="flex justify-between border-t-2 pt-1 text-base font-bold"
                                style={{ borderColor: accentColor, color: accentColor }}
                            >
                                <span>{t('invoices.grandTotalIncl')}</span>
                                <span className="tabular-nums" dir="ltr">{formatMoney(invoice.total_incl_tax, currency)}</span>
                            </div>
                        </div>

                        {isCorrection && correctionComparison && (
                            <CorrectionDeltaBlock
                                comparison={correctionComparison}
                                currency={currency}
                                paid={relatedOrderPaymentSummary.paid}
                            />
                        )}

                        {invoice.notes && (
                            <p className="mt-4 whitespace-pre-line border-t border-line pt-3 text-sm text-ink-muted">
                                {invoice.notes}
                            </p>
                        )}
                    </section>
                    {sourced && <SourcedInvoiceSettlement invoiceId={invoice.id} currency={currency} info={sourced} />}

                    <section className="surface-card p-4 text-sm">
                        <p className="font-medium text-ink">{t('invoices.financialPosition')} <span className="ms-1 rounded-full bg-raised px-2 py-0.5 text-[11px] font-normal text-ink-muted">{t('ux21.doc.operational')}</span></p>
                        <dl className="mt-2 grid gap-1 text-ink-muted sm:grid-cols-2">
                            <SummaryRow term={t('invoices.issuedCredits')} value={deduct(creditSummary.credited)} />
                            <SummaryRow term={t('finance.netBilling')} value={formatMoney(creditSummary.net, currency)} />
                            <SummaryRow term={t('finance.collections.title')} value={formatMoney(relatedOrderPaymentSummary.collected, currency)} />
                            <SummaryRow term={t('finance.refunds')} value={deduct(relatedOrderPaymentSummary.refunded)} />
                            <SummaryRow term={t('invoices.netCollected')} value={formatMoney(relatedOrderPaymentSummary.net, currency)} />
                            <SummaryRow term={t('invoices.remainingReceivable')} value={formatMoney(creditSummary.receivable, currency)} />
                            {invoice.due_date && <SummaryRow term={t('invoices.dueDate')} value={formatDate(invoice.due_date)} />}
                            {Number(creditSummary.pending) > 0 && <SummaryRow term={t('invoices.pendingCredit')} value={`-${formatMoney(creditSummary.pending, currency)}`} />}
                            <SummaryRow term={t('invoices.customerRefundDue')} value={formatMoney(creditSummary.refund_obligation, currency)} />
                        </dl>
                        <p className="mt-2 text-xs text-ink-faint">{t('invoices.creditRefundDistinct')}</p>
                    </section>
                    {creditNotes.length > 0 && (
                        <section className="surface-card p-4 text-sm">
                            <div className="flex justify-between gap-3"><h2 className="font-medium">{t('invoices.credits')}</h2><span className="rounded-full bg-raised px-2 py-1 text-xs">{creditSummary.state === 'full' ? t('invoices.fullCredit') : t('invoices.partialCredit')}</span></div>
                            <div className="mt-2 divide-y divide-line">{creditNotes.map(note => <Link key={note.id} href={keep(`/credit-notes/${note.id}`)} className="flex justify-between py-2"><span>{note.credit_note_number} · {formatDate(note.credit_note_date)}</span><span>-{formatMoney(note.total_incl_tax, currency)}</span></Link>)}</div>
                        </section>
                    )}
                </div>

                {/* RIGHT — status & actions */}
                <aside className="space-y-4 lg:sticky lg:top-[calc(var(--shell-header-h)+0.75rem)] lg:self-start">
                    <section className="surface-card p-5">
                        <dl className="space-y-2 text-sm">
                            {/* UX-21: the total and the status already stand in the document and the title; not repeated here. */}
                            {(isIssued || isSuperseded) && (
                                <div className="flex justify-between">
                                    <dt className="text-ink-muted">{t('invoices.issued')}</dt>
                                    <dd className="text-end text-ink">
                                        {invoice.issued_by?.name ?? '—'}
                                        <br />
                                        {invoice.issued_at ? formatDateTime(invoice.issued_at) : ''}
                                    </dd>
                                </div>
                            )}
                        </dl>

                        <div className="mt-4 flex flex-col gap-2">
                            {isDraft && (
                                <>
                                    <a
                                        href={previewUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex min-h-10 items-center justify-center gap-2 rounded-field border border-line-strong bg-surface px-4 text-sm font-semibold text-ink shadow-xs transition-soft hover:bg-sage"
                                    >
                                        {t('quotations.previewPdf')}
                                    </a>
                                    {can.issue && (
                                        <>
                                            <Button
                                                loading={issueForm.processing}
                                                loadingText={t('common.loading')}
                                                onClick={() => setConfirmIssue(true)}
                                                disabled={issueBlockedByPayment || Boolean(issueBlockedReason)}
                                            >
                                                {isReplacement ? t('invoices.issueReplacement') : t('invoices.issue')}
                                            </Button>
                                            <Dialog
                                                open={confirmIssue}
                                                onClose={() => setConfirmIssue(false)}
                                                dismissible={!issueForm.processing}
                                                size="sm"
                                                title={isReplacement ? t('invoices.issueReplacement') : t('invoices.issue')}
                                                description={t('invoices.issueConfirmHelp')}
                                            >
                                                <div className="space-y-4 p-4 sm:p-6">
                                                    <dl className="grid grid-cols-2 gap-3 rounded-field bg-raised p-3 text-sm">
                                                        <div>
                                                            <dt className="text-ink-muted">{t('invoices.order')}</dt>
                                                            <dd className="font-medium text-ink"><bdi>{invoice.sales_order.order_number}</bdi></dd>
                                                        </div>
                                                        <div>
                                                            <dt className="text-ink-muted">{t('common.total')}</dt>
                                                            <dd className="metric-value font-semibold text-ink" dir="ltr">{formatMoney(invoice.total_incl_tax, currency)}</dd>
                                                        </div>
                                                    </dl>
                                                    {Object.values(issueForm.errors as Record<string, string | undefined>).map((error) => error && <p key={error} role="alert" className="text-sm text-danger">{issueErrorText(error)}</p>)}
                                                    <div className="flex flex-wrap justify-end gap-2">
                                                        <Button type="button" variant="secondary" onClick={() => setConfirmIssue(false)} disabled={issueForm.processing}>
                                                            {t('common.back')}
                                                        </Button>
                                                        <Button type="button" data-autofocus loading={issueForm.processing} loadingText={t('common.loading')} onClick={issue}>
                                                            {isReplacement ? t('invoices.issueReplacement') : t('invoices.issue')}
                                                        </Button>
                                                    </div>
                                                </div>
                                            </Dialog>
                                            {issueBlockedReason && (
                                                <p role="alert" className="rounded-field border border-warning/30 bg-warning-soft/50 px-3 py-2 text-xs font-medium text-warning">
                                                    {issueBlockedReason}
                                                </p>
                                            )}
                                            {issueBlockedByPayment && !issueBlockedReason && (
                                                <div className="rounded-field border border-warning/30 bg-warning-soft/50 px-3 py-2 text-xs text-warning">
                                                    <p className="font-medium">
                                                        {t('invoices.fullPaymentRequired')}
                                                    </p>
                                                    {multiOrderPolicy ? (
                                                        <ul className="mt-1 list-disc space-y-1 ps-4 font-normal" aria-label={t('invoices.policyBlockedOrders')}>
                                                            {issuePolicyRefusals.map((r) => (
                                                                <li key={r.order_id}>
                                                                    <span className="font-medium">{r.order_number}</span> : {invoicePolicyRefusalText(t, r.refusal, r.message)}
                                                                </li>
                                                            ))}
                                                        </ul>
                                                    ) : (
                                                        <>
                                                            <p className="mt-1 font-normal">{invoicePolicyRefusalText(t, issuePolicyRefusal, issuePolicyBlock)}</p>
                                                            <p className="mt-1">
                                                                {t('invoices.paid')} : {formatMoney(relatedOrderPaymentSummary.net, currency)} · {t('invoices.remaining')} :{' '}
                                                                {formatMoney(relatedOrderPaymentSummary.remaining, currency)}
                                                            </p>
                                                        </>
                                                    )}
                                                    {paymentRefusal && can.viewOrder && can.recordPayment && (
                                                        <Link href={keep(`/sales/orders/${invoice.sales_order.id}`)} className="mt-2 inline-block font-medium underline">
                                                            {t('invoices.recordPaymentCta')}
                                                        </Link>
                                                    )}
                                                </div>
                                            )}
                                        </>
                                    )}
                                </>
                            )}
                            {(isIssued || isSuperseded) && (
                                <>
                                    <a
                                        href={`/invoices/${invoice.id}/pdf`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex min-h-10 items-center justify-center gap-2 rounded-field bg-primary px-4 text-sm font-semibold text-primary-fg shadow-sm transition-soft hover:bg-primary-hover"
                                    >
                                        {t('quotations.viewPdf')}
                                    </a>
                                    <a
                                        href={`/invoices/${invoice.id}/download`}
                                        className="inline-flex min-h-10 items-center justify-center gap-2 rounded-field border border-line-strong bg-surface px-4 text-sm font-semibold text-ink shadow-xs transition-soft hover:bg-sage"
                                    >
                                        {t('quotations.downloadPdf')}
                                    </a>
                                </>
                            )}
                        </div>

                    </section>

                    {isIssued && sharing && (
                        <ShareCard
                            invoiceId={invoice.id}
                            sharing={sharing}
                            canEmail={can.email}
                            mailConfigured={mailConfigured}
                            canConfigureMail={can.configureMail}
                        />
                    )}

                    {isIssued && (
                        <section className="surface-card p-5">
                            <h2 className="text-sm font-semibold text-ink">{t('invoices.companyStamp')}</h2>
                            <div className="mt-3">
                                <StampDocumentAction
                                    postUrl={`/invoices/${invoice.id}/stamp`}
                                    applied={stamp.applied}
                                    appliedAt={stamp.appliedAt}
                                    canStamp={can.stamp}
                                    unavailable={stamp.unavailable}
                                />
                            </div>
                        </section>
                    )}

                    {history.length > 0 && (
                        <section className="surface-card p-5">
                            <h2 className="font-semibold text-base text-ink">{t('invoices.history')}</h2>
                            <ul className="mt-2 space-y-2 text-sm">
                                {history.map((entry) => (
                                    <li key={entry.id} className="flex flex-col">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-ink-muted">{t('invoices.version')} {entry.version}{entry.is_current ? ` · ${t('invoices.currentInvoice')}` : ''}</span>
                                            {entry.id === invoice.id ? (
                                                <span className="font-medium text-ink">
                                                    {entry.invoice_number ?? t('invoices.draft')}
                                                </span>
                                            ) : (
                                                <Link href={keep(`/invoices/${entry.id}`)} className="font-medium text-ink underline">
                                                    {entry.invoice_number ?? t('invoices.draft')}
                                                </Link>
                                            )}
                                        </div>
                                        <span className="text-xs text-ink-faint">
                                            {label(invoiceStatusLabel, entry.status)}
                                            {entry.issued_at && ` · ${t('invoices.issuedOn')} ${formatDate(entry.issued_at)}`}
                                        </span>
                                        {entry.reason && (
                                            <span className="text-xs text-ink-muted">{t('invoices.reason')} : {entry.reason}</span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    {isDraft && can.updateDraft && (
                        <section className="surface-card p-5">
                            <h2 className="text-sm font-semibold text-ink">{t('invoices.variableInfo')}</h2>
                            <form onSubmit={save} className="mt-3 space-y-3 text-sm">
                                <Field label={t('invoices.date')}>
                                    <DatePicker disabled={!can.backdate} value={form.data.invoice_date} onChange={(value) => form.setData('invoice_date', value)} />
                                </Field>
                                <Field label={t('quotations.representative')}>
                                    <input
                                        value={form.data.representative_name}
                                        onChange={(e) => form.setData('representative_name', e.target.value)}
                                        className="control-input w-full"
                                    />
                                </Field>
                                <Field label={t('invoices.paymentTerms')}>
                                    <input
                                        value={form.data.payment_method_summary}
                                        onChange={(e) => form.setData('payment_method_summary', e.target.value)}
                                        className="control-input w-full"
                                    />
                                </Field>
                                {identityLocked && <p className="text-[13px] leading-5 text-ink-muted">{t('assign.lockedFields')}</p>}
                                <Field label={t('quotations.nameCompany')}>
                                    <input
                                        value={form.data.customer_name}
                                        readOnly={locked('customer_name')}
                                        onChange={(e) => form.setData('customer_name', e.target.value)}
                                        className="control-input w-full"
                                    />
                                </Field>
                                <Field label={t('quotations.company')}>
                                    <input
                                        value={form.data.customer_company}
                                        readOnly={locked('customer_company')}
                                        onChange={(e) => form.setData('customer_company', e.target.value)}
                                        className="control-input w-full"
                                    />
                                </Field>
                                <Field label={t('quotations.taxId')}>
                                    <input
                                        value={form.data.customer_tax_identifier}
                                        readOnly={locked('customer_tax_identifier')}
                                        onChange={(e) => form.setData('customer_tax_identifier', e.target.value)}
                                        className="control-input w-full"
                                    />
                                </Field>
                                <div className="grid grid-cols-2 gap-2">
                                    <Field label={t('quotations.email')}>
                                        <input
                                            type="email"
                                            value={form.data.customer_email}
                                            readOnly={locked('customer_email')}
                                            onChange={(e) => form.setData('customer_email', e.target.value)}
                                            className="control-input w-full"
                                        />
                                    </Field>
                                    <Field label={t('quotations.phone')}>
                                        <input
                                            value={form.data.customer_phone}
                                            readOnly={locked('customer_phone')}
                                            onChange={(e) => form.setData('customer_phone', e.target.value)}
                                            className="control-input w-full"
                                        />
                                    </Field>
                                </div>
                                <Field label={t('quotations.billingAddress')}>
                                    <textarea
                                        value={form.data.billing_address}
                                        readOnly={locked('billing_address')}
                                        onChange={(e) => form.setData('billing_address', e.target.value)}
                                        className="control-input w-full py-2"
                                    />
                                </Field>
                                <Field label={t('quotations.notes')}>
                                    <textarea
                                        value={form.data.notes}
                                        onChange={(e) => form.setData('notes', e.target.value)}
                                        className="control-input w-full py-2"
                                    />
                                </Field>
                                {Object.values(form.errors).map(
                                    (error) => error && <p key={error} className="text-sm text-danger">{error}</p>,
                                )}
                                <Button type="submit" variant="secondary" loading={form.processing} loadingText={t('common.loading')}>
                                    {t('invoices.save')}
                                </Button>
                            </form>
                        </section>
                    )}

                    {invoice.status === 'cancelled' && (
                        <section className="rounded-card border border-warning/30 bg-warning-soft/50 p-4 text-sm text-warning">
                            {t('invoices.cancelledDraft')} : {invoice.cancellation_reason ?? t('invoices.withoutReason')}
                        </section>
                    )}

                    {isDraft && can.updateDraft && (
                        <div className="pt-1">
                            {!confirmCancel ? (
                                <button
                                    type="button"
                                    onClick={() => setConfirmCancel(true)}
                                    className="text-sm text-danger hover:underline"
                                >
                                    {t('invoices.cancelDraft')}
                                </button>
                            ) : (
                                <form
                                    onSubmit={cancel}
                                    className="space-y-2 rounded-card border border-danger/30 bg-danger-soft/40 p-3"
                                >
                                    <p className="text-sm font-medium text-danger">{t('invoices.cancelQuestion')}</p>
                                    <textarea
                                        value={cancellation.data.reason}
                                        onChange={(e) => cancellation.setData('reason', e.target.value)}
                                        placeholder={t('invoices.optionalReason')}
                                        className="control-input w-full"
                                    />
                                    <div className="flex gap-2">
                                        <Button type="submit" variant="danger" loading={cancellation.processing} loadingText={t('invoices.cancelling')}>
                                            {t('auth.confirm')}
                                        </Button>
                                        <button
                                            type="button"
                                            onClick={() => setConfirmCancel(false)}
                                            className="rounded-field px-3 py-2 text-sm text-ink-muted"
                                        >
                                            {t('common.back')}
                                        </button>
                                    </div>
                                </form>
                            )}
                        </div>
                    )}
                </aside>
            </div>

            <div className="mt-6">
                <ActivityTimeline subject="invoice" id={invoice.id} />
            </div>
        </SalesLayout>
    );
}

function SummaryRow({ term, value }: { term: string; value: string }) {
    return (
        <div className="flex justify-between text-ink-muted">
            <span>{term}</span>
            <span className="tabular-nums text-ink" dir="ltr">{value}</span>
        </div>
    );
}

function CorrectionDeltaBlock({
    comparison,
    currency,
    paid,
}: {
    comparison: CorrectionComparison;
    currency: string;
    paid: string;
}) {
    const { t } = useI18n();
    const delta = Number(comparison.delta_incl_tax);
    const changed = Math.abs(delta) >= 0.005;
    const indicativeBalance = (Number(comparison.correction.total_incl_tax) - Number(paid)).toFixed(4);

    return (
        <div className="mt-4 ms-auto max-w-xs rounded-card border border-line bg-raised/60 p-3 text-sm">
            <div className="flex justify-between text-ink-muted">
                <span>{t('invoices.original')}</span>
                <span className="tabular-nums text-ink">{formatMoney(comparison.original.total_incl_tax, currency)}</span>
            </div>
            <div className="flex justify-between text-ink-muted">
                <span>{t('invoices.correctedInvoice')}</span>
                <span className="tabular-nums text-ink">{formatMoney(comparison.correction.total_incl_tax, currency)}</span>
            </div>
            <div className={`mt-1 flex justify-between border-t border-line pt-1 font-medium ${changed ? 'text-warning' : 'text-ink-muted'}`}>
                <span>{t('invoices.difference')}</span>
                <span className="tabular-nums">
                    {delta > 0 ? '+ ' : delta < 0 ? '- ' : ''}
                    {formatMoney(Math.abs(delta).toFixed(4), currency)}
                </span>
            </div>
            <div className="mt-2 space-y-0.5 border-t border-line pt-2 text-xs text-ink-muted">
                <div className="flex justify-between">
                    <span>{t('invoices.correctedAmount')}</span>
                    <span className="tabular-nums">{formatMoney(comparison.correction.total_incl_tax, currency)}</span>
                </div>
                <div className="flex justify-between">
                    <span>{t('invoices.linkedOrderPaid')}</span>
                    <span className="tabular-nums">{formatMoney(paid, currency)}</span>
                </div>
                <div className="flex justify-between">
                    <span>{t('invoices.indicativeBalance')}</span>
                    <span className="tabular-nums">{formatMoney(indicativeBalance, currency)}</span>
                </div>
                <p className="pt-1 text-ink-faint">
                    {t('invoices.correctionPaymentHelp')}
                </p>
            </div>
        </div>
    );
}

function Field({ label: l, children }: { label: string; children: ReactNode }) {
    return (
        <label className="block">
            <span className="mb-1 block text-xs font-medium text-ink-muted">{l}</span>
            {children}
        </label>
    );
}

function ShareCard({
    invoiceId,
    sharing,
    canEmail,
    mailConfigured,
    canConfigureMail,
}: {
    invoiceId: number;
    sharing: Sharing;
    canEmail: boolean;
    mailConfigured: boolean;
    canConfigureMail: boolean;
}) {
    const { t } = useI18n();
    const [tab, setTab] = useState<'email' | 'whatsapp'>('email');
    const [waPhone, setWaPhone] = useState(sharing.phone ?? '');
    const [waMessage, setWaMessage] = useState(sharing.whatsappMessage);
    const [waOpened, setWaOpened] = useState(false);
    const [emailModalOpen, setEmailModalOpen] = useState(false);

    const openWhatsApp = () => {
        const link = whatsappLink(sharing.whatsappDestination, waMessage, waPhone);
        if (!link) return;
        window.open(link, '_blank', 'noopener,noreferrer');
        setWaOpened(true);
    };

    const usesUsername = sharing.whatsappDestination.type === 'username';
    const unavailable = !whatsappLink(sharing.whatsappDestination, waMessage, waPhone);

    return (
        <section className="surface-card p-5">
            <h2 className="text-sm font-semibold text-ink">{t('invoices.send')}</h2>

            <div role="tablist" className="mt-3 inline-flex rounded-field border border-line-strong p-0.5 text-sm">
                {(['email', 'whatsapp'] as const).map((key) => (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={tab === key}
                        onClick={() => setTab(key)}
                        className={`rounded-[7px] px-3 py-1 font-medium transition-soft ${
                            tab === key ? 'bg-primary text-primary-fg' : 'text-ink-muted hover:text-ink'
                        }`}
                    >
                        {key === 'email' ? 'Email' : 'WhatsApp'}
                    </button>
                ))}
            </div>

            {tab === 'email' && (
                <div className="mt-3 space-y-2 text-sm">
                    {!mailConfigured && (
                        <p className="text-xs text-warning">
                            {t('quotations.emailConfigRequired')}
                            {canConfigureMail && (
                                <>
                                    {' '}
                                    <Link href="/email-settings" className="font-medium underline">
                                        {t('quotations.configure')}
                                    </Link>
                                </>
                            )}
                        </p>
                    )}
                    {!canEmail && (
                        <p className="text-xs text-ink-muted">
                            {t('invoices.noEmailPermission')}
                        </p>
                    )}
                    <Button type="button" variant="secondary" disabled={!canEmail} onClick={() => setEmailModalOpen(true)}>
                        {t('invoices.sendEmail')}
                    </Button>
                    <SendDocumentEmailModal
                        open={emailModalOpen}
                        onClose={() => setEmailModalOpen(false)}
                        postUrl={`/invoices/${invoiceId}/email`}
                        title={t('invoices.sendEmail')}
                        defaultTo={sharing.email ?? ''}
                        defaultSubject={sharing.defaultSubject}
                        defaultMessage={`Bonjour,\n\nVeuillez trouver ci-joint votre facture.\n\nCordialement.`}
                        attachmentName={sharing.attachmentName}
                        canSend={canEmail}
                        mailConfigured={mailConfigured}
                        canConfigureMail={canConfigureMail}
                    />
                </div>
            )}

            {tab === 'whatsapp' && (
                <div className="mt-3 space-y-2 text-sm">
                    {usesUsername ? (
                        <Field label={t('quotations.whatsappUser')}>
                            <div className="rounded-field border border-line bg-raised px-3 py-2 text-ink">@{sharing.whatsappDestination.destination}</div>
                        </Field>
                    ) : (
                        <Field label={t('quotations.phone')}>
                            <input
                                value={waPhone}
                                onChange={(e) => {
                                    setWaPhone(e.target.value);
                                    setWaOpened(false);
                                }}
                                placeholder="+212 6 12 34 56 78"
                                className="control-input w-full"
                            />
                        </Field>
                    )}
                    {unavailable && <p className="text-xs text-ink-muted">{t('quotations.noWhatsapp')}</p>}
                    <Field label={t('quotations.message')}>
                        <textarea
                            rows={5}
                            value={waMessage}
                            onChange={(e) => {
                                setWaMessage(e.target.value);
                                setWaOpened(false);
                            }}
                            className="control-input w-full py-2"
                        />
                    </Field>
                    <p className="text-xs text-ink-faint">
                        {t('quotations.whatsappHelp')}
                    </p>
                    <Button type="button" variant="secondary" disabled={unavailable} onClick={openWhatsApp}>
                        {t('quotations.openWhatsapp')}
                    </Button>
                    {waOpened && <p className="text-sm text-success">{t('invoices.whatsappOpened')}</p>}
                </div>
            )}
        </section>
    );
}
