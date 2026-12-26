import { receiptStatusVariant } from '@/components/procurement/PurchaseOrderDeliveries';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate, formatDateTime, formatQuantity } from '@/utils/format';
import { normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { newOperationId } from '@/utils/uuid';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

type Article = { id: number; sku: string | null; label: string | null; product: string | null } | null;
type Line = {
    id: number;
    position: number;
    ordered: Article;
    received: Article;
    substituted: boolean;
    accepted_quantity: string;
    quarantine_quantity: string;
    rejected_quantity: string;
    rejection_reason: string | null;
    note: string | null;
    quarantine_held: string;
};
type Receipt = {
    id: number;
    receipt_number: string;
    status: string;
    received_on: string | null;
    supplier_delivery_reference: string | null;
    notes: string | null;
    store: string | null;
    warehouse: { id: number; name: string; code: string | null } | null;
    purchase_order: { id: number; number: string; supplier: string | null };
    posted_at: string | null;
    posted_by: string | null;
    reversed_at: string | null;
    reversed_by: string | null;
    reversal_reason: string | null;
    lines: Line[];
};
type Props = { receipt: Receipt; can: { reverse: boolean; resolve_quarantine: boolean; write_off: boolean; download_pdf: boolean; create_return?: boolean } };
type Decision = 'release' | 'write_off' | 'return';

const articleName = (article: Article) => (article ? [article.product, article.label].filter(Boolean).join(' · ') || `#${article.id}` : '—');

export default function GoodsReceiptShow({ receipt, can }: Props) {
    const { t } = useI18n();
    const [reversing, setReversing] = useState(false);
    const [resolving, setResolving] = useState<{ line: Line; decision: Decision } | null>(null);
    const orderUrl = `/procurement/purchase-orders/${receipt.purchase_order.id}`;
    const stamp = (by: string | null, at: string | null) => [by, at ? formatDateTime(at) : null].filter(Boolean).join(' · ') || null;
    const fact = (label: string, value: string | null | undefined) => (
        <div className="min-w-0">
            <dt className="text-xs text-ink-faint">{label}</dt>
            <dd className="truncate text-sm text-ink">{value || '—'}</dd>
        </div>
    );
    const quantity = (label: string, value: string) => (
        <div>
            <dt className="text-xs text-ink-faint">{label}</dt>
            <dd className="font-semibold tabular-nums text-ink">{formatQuantity(value)}</dd>
        </div>
    );

    return (
        <ProcurementLayout>
            <Head title={receipt.receipt_number} />
            <div className="mb-3 text-sm">
                <Link href={orderUrl} className="text-ink-muted hover:text-ink">
                    ← <bdi>{receipt.purchase_order.number}</bdi>
                </Link>
            </div>
            <PageHeader
                title={receipt.receipt_number}
                description={receipt.purchase_order.supplier ?? undefined}
                actions={
                    <>
                        <Badge variant={receiptStatusVariant(receipt.status)}>{t(`grn.status.${receipt.status as 'draft' | 'posted' | 'reversed'}` as const)}</Badge>
                        {can.download_pdf && (
                            <a
                                href={`/procurement/goods-receipts/${receipt.id}/pdf`}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex min-h-9 items-center justify-center rounded-field border border-line-strong bg-surface px-3 text-[13px] font-semibold text-ink shadow-xs transition-soft hover:border-ink-faint hover:bg-sage focus-visible:outline-2 focus-visible:outline-offset-2"
                            >
                                PDF
                            </a>
                        )}
                        {can.reverse && (
                            <Button type="button" size="sm" variant="danger" onClick={() => setReversing(true)}>
                                {t('grn.reverse')}
                            </Button>
                        )}
                    </>
                }
            />

            <section className="surface-card mb-6 p-5">
                <dl className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                    <div className="min-w-0">
                        <dt className="text-xs text-ink-faint">{t('grn.order')}</dt>
                        <dd className="truncate text-sm">
                            <Link href={orderUrl} className="text-ink underline">
                                <bdi>{receipt.purchase_order.number}</bdi>
                            </Link>
                        </dd>
                    </div>
                    {fact(t('purchaseOrders.supplier'), receipt.purchase_order.supplier)}
                    {fact(t('purchaseOrders.store'), receipt.store)}
                    {fact(t('grn.warehouse'), receipt.warehouse?.name)}
                    {fact(t('grn.date'), receipt.received_on ? formatDate(receipt.received_on) : null)}
                    {fact(t('grn.deliveryRef'), receipt.supplier_delivery_reference)}
                    {fact(t('grn.postedBy'), stamp(receipt.posted_by, receipt.posted_at))}
                    {receipt.reversed_at ? fact(t('grn.reversedBy'), stamp(receipt.reversed_by, receipt.reversed_at)) : null}
                </dl>
                {receipt.notes && (
                    <p className="mt-4 whitespace-pre-line rounded-field bg-raised px-3 py-2 text-sm text-ink-muted">
                        <span className="font-medium text-ink">{t('grn.notes')} : </span>
                        {receipt.notes}
                    </p>
                )}
                {receipt.reversal_reason && (
                    <p className="mt-4 whitespace-pre-line rounded-field bg-danger-soft px-3 py-2 text-sm text-danger">
                        {t('grn.reversalReason')} : {receipt.reversal_reason}
                    </p>
                )}
            </section>

            <section className="surface-card">
                <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('grn.lines')}</h2>
                {receipt.lines.length === 0 ? (
                    <p className="px-5 py-4 text-sm text-ink-muted">{t('grn.lines.empty')}</p>
                ) : (
                    <ul className="divide-y divide-line">
                        {receipt.lines.map((line) => (
                            <li key={line.id} className="px-5 py-4 text-sm">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0 flex-1">
                                        <p className="flex flex-wrap items-center gap-2 font-medium text-ink">
                                            <span>{articleName(line.received)}</span>
                                            {line.substituted && (
                                                <Badge size="sm" variant="accent">
                                                    {t('grn.substituted')}
                                                </Badge>
                                            )}
                                        </p>
                                        {line.received?.sku && <p className="text-xs text-ink-muted"><bdi>{line.received.sku}</bdi></p>}
                                        {line.substituted && (
                                            <p className="mt-0.5 text-xs text-ink-muted">
                                                {t('grn.orderedArticle')} {articleName(line.ordered)}
                                            </p>
                                        )}
                                        {line.rejection_reason && <p className="mt-1 whitespace-pre-line text-xs text-danger">{t('grn.rejectionReason')} : {line.rejection_reason}</p>}
                                        {line.note && <p className="mt-1 whitespace-pre-line text-xs text-ink-muted">{t('grn.note')} : {line.note}</p>}
                                    </div>
                                    <dl className="grid grid-cols-4 gap-4 text-end">
                                        {quantity(t('grn.qty.accepted'), line.accepted_quantity)}
                                        {quantity(t('grn.qty.quarantine'), line.quarantine_quantity)}
                                        {quantity(t('grn.qty.held'), line.quarantine_held)}
                                        {quantity(t('grn.qty.rejected'), line.rejected_quantity)}
                                    </dl>
                                </div>
                                {Number(line.quarantine_held) > 0 && can.create_return && (
                                    <p className="mt-3">
                                        <Link href={`/procurement/supplier-returns/create?purchase_order=${receipt.purchase_order.id}&grn_line=${line.id}`} className="text-sm font-medium text-ink underline hover:text-accent">
                                            {t('supplierReturns.fromQuarantine')}
                                        </Link>
                                    </p>
                                )}
                                {Number(line.quarantine_held) > 0 && can.resolve_quarantine && (
                                    <div className="mt-3 flex flex-wrap gap-2" role="group" aria-label={`${t('grn.qty.quarantine')} — ${articleName(line.received)}`}>
                                        <Button type="button" size="sm" onClick={() => setResolving({ line, decision: 'release' })}>
                                            {t('grn.decision.release')}
                                        </Button>
                                        {can.write_off && (
                                            <Button type="button" size="sm" variant="danger" onClick={() => setResolving({ line, decision: 'write_off' })}>
                                                {t('grn.decision.write_off')}
                                            </Button>
                                        )}
                                        <Button type="button" size="sm" variant="secondary" onClick={() => setResolving({ line, decision: 'return' })}>
                                            {t('grn.decision.return')}
                                        </Button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {reversing && can.reverse && <ReverseDialog receipt={receipt} onClose={() => setReversing(false)} />}
            {resolving && <QuarantineDialog receiptId={receipt.id} line={resolving.line} decision={resolving.decision} onClose={() => setResolving(null)} />}
        </ProcurementLayout>
    );
}

function ReverseDialog({ receipt, onClose }: { receipt: Receipt; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;
    const other = Object.entries(errors).filter(([key]) => key !== 'reason');
    const formId = `grn-reverse-${receipt.id}`;
    const ready = form.data.reason.trim().length >= 3;

    return (
        <Dialog
            open
            danger
            onClose={onClose}
            size="md"
            title={t('grn.reverse')}
            description={receipt.receipt_number}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} variant="danger-solid" disabled={!ready} loading={form.processing}>
                        {t('grn.reverse.confirm')}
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
                    form.post(`/procurement/goods-receipts/${receipt.id}/reverse`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <p className="text-sm leading-6 text-ink-muted">{t('grn.reverse.effect')}</p>
                <TextAreaField label={t('grn.reason')} required minLength={3} maxLength={1000} autoFocus value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} error={errors.reason} />
                {other.length > 0 && (
                    <p role="alert" className="text-sm text-danger">
                        {other.map(([, message]) => message).join(' ')}
                    </p>
                )}
            </form>
        </Dialog>
    );
}

function QuarantineDialog({ receiptId, line, decision, onClose }: { receiptId: number; line: Line; decision: Decision; onClose: () => void }) {
    const { t } = useI18n();
    // One operation key per opened dialog: a double submit applies the decision once.
    const form = useForm({ decision, quantity: String(Number(line.quarantine_held)), reason: '', operation_key: newOperationId() });
    const errors = form.errors as Record<string, string>;
    const other = Object.entries(errors).filter(([key]) => !['quantity', 'reason'].includes(key));
    const formId = `grn-quarantine-${line.id}`;
    const reasonRequired = decision !== 'release';
    const quantity = Number(normalizePriceInput(form.data.quantity));
    const ready = quantity > 0 && quantity <= Number(line.quarantine_held) && (!reasonRequired || form.data.reason.trim().length >= 3);

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t(`grn.decision.${decision}` as const)}
            description={articleName(line.received)}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} variant={decision === 'write_off' ? 'danger-solid' : undefined} disabled={!ready} loading={form.processing}>
                        {t('grn.decision.confirm')}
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
                    form.transform((data) => ({ ...data, quantity: normalizePriceInput(data.quantity), reason: data.reason.trim() || null }));
                    form.post(`/procurement/goods-receipts/${receiptId}/lines/${line.id}/quarantine`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <p className="text-sm leading-6 text-ink-muted">{t(`grn.decision.${decision}Hint` as const)}</p>
                <TextField
                    label={t('grn.quantity')}
                    hint={`${t('grn.qty.held')} : ${formatQuantity(line.quarantine_held)}`}
                    inputMode="decimal"
                    required
                    autoFocus
                    value={form.data.quantity}
                    onChange={(e) => form.setData('quantity', e.target.value)}
                    error={errors.quantity}
                />
                <TextAreaField
                    label={t('grn.reason')}
                    required={reasonRequired}
                    maxLength={1000}
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    error={errors.reason}
                />
                {other.length > 0 && (
                    <p role="alert" className="text-sm text-danger">
                        {other.map(([, message]) => message).join(' ')}
                    </p>
                )}
            </form>
        </Dialog>
    );
}
