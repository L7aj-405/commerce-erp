import GoodsDeliveryDialog from '@/components/procurement/GoodsDeliveryDialog';
import { GoodsReceiptsCard, SubstitutionRequestDialog, SubstitutionsCard } from '@/components/procurement/PurchaseOrderDeliveries';
import type { GoodsReceiptSummary, PurchaseSubstitution } from '@/components/procurement/PurchaseOrderDeliveries';
import ProcurementAttachmentsPanel from '@/components/procurement/ProcurementAttachmentsPanel';
import type { ProcurementAttachments } from '@/components/procurement/ProcurementAttachmentsPanel';
import PurchaseOrderDocuments from '@/components/procurement/PurchaseOrderDocuments';
import type { PurchaseOrderRevision } from '@/components/procurement/PurchaseOrderDocuments';
import PurchasingCommunicationsList from '@/components/procurement/PurchasingCommunicationsList';
import PurchaseOrderRelatedDocuments, { type PurchaseOrderRelated } from '@/components/procurement/PurchaseOrderRelatedDocuments';
import LinkSupplierToVariantDialog from '@/components/procurement/LinkSupplierToVariantDialog';
import { withPurchaseOrderReturn } from '@/utils/purchaseOrderReturn';
import type { PurchasingCommunication } from '@/components/procurement/PurchasingCommunicationsList';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import DatePicker from '@/components/ui/DatePicker';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField, TextField } from '@/components/ui/form';
import SandboxProcurementBadge from '@/components/SandboxProcurementBadge';
import PageHeader from '@/components/ui/PageHeader';
import StatusBadge, { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate, formatDateTime, formatMoney, formatQuantity, formatRoundingDifference } from '@/utils/format';
import { editablePrice, isValidPriceInput, normalizePriceInput, priceSourceKey } from '@/utils/purchaseOrderPricing';
import type { SharedPageProps } from '@/types/app';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { newOperationId } from '@/utils/uuid';

type Receipt = {
    id: number;
    quantity: string;
    received_on: string | null;
    warehouse: { id: number; name: string; code: string | null } | null;
    supplier_delivery_reference: string | null;
    notes: string | null;
    received_by: string | null;
    goods_receipt?: { id: number; receipt_number: string } | null;
};
type Line = {
    id: number;
    demand_type: 'sales_order' | 'stock' | 'new_product';
    discount_rate: string;
    tax_rate: string | null;
    line_total_ht: string | null;
    supplier_sku: string | null;
    article_active: boolean;
    product_id?: number | null;
    product_variant_id?: number | null;
    product_active?: boolean;
    variant_active?: boolean;
    supplier_relation?: 'none' | 'active' | 'inactive' | null;
    article: string;
    reference: string | null;
    quantity: string;
    received_quantity: string;
    remaining_quantity: string;
    closed_quantity: string;
    close_reason: string | null;
    closed_at: string | null;
    unit_price: string | null;
    price_source: 'manual' | 'catalog' | 'quotation' | null;
    price_updated_at: string | null;
    sales_order: { id: number; order_number: string } | null;
    sales_order_line: { id: number; quantity: string } | null;
    requirement: { id: number; number: string; status: string; received_quantity: string } | null;
    source_quotation: { id: number; quotation_number: string | null } | null;
    supplier_evidence: { supplier: string | null; status: string; confirmed_quantity: string | null; confirmed_at: string | null } | null;
    receipts: Receipt[];
};
type PurchaseOrder = {
    id: number;
    purchase_order_number: string;
    status: string;
    supplier: { id: number; name: string; phone: string | null; email: string | null } | null;
    store: { id: number; name: string } | null;
    currency_code: string;
    exchange_rate: string | null;
    exchange_rate_date: string | null;
    base_currency: string;
    valuation_rate_missing: boolean;
    order_date: string | null;
    expected_delivery_date: string | null;
    notes: string | null;
    ordered_at: string | null;
    created_by: string | null;
    cancelled_at: string | null;
    cancelled_by: string | null;
    cancellation_reason: string | null;
    closed_short_at: string | null;
    subtotal_ht: string | null;
    discount_total: string | null;
    freight_ht: string | null;
    tax_total: string | null;
    total_ttc: string | null;
    submitted_at: string | null;
    approved_at: string | null;
    rejected_at: string | null;
    rejection_reason: string | null;
    updated_at: string | null;
    lines: Line[];
};
type Warehouse = { id: number; name: string; code: string | null };
type Props = {
    purchaseOrder: PurchaseOrder;
    warehouses: Warehouse[];
    today: string;
    current_revision: number;
    revisions: PurchaseOrderRevision[];
    has_unissued_changes: boolean;
    attachments: ProcurementAttachments;
    communications: PurchasingCommunication[];
    goods_receipts: GoodsReceiptSummary[];
    substitutions: PurchaseSubstitution[];
    can_approve_substitutions: boolean;
    related?: PurchaseOrderRelated | null;
    can: {
        cancel: boolean;
        receive: boolean;
        edit_prices: boolean;
        close_remainder: boolean;
        edit_draft: boolean;
        submit: boolean;
        approve: boolean;
        issue_revision: boolean;
        download_pdf: boolean;
        create_return?: boolean;
        send_email: boolean;
        view_supplier?: boolean;
        view_products?: boolean;
        complete_article?: boolean;
        link_supplier?: boolean;
    };
};

const demandKey = {
    sales_order: 'po.demand.salesOrder',
    stock: 'po.demand.stock',
    new_product: 'po.demand.newProduct',
} as const;

const fill = (text: string, params: Record<string, string | number>) =>
    Object.entries(params).reduce((out, [key, value]) => out.split(`{${key}}`).join(String(value)), text);

export default function PurchaseOrderShow({
    purchaseOrder: po,
    warehouses,
    today,
    current_revision: currentRevision,
    revisions,
    has_unissued_changes: hasUnissuedChanges,
    attachments,
    communications,
    goods_receipts: goodsReceipts,
    substitutions,
    can_approve_substitutions: canApproveSubstitutions,
    related = null,
    can,
}: Props) {
    const { t } = useI18n();
    const [delivering, setDelivering] = useState(false);
    // Goods receipts and substitutions are live-only.
    const live = !usePage<SharedPageProps & { sandbox?: { active: boolean } }>().props.sandbox?.active;
    // Open lines a delivery can cover: a sales-order line needs its requirement.
    const deliverable = po.lines.filter((line) => Number(line.remaining_quantity) > 0 && (line.requirement || line.demand_type !== 'sales_order'));
    const [cancelling, setCancelling] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [rejecting, setRejecting] = useState(false);
    const form = useForm({ reason: '' });
    const approval = useForm({ expected_updated_at: po.updated_at });
    const approvalErrors = Object.values(approval.errors as Record<string, string>);
    const money = (value: string | null) => (value === null ? '—' : formatMoney(value, po.currency_code));
    const approve = () => {
        approval.transform(() => ({ expected_updated_at: po.updated_at }));
        approval.post(`/procurement/purchase-orders/${po.id}/approve`, { preserveScroll: true });
    };

    const fact = (label: string, value: string | null | undefined) => (
        <div className="min-w-0">
            <dt className="text-xs text-ink-faint">{label}</dt>
            <dd className="truncate text-sm text-ink">{value || '—'}</dd>
        </div>
    );

    return (
        <ProcurementLayout>
            <Head title={po.purchase_order_number} />
            <div className="mb-3 text-sm">
                <Link href="/procurement/purchase-orders" className="text-ink-muted hover:text-ink">
                    ← {t('purchaseOrders.title')}
                </Link>
            </div>
            <PageHeader
                title={po.purchase_order_number}
                description={po.supplier?.name ?? undefined}
                actions={
                    <>
                        <StatusBadge status={po.status} variant={po.status === 'pending_approval' ? 'warning' : undefined}>
                            {t(`purchaseOrders.status.${po.status}` as TranslationKey)}
                        </StatusBadge>
                        {can.edit_draft && (
                            <ButtonLink href={`/procurement/purchase-orders/${po.id}/edit`} size="sm" variant="secondary">
                                {t('common.edit')}
                            </ButtonLink>
                        )}
                        {live && can.receive && deliverable.length > 0 && (
                            <Button type="button" size="sm" onClick={() => setDelivering(true)}>
                                {t('grn.delivery.open')}
                            </Button>
                        )}
                        {can.create_return && (
                            <ButtonLink href={`/procurement/supplier-returns/create?purchase_order=${po.id}`} size="sm" variant="secondary">
                                {t('supplierReturns.createFrom')}
                            </ButtonLink>
                        )}
                        {can.submit && (
                            <Button type="button" size="sm" onClick={() => setSubmitting(true)}>
                                {t('po.approval.submit')}
                            </Button>
                        )}
                    </>
                }
            />
            <SandboxProcurementBadge />

            {po.valuation_rate_missing && (
                <Alert tone="warning" className="mb-4">
                    {t('exchangeRate.missing')}
                </Alert>
            )}

            {po.status === 'pending_approval' && (
                <Alert
                    tone="warning"
                    className="mb-4"
                    title={t('po.approval.pendingTitle')}
                    actions={
                        can.approve ? (
                            <>
                                <Button type="button" size="sm" loading={approval.processing} onClick={approve}>
                                    {t('po.approval.approve')}
                                </Button>
                                <Button type="button" size="sm" variant="danger" disabled={approval.processing} onClick={() => setRejecting(true)}>
                                    {t('po.approval.reject')}
                                </Button>
                            </>
                        ) : undefined
                    }
                >
                    <p>{t('po.approval.pendingHint')}</p>
                    {approvalErrors.length > 0 && <p className="text-danger">{approvalErrors.join(' ')}</p>}
                </Alert>
            )}
            {po.status === 'draft' && po.rejection_reason && (
                <Alert tone="warning" className="mb-4" title={t('po.approval.rejectedTitle')}>
                    <span className="whitespace-pre-line">{po.rejection_reason}</span>
                </Alert>
            )}

            <section className="mb-6 surface-card p-5">
                <dl className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                    {po.supplier && can.view_supplier ? (
                        <div className="min-w-0">
                            <dt className="text-xs text-ink-faint">{t('purchaseOrders.supplier')}</dt>
                            <dd className="truncate text-sm">
                                <Link
                                    href={withPurchaseOrderReturn(`/procurement/suppliers/${po.supplier.id}`, po.id)}
                                    className="font-medium text-ink underline underline-offset-2 focus-visible:outline-2"
                                    title={t('po.links.openSupplier')}
                                >
                                    {po.supplier.name}
                                </Link>
                            </dd>
                        </div>
                    ) : (
                        fact(t('purchaseOrders.supplier'), po.supplier?.name)
                    )}
                    {fact(t('purchaseOrders.store'), po.store?.name)}
                    {fact(t('purchaseOrders.orderDate'), po.order_date ? formatDate(po.order_date) : null)}
                    {fact(t('purchaseOrders.expectedDelivery'), po.expected_delivery_date ? formatDate(po.expected_delivery_date) : null)}
                    {po.exchange_rate ? fact(fill(t('exchangeRate.label'), { base: po.base_currency }), editablePrice(po.exchange_rate)) : null}
                    {po.exchange_rate_date ? fact(t('exchangeRate.date'), formatDate(po.exchange_rate_date)) : null}
                    {fact(t('purchaseOrders.createdBy'), po.created_by ? `${po.created_by}${po.ordered_at ? ` · ${formatDateTime(po.ordered_at)}` : ''}` : null)}
                    {po.submitted_at ? fact(t('po.approval.submittedAt'), formatDateTime(po.submitted_at)) : null}
                    {po.approved_at ? fact(t('po.approval.approvedAt'), formatDateTime(po.approved_at)) : null}
                    {po.rejected_at ? fact(t('po.approval.rejectedAt'), formatDateTime(po.rejected_at)) : null}
                    {po.supplier?.phone ? fact('Tél.', po.supplier.phone) : null}
                    {po.supplier?.email ? fact('E-mail', po.supplier.email) : null}
                </dl>
                {po.notes && (
                    <p className="mt-4 whitespace-pre-line rounded-field bg-raised px-3 py-2 text-sm text-ink-muted">
                        <span className="font-medium text-ink">{t('purchaseOrders.notes')} : </span>
                        {po.notes}
                    </p>
                )}
                {po.closed_short_at && (
                    <p className="mt-4 rounded-field bg-warning-soft px-3 py-2 text-sm text-warning">
                        {fill(t('purchaseOrders.closedShortOn'), { date: formatDateTime(po.closed_short_at) })}
                    </p>
                )}
                {po.status === 'cancelled' && (
                    <p className="mt-4 rounded-field bg-danger-soft px-3 py-2 text-sm text-danger">
                        {t('purchaseOrders.cancelledOn')} {po.cancelled_at ? formatDateTime(po.cancelled_at) : '—'}
                        {po.cancelled_by ? ` · ${po.cancelled_by}` : ''}
                        {po.cancellation_reason ? ` — ${po.cancellation_reason}` : ''}
                    </p>
                )}
            </section>

            <section className="mb-6 surface-card">
                <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('purchaseOrders.lines')}</h2>
                <ul className="divide-y divide-line">
                    {po.lines.map((line) => (
                        <PurchaseOrderLineItem
                            key={line.id}
                            po={po}
                            line={line}
                            warehouses={warehouses}
                            today={today}
                            canReceive={can.receive}
                            canEditPrices={can.edit_prices}
                            canClose={can.close_remainder}
                            canSubstitute={live && can.receive}
                            canViewProducts={Boolean(can.view_products)}
                            canCompleteArticle={Boolean(can.complete_article)}
                            canLinkSupplier={live && Boolean(can.link_supplier)}
                        />
                    ))}
                </ul>
                {po.lines.some((line) => line.demand_type === 'sales_order') && (
                    <p className="border-t border-line px-5 py-3 text-xs text-ink-faint">{t('purchaseOrders.receiveHint')}</p>
                )}
            </section>

            <section className="surface-card mb-6 ms-auto w-full p-5 sm:max-w-sm">
                <dl className="space-y-1.5 text-sm tabular-nums">
                    {(
                        [
                            ['po.totals.subtotal', po.subtotal_ht],
                            ['po.totals.discount', po.discount_total],
                            ['po.totals.freight', po.freight_ht],
                            ['po.totals.tax', po.tax_total],
                        ] as const
                    ).map(([label, value]) => (
                        <div key={label} className="flex justify-between gap-4">
                            <dt className="text-ink-muted">{t(label)}</dt>
                            <dd className="text-ink">
                                <bdi>{money(value)}</bdi>
                            </dd>
                        </div>
                    ))}
                    <div className="flex justify-between gap-4 border-t border-line pt-2 text-base font-semibold text-ink">
                        <dt>{t('po.totals.total')}</dt>
                        <dd>
                            <bdi>{money(po.total_ttc)}</bdi>
                        </dd>
                    </div>
                </dl>
                {po.total_ttc === null && <p className="mt-2 text-xs text-warning">{t('po.totals.missingPrice')}</p>}
            </section>

            {live && (
                <>
                    <GoodsReceiptsCard
                        receipts={goodsReceipts}
                        directReceiptCount={po.lines.reduce((count, line) => count + line.receipts.filter((receipt) => !receipt.goods_receipt).length, 0)}
                        canDeliver={can.receive && deliverable.length > 0}
                    />
                    <SubstitutionsCard substitutions={substitutions} lines={po.lines} canApprove={canApproveSubstitutions} />
                </>
            )}

            {/* Purchasing documents are live-only: Test Mode sends no right to read or write them. */}
            {can.download_pdf && (
                <>
                    <PurchaseOrderDocuments
                        order={{ id: po.id, number: po.purchase_order_number, supplierEmail: po.supplier?.email ?? null }}
                        currentRevision={currentRevision}
                        revisions={revisions}
                        hasUnissuedChanges={hasUnissuedChanges}
                        can={can}
                    />
                    {related && <PurchaseOrderRelatedDocuments orderId={po.id} related={related} />}
                    <PurchasingCommunicationsList communications={communications} />
                    <ProcurementAttachmentsPanel attachments={attachments} />
                </>
            )}

            {delivering && can.receive && (
                <GoodsDeliveryDialog
                    orderId={po.id}
                    orderNumber={po.purchase_order_number}
                    lines={deliverable}
                    substitutions={substitutions}
                    warehouses={warehouses}
                    today={today}
                    onClose={() => setDelivering(false)}
                />
            )}
            {submitting && <SubmitDialog po={po} onClose={() => setSubmitting(false)} />}
            {rejecting && can.approve && <RejectDialog po={po} onClose={() => setRejecting(false)} />}

            {can.cancel &&
                (cancelling ? (
                    <form
                        className="surface-card p-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(`/procurement/purchase-orders/${po.id}/cancel`, { preserveScroll: true, onSuccess: () => setCancelling(false) });
                        }}
                    >
                        <label className="block text-sm font-medium text-ink" htmlFor="po-cancel-reason">
                            {t('purchaseOrders.cancelReason')}
                        </label>
                        <textarea
                            id="po-cancel-reason"
                            value={form.data.reason}
                            onChange={(e) => form.setData('reason', e.target.value)}
                            rows={2}
                            required
                            className="control-input mt-1 w-full py-2"
                        />
                        {form.errors.reason && <p className="mt-1 text-xs text-danger">{form.errors.reason}</p>}
                        {(form.errors as Record<string, string>).purchase_order && (
                            <p className="mt-1 text-xs text-danger">{(form.errors as Record<string, string>).purchase_order}</p>
                        )}
                        <p className="mt-2 text-xs text-ink-muted">{t('purchaseOrders.cancelHint')}</p>
                        <div className="mt-3 flex flex-wrap gap-2">
                            <Button type="submit" size="sm" variant="danger-solid" loading={form.processing}>
                                {t('purchaseOrders.confirmCancel')}
                            </Button>
                            <Button type="button" size="sm" variant="secondary" onClick={() => setCancelling(false)}>
                                {t('common.cancel')}
                            </Button>
                        </div>
                    </form>
                ) : (
                    <Button type="button" size="sm" variant="danger" onClick={() => setCancelling(true)}>
                        {t('purchaseOrders.cancel')}
                    </Button>
                ))}
        </ProcurementLayout>
    );
}

type LineItemProps = {
    po: PurchaseOrder;
    line: Line;
    warehouses: Warehouse[];
    today: string;
    canReceive: boolean;
    canEditPrices: boolean;
    canClose: boolean;
    canSubstitute: boolean;
    canViewProducts: boolean;
    canCompleteArticle: boolean;
    canLinkSupplier: boolean;
};

function PurchaseOrderLineItem({ po, line, warehouses, today, canReceive, canEditPrices, canClose, canSubstitute, canViewProducts, canCompleteArticle, canLinkSupplier }: LineItemProps) {
    const { t } = useI18n();
    const [receiving, setReceiving] = useState(false);
    const [editingPrice, setEditingPrice] = useState(false);
    const [closing, setClosing] = useState(false);
    const [substituting, setSubstituting] = useState(false);
    const [linkingSupplier, setLinkingSupplier] = useState(false);
    const open = Number(line.remaining_quantity) > 0;
    const closed = Number(line.closed_quantity) > 0;
    const sourceKey = priceSourceKey(line.unit_price, line.price_source);
    // A stock or new-product line is received only once its article has been validated.
    const blocked = line.demand_type !== 'sales_order' && !line.article_active;
    // PUR-UAT-FIX-01: say which part of the article blocks receipt, and open it with the order as return target.
    const blockReasons = [
        line.product_active === false ? t('po.receive.productInactive') : null,
        line.variant_active === false ? t('po.receive.variantInactive') : null,
    ].filter((reason): reason is string => reason !== null);
    const articleHref =
        line.product_id && line.product_variant_id ? withPurchaseOrderReturn(`/catalog/products/${line.product_id}?variant=${line.product_variant_id}`, po.id) : null;
    const completeHref = articleHref ? `${articleHref}&complete=1` : null;

    return (
        <li className="px-5 py-4 text-sm">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 flex-1">
                    <p className="flex flex-wrap items-center gap-2 font-medium text-ink">
                        {articleHref && canViewProducts ? (
                            <Link href={articleHref} className="underline underline-offset-2 focus-visible:outline-2" title={t('po.links.openArticle')}>
                                {line.article || '—'}
                            </Link>
                        ) : (
                            <span>{line.article || '—'}</span>
                        )}
                        <Badge size="sm" dot={false} variant={line.demand_type === 'new_product' ? 'accent' : line.demand_type === 'stock' ? 'info' : 'neutral'}>
                            {t(demandKey[line.demand_type])}
                        </Badge>
                    </p>
                    <p className="mt-0.5 text-xs text-ink-muted">
                        {line.reference ? <bdi>{line.reference}</bdi> : null}
                        {line.sales_order && (
                            <>
                                {line.reference ? ' · ' : ''}
                                {t('purchaseOrders.salesOrder')}{' '}
                                <Link href={`/sales/orders/${line.sales_order.id}`} className="underline">
                                    <bdi>{line.sales_order.order_number}</bdi>
                                </Link>
                                {line.sales_order_line ? ` (${t('purchaseOrders.salesOrderLine')} #${line.sales_order_line.id})` : ''}
                            </>
                        )}
                        {line.requirement ? (
                            <>
                                {' · '}
                                {t('purchaseOrders.requirement')} <bdi>{line.requirement.number}</bdi>
                            </>
                        ) : null}
                        {line.source_quotation ? (
                            <>
                                {' · '}
                                {t('purchaseOrders.sourceQuotation')}{' '}
                                <Link href={`/quotations/${line.source_quotation.id}`} className="underline">
                                    <bdi>{line.source_quotation.quotation_number}</bdi>
                                </Link>
                            </>
                        ) : null}
                    </p>
                    {line.supplier_evidence && (
                        <p className="mt-0.5 text-xs text-ink-faint">
                            {fill(t('purchaseOrders.supplierEvidence'), {
                                status: line.supplier_evidence.status,
                                supplier: line.supplier_evidence.supplier ?? '—',
                                quantity: line.supplier_evidence.confirmed_quantity ? formatQuantity(line.supplier_evidence.confirmed_quantity) : '—',
                            })}
                        </p>
                    )}
                    <div className="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-ink-muted">
                        <span>
                            {t('purchaseOrders.unitPrice')}{' '}
                            <bdi className="font-medium tabular-nums text-ink">{line.unit_price === null ? '—' : formatRoundingDifference(line.unit_price, po.currency_code)}</bdi>
                        </span>
                        {sourceKey && (
                            <Badge size="sm" variant={line.unit_price === null ? 'warning' : line.price_source === 'catalog' ? 'info' : 'neutral'}>
                                {t(sourceKey)}
                            </Badge>
                        )}
                        {canEditPrices && (
                            <button
                                type="button"
                                onClick={() => setEditingPrice(true)}
                                aria-label={fill(t('purchaseOrders.editPriceFor'), { article: line.article })}
                                className="cursor-pointer rounded-field font-medium text-primary underline"
                            >
                                {t('purchaseOrders.editPrice')}
                            </button>
                        )}
                    </div>
                    <p className="mt-1 text-xs text-ink-muted">
                        {t('po.form.discount')} <bdi className="tabular-nums">{formatQuantity(line.discount_rate)}</bdi>
                        {' · '}
                        {t('po.form.vat')} <bdi className="tabular-nums">{line.tax_rate === null ? '—' : formatQuantity(line.tax_rate)}</bdi>
                        {' · '}
                        {t('po.form.lineTotal')}{' '}
                        <bdi className="font-medium tabular-nums text-ink">{line.line_total_ht === null ? '—' : formatMoney(line.line_total_ht, po.currency_code)}</bdi>
                        {line.supplier_sku ? (
                            <>
                                {' · '}
                                {t('po.form.supplierSku')} <bdi>{line.supplier_sku}</bdi>
                            </>
                        ) : null}
                    </p>
                    {po.supplier && line.product_variant_id && line.supplier_relation && line.supplier_relation !== 'active' && (
                        <p className="mt-1 flex flex-wrap items-center gap-2 text-xs text-ink-muted">
                            <span>{line.supplier_relation === 'inactive' ? t('po.supplierLink.inactive') : t('po.supplierLink.none')}</span>
                            {canLinkSupplier && (
                                <button type="button" onClick={() => setLinkingSupplier(true)} className="cursor-pointer rounded-field font-medium text-primary underline">
                                    {line.supplier_relation === 'inactive' ? t('po.supplierLink.reactivate') : t('po.supplierLink.action')}
                                </button>
                            )}
                        </p>
                    )}
                    {closed && (
                        <p className="mt-1 text-xs text-ink-muted">
                            {fill(t('purchaseOrders.closedDetail'), {
                                quantity: formatQuantity(line.closed_quantity),
                                date: line.closed_at ? formatDate(line.closed_at) : '—',
                                reason: line.close_reason ?? '—',
                            })}
                        </p>
                    )}
                </div>
                <dl className={`grid gap-3 text-end tabular-nums ${closed ? 'grid-cols-4' : 'grid-cols-3'}`}>
                    <div>
                        <dt className="text-xs text-ink-faint">{t('purchaseOrders.ordered')}</dt>
                        <dd className="font-semibold text-ink">{formatQuantity(line.quantity)}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-ink-faint">{t('purchaseOrders.received')}</dt>
                        <dd className="font-semibold text-ink">{formatQuantity(line.received_quantity)}</dd>
                    </div>
                    {closed && (
                        <div>
                            <dt className="text-xs text-ink-faint">{t('purchaseOrders.closed')}</dt>
                            <dd className="font-semibold text-ink-muted">{formatQuantity(line.closed_quantity)}</dd>
                        </div>
                    )}
                    <div>
                        <dt className="text-xs text-ink-faint">{t('purchaseOrders.remaining')}</dt>
                        <dd className={`font-semibold ${open ? 'text-warning' : 'text-success'}`}>{formatQuantity(line.remaining_quantity)}</dd>
                    </div>
                </dl>
            </div>

            {line.receipts.length > 0 && (
                <div className="mt-3">
                    <p className="text-xs font-medium text-ink-muted">{t('purchaseOrders.receipts')}</p>
                    <ul className="mt-1 space-y-1 text-xs text-ink-muted">
                        {line.receipts.map((receipt) => (
                            <li key={receipt.id}>
                                {receipt.goods_receipt ? (
                                    <Link href={`/procurement/goods-receipts/${receipt.goods_receipt.id}`} className="font-medium text-ink underline underline-offset-2">
                                        <bdi>{receipt.goods_receipt.receipt_number}</bdi>
                                    </Link>
                                ) : (
                                    <span className="font-medium text-ink">{t('po.receipts.direct')}</span>
                                )}
                                {' · '}
                                {receipt.received_on ? formatDate(receipt.received_on) : '—'} · {formatQuantity(receipt.quantity)} · {receipt.warehouse?.name ?? '—'}
                                {receipt.supplier_delivery_reference ? <> · <bdi>{receipt.supplier_delivery_reference}</bdi></> : null}
                                {receipt.received_by ? ` · ${receipt.received_by}` : ''}
                                {receipt.notes ? ` — ${receipt.notes}` : ''}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {canReceive && open && (line.requirement || line.demand_type !== 'sales_order') && (
                <div className="mt-3">
                    {receiving && !blocked ? (
                        <ReceiveForm po={po} line={line} warehouses={warehouses} today={today} onDone={() => setReceiving(false)} />
                    ) : (
                        <>
                            <Button type="button" size="sm" disabled={blocked} aria-describedby={blocked ? `po-line-blocked-${line.id}` : undefined} onClick={() => setReceiving(true)}>
                                {t('purchaseOrders.receive')}
                            </Button>
                            {blocked && (
                                <div id={`po-line-blocked-${line.id}`} className="mt-2 rounded-field bg-warning-soft px-3 py-2 text-xs text-warning">
                                    <p className="font-medium">{t('po.receive.validateFirst')}</p>
                                    {blockReasons.length > 0 && (
                                        <ul className="mt-1 list-disc ps-4">
                                            {blockReasons.map((reason) => (
                                                <li key={reason}>{reason}</li>
                                            ))}
                                        </ul>
                                    )}
                                    {completeHref && canCompleteArticle ? (
                                        <ButtonLink href={completeHref} size="sm" className="mt-2">
                                            {t('po.receive.completeArticle')}
                                        </ButtonLink>
                                    ) : (
                                        <p className="mt-1">{t('po.receive.askCatalogManager')}</p>
                                    )}
                                </div>
                            )}
                        </>
                    )}
                </div>
            )}

            {canSubstitute && open && line.demand_type !== 'sales_order' && (
                <div className="mt-3">
                    <Button type="button" size="sm" variant="secondary" onClick={() => setSubstituting(true)}>
                        {t('psub.request')}
                    </Button>
                </div>
            )}

            {canClose && open && (
                <div className="mt-3">
                    <Button type="button" size="sm" variant="secondary" onClick={() => setClosing(true)}>
                        {t('purchaseOrders.closeRemainder')}
                    </Button>
                </div>
            )}

            {linkingSupplier && po.supplier && line.product_variant_id && (
                <LinkSupplierToVariantDialog
                    supplier={po.supplier}
                    variantId={line.product_variant_id}
                    article={line.article}
                    reactivate={line.supplier_relation === 'inactive'}
                    supplierSku={line.supplier_sku}
                    unitPrice={line.unit_price}
                    currency={po.currency_code}
                    onClose={() => setLinkingSupplier(false)}
                />
            )}
            {substituting && <SubstitutionRequestDialog orderId={po.id} line={line} onClose={() => setSubstituting(false)} />}
            {editingPrice && <PriceDialog po={po} line={line} onClose={() => setEditingPrice(false)} />}
            {closing && <CloseRemainderDialog po={po} line={line} onClose={() => setClosing(false)} />}
        </li>
    );
}

function SubmitDialog({ po, onClose }: { po: PurchaseOrder; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({});
    const errors = Object.values(form.errors as Record<string, string>);

    return (
        <Dialog
            open
            onClose={onClose}
            size="sm"
            title={t('po.approval.submitTitle')}
            description={t('po.approval.submitHint')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" data-autofocus onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        loading={form.processing}
                        onClick={() => form.post(`/procurement/purchase-orders/${po.id}/submit`, { preserveScroll: true, onSuccess: onClose })}
                    >
                        {t('po.approval.submit')}
                    </Button>
                </div>
            }
        >
            {errors.length > 0 ? (
                <p role="alert" className="px-4 py-4 text-sm text-danger sm:px-6">
                    {errors.join(' ')}
                </p>
            ) : null}
        </Dialog>
    );
}

function RejectDialog({ po, onClose }: { po: PurchaseOrder; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ reason: '', expected_updated_at: po.updated_at });
    const errors = form.errors as Record<string, string>;
    const formId = `po-reject-${po.id}`;
    const ready = form.data.reason.trim().length > 0;

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t('po.approval.rejectTitle')}
            description={po.purchase_order_number}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} variant="danger-solid" disabled={!ready} loading={form.processing}>
                        {t('po.approval.reject')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="space-y-3 px-4 py-4 sm:px-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!ready) return;
                    form.post(`/procurement/purchase-orders/${po.id}/reject`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <TextAreaField
                    label={t('po.approval.reason')}
                    required
                    maxLength={1000}
                    autoFocus
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    error={errors.reason}
                />
                {errors.status && (
                    <p role="alert" className="text-sm text-danger">
                        {errors.status}
                    </p>
                )}
            </form>
        </Dialog>
    );
}

function PriceDialog({ po, line, onClose }: { po: PurchaseOrder; line: Line; onClose: () => void }) {
    const { t } = useI18n();
    // The price shown when the dialog opened: a change made meanwhile is refused as stale.
    const form = useForm({ unit_price: editablePrice(line.unit_price), expected_unit_price: line.unit_price });
    const formId = `po-line-price-${line.id}`;

    return (
        <Dialog
            open
            onClose={onClose}
            size="sm"
            title={t('purchaseOrders.priceDialogTitle')}
            description={line.article || undefined}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} disabled={!isValidPriceInput(form.data.unit_price)} loading={form.processing}>
                        {t('purchaseOrders.savePrice')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="px-4 py-4 sm:px-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!isValidPriceInput(form.data.unit_price)) return;
                    form.transform((data) => ({ ...data, unit_price: normalizePriceInput(data.unit_price) }));
                    form.patch(`/procurement/purchase-orders/${po.id}/lines/${line.id}/price`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <TextField
                    label={`${t('purchaseOrders.unitPrice')} (${po.currency_code})`}
                    hint={t('purchaseOrders.priceHint')}
                    inputMode="decimal"
                    autoFocus
                    required
                    value={form.data.unit_price}
                    onChange={(e) => form.setData('unit_price', e.target.value)}
                    error={Object.values(form.errors)[0]}
                />
            </form>
        </Dialog>
    );
}

function CloseRemainderDialog({ po, line, onClose }: { po: PurchaseOrder; line: Line; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;
    const formId = `po-line-close-${line.id}`;
    const ready = form.data.reason.trim().length >= 3;

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t('purchaseOrders.closeRemainder')}
            description={line.article || undefined}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} variant="danger-solid" disabled={!ready} loading={form.processing}>
                        {t('purchaseOrders.confirmClose')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="space-y-3 px-4 py-4 sm:px-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!ready) return;
                    form.post(`/procurement/purchase-orders/${po.id}/lines/${line.id}/close`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <p className="text-sm leading-6 text-ink-muted">{fill(t('purchaseOrders.closeHint'), { quantity: formatQuantity(line.remaining_quantity) })}</p>
                <TextAreaField
                    label={t('purchaseOrders.closeReason')}
                    required
                    minLength={3}
                    maxLength={500}
                    autoFocus
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    error={errors.reason}
                />
                {errors.line && (
                    <p role="alert" className="text-sm text-danger">
                        {errors.line}
                    </p>
                )}
            </form>
        </Dialog>
    );
}

function ReceiveForm({ po, line, warehouses, today, onDone }: { po: PurchaseOrder; line: Line; warehouses: Warehouse[]; today: string; onDone: () => void }) {
    const { t } = useI18n();
    // One operation id per opened form (a double submit records one receipt) and the
    // figures it was prepared on (a receipt recorded meanwhile is rejected as stale).
    const form = useForm({
        quantity: String(Number(line.remaining_quantity)),
        warehouse_id: warehouses.length === 1 ? String(warehouses[0].id) : '',
        received_on: today,
        supplier_delivery_reference: '',
        notes: '',
        client_operation_id: newOperationId(),
        // Stale-page guard: the requirement's figure for a sales-order line, else the line's own.
        expected_received_quantity: line.requirement?.received_quantity ?? line.received_quantity,
    });
    const errors = form.errors as Record<string, string>;

    return (
        <form
            className="rounded-field border border-line p-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`/procurement/purchase-orders/${po.id}/lines/${line.id}/receive`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <p className="text-sm font-medium text-ink">{t('purchaseOrders.receiveTitle')}</p>
            <div className="mt-3 grid gap-3 sm:grid-cols-3">
                <label className="block text-xs text-ink-muted">
                    {t('purchaseOrders.receiveQuantity')}
                    <input
                        type="number"
                        min="0"
                        step="any"
                        max={line.remaining_quantity}
                        required
                        value={form.data.quantity}
                        onChange={(e) => form.setData('quantity', e.target.value)}
                        className="control-input mt-1 w-full"
                    />
                </label>
                <label className="block text-xs text-ink-muted">
                    {t('purchaseOrders.receiveWarehouse')}
                    <select required value={form.data.warehouse_id} onChange={(e) => form.setData('warehouse_id', e.target.value)} className="control-select mt-1 w-full">
                        <option value="">{t('purchaseOrders.chooseWarehouse')}</option>
                        {warehouses.map((warehouse) => (
                            <option key={warehouse.id} value={warehouse.id}>
                                {warehouse.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="block text-xs text-ink-muted">
                    {t('purchaseOrders.receiveDate')}
                    <DatePicker max={today} required value={form.data.received_on} onChange={(value) => form.setData('received_on', value)} />
                </label>
                <label className="block text-xs text-ink-muted sm:col-span-2">
                    {t('purchaseOrders.deliveryReference')}
                    <input
                        type="text"
                        maxLength={255}
                        value={form.data.supplier_delivery_reference}
                        onChange={(e) => form.setData('supplier_delivery_reference', e.target.value)}
                        className="control-input mt-1 w-full"
                    />
                </label>
                <label className="block text-xs text-ink-muted">
                    {t('purchaseOrders.receiveNote')}
                    <input type="text" maxLength={2000} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} className="control-input mt-1 w-full" />
                </label>
            </div>
            {Object.values(errors).length > 0 && <p className="mt-2 text-xs text-danger">{Object.values(errors)[0]}</p>}
            <p className="mt-2 text-xs text-ink-muted">{t(line.demand_type === 'sales_order' ? 'purchaseOrders.receiveHint' : 'po.receive.stockHint')}</p>
            <div className="mt-3 flex flex-wrap gap-2">
                <Button type="submit" size="sm" loading={form.processing}>
                    {t('purchaseOrders.receiveSubmit')}
                </Button>
                <Button type="button" size="sm" variant="secondary" onClick={onDone}>
                    {t('common.cancel')}
                </Button>
            </div>
        </form>
    );
}
