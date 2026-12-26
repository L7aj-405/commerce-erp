import ProcurementAttachmentsPanel from '@/components/procurement/ProcurementAttachmentsPanel';
import type { ProcurementAttachments } from '@/components/procurement/ProcurementAttachmentsPanel';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { DateField, TextAreaField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDateTime, formatQuantity } from '@/utils/format';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

type Named = { id: number; name: string };
type Line = {
    id: number;
    quantity: string;
    variant: { id: number; sku: string | null; label: string | null; product_name: string | null };
    warehouse: { id: number; name: string; code: string | null } | null;
    suggested_supplier: Named | null;
    purchase_order: { id: number; purchase_order_number: string; status: string } | null;
};
type PurchaseRequest = {
    id: number;
    request_number: string;
    source: string;
    status: string;
    notes: string | null;
    store: Named | null;
    requested_by: string | null;
    created_at: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    lines: Line[];
};
type Props = { purchaseRequest: PurchaseRequest; suppliers: Named[]; attachments: ProcurementAttachments; can: { convert: boolean; cancel: boolean } };

export default function PurchaseRequestShow({ purchaseRequest: request, suppliers, attachments, can }: Props) {
    const { t } = useI18n();
    const [cancelling, setCancelling] = useState(false);
    const form = useForm({
        suppliers: Object.fromEntries(
            request.lines
                .filter((line) => !line.purchase_order)
                .map((line) => [String(line.id), suppliers.some((s) => s.id === line.suggested_supplier?.id) ? String(line.suggested_supplier?.id) : '']),
        ) as Record<string, string>,
        expected_delivery_date: '',
    });
    const errors = form.errors as Record<string, string>;
    const openLines = request.lines.filter((line) => !line.purchase_order);
    const complete = openLines.every((line) => form.data.suppliers[String(line.id)]);
    const generalErrors = Object.entries(errors)
        .filter(([key]) => !key.startsWith('suppliers.') && key !== 'expected_delivery_date')
        .map(([, message]) => message);

    const convert = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            suppliers: Object.fromEntries(openLines.map((line) => [line.id, Number(data.suppliers[String(line.id)])])),
            expected_delivery_date: data.expected_delivery_date || null,
        }));
        form.post(`/procurement/purchase-requests/${request.id}/convert`, { preserveScroll: true });
    };

    return (
        <ProcurementLayout>
            <Head title={request.request_number} />
            <div className="mb-3 text-sm">
                <Link href="/procurement/purchase-requests" className="text-ink-muted hover:text-ink">
                    ← {t('preq.title')}
                </Link>
            </div>
            <PageHeader
                title={request.request_number}
                description={t(`preq.source.${request.source}` as TranslationKey)}
                actions={
                    <>
                        <Badge variant={request.status === 'open' ? 'warning' : request.status === 'converted' ? 'success' : 'danger'}>
                            {t(`preq.status.${request.status}` as TranslationKey)}
                        </Badge>
                        {can.cancel && (
                            <Button type="button" variant="danger" onClick={() => setCancelling(true)}>
                                {t('preq.cancel')}
                            </Button>
                        )}
                    </>
                }
            />

            {request.status === 'cancelled' && (
                <Alert tone="danger" title={t('preq.status.cancelled')} className="mb-4">
                    {request.cancelled_at && <span className="block">{formatDateTime(request.cancelled_at)}</span>}
                    {request.cancellation_reason && <span className="whitespace-pre-line">{request.cancellation_reason}</span>}
                </Alert>
            )}
            {generalErrors.length > 0 && (
                <Alert tone="danger" className="mb-4">
                    {generalErrors.join(' ')}
                </Alert>
            )}

            <section className="surface-card mb-6 p-5">
                <dl className="grid gap-4 text-sm sm:grid-cols-3">
                    {(
                        [
                            ['purchaseOrders.store', request.store?.name],
                            ['preq.requestedBy', request.requested_by],
                            ['preq.createdAt', request.created_at ? formatDateTime(request.created_at) : null],
                        ] as const
                    ).map(([label, value]) => (
                        <div key={label}>
                            <dt className="text-ink-faint">{t(label)}</dt>
                            <dd className="text-ink">{value ?? '—'}</dd>
                        </div>
                    ))}
                    {request.notes && (
                        <div className="sm:col-span-3">
                            <dt className="text-ink-faint">{t('purchaseOrders.notes')}</dt>
                            <dd className="whitespace-pre-line text-ink">{request.notes}</dd>
                        </div>
                    )}
                </dl>
            </section>

            <form onSubmit={convert}>
                <TableShell label={t('purchaseOrders.lines')}>
                    <table className="erp-table min-w-[760px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-4 py-3">{t('purchaseOrders.article')}</th>
                                <th className="px-4 py-3">{t('repl.warehouse')}</th>
                                <th className="num px-4 py-3">{t('purchaseOrders.quantity')}</th>
                                <th className="px-4 py-3">{t('purchaseOrders.supplier')}</th>
                                <th className="px-4 py-3">{t('preq.purchaseOrder')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {request.lines.map((line) => {
                                const name = [line.variant.product_name, line.variant.label].filter(Boolean).join(' · ') || `#${line.variant.id}`;
                                const key = String(line.id);
                                const error = errors[`suppliers.${key}`];

                                return (
                                    <tr key={line.id}>
                                        <td className="px-4 py-3">
                                            <span className="font-medium text-ink">{name}</span>
                                            {line.variant.sku && <bdi className="block text-xs text-ink-muted">{line.variant.sku}</bdi>}
                                        </td>
                                        <td className="px-4 py-3 text-ink-muted">{line.warehouse?.name ?? '—'}</td>
                                        <td className="num px-4 py-3">{formatQuantity(line.quantity)}</td>
                                        <td className="px-4 py-3">
                                            {can.convert && !line.purchase_order ? (
                                                <>
                                                    <select
                                                        className="control-select h-10 min-w-44"
                                                        aria-label={`${t('purchaseOrders.supplier')} ${name}`}
                                                        aria-invalid={error ? true : undefined}
                                                        value={form.data.suppliers[key] ?? ''}
                                                        onChange={(e) => form.setData('suppliers', { ...form.data.suppliers, [key]: e.target.value })}
                                                    >
                                                        <option value="">{t('po.form.chooseSupplier')}</option>
                                                        {suppliers.map((s) => (
                                                            <option key={s.id} value={s.id}>
                                                                {s.name}
                                                            </option>
                                                        ))}
                                                    </select>
                                                    {error && <span className="block text-xs text-danger">{error}</span>}
                                                </>
                                            ) : (
                                                <span className="text-ink-muted">{line.suggested_supplier?.name ?? '—'}</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {line.purchase_order ? (
                                                <Link href={`/procurement/purchase-orders/${line.purchase_order.id}`} className="font-semibold text-ink hover:text-accent hover:underline">
                                                    <bdi>{line.purchase_order.purchase_order_number}</bdi>
                                                    <span className="ms-2 text-xs font-normal text-ink-muted">{t(`purchaseOrders.status.${line.purchase_order.status}` as TranslationKey)}</span>
                                                </Link>
                                            ) : (
                                                <span className="text-ink-faint">—</span>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </TableShell>

                {can.convert && (
                    <div className="mt-4 flex flex-wrap items-end justify-between gap-3">
                        <DateField
                            label={t('purchaseOrders.expectedDelivery')}
                            className="w-full sm:max-w-xs"
                            value={form.data.expected_delivery_date}
                            onChange={(value) => form.setData('expected_delivery_date', value)}
                            error={errors.expected_delivery_date}
                        />
                        <div className="flex flex-wrap items-center gap-3">
                            <p className="max-w-sm text-xs text-ink-muted">{t('preq.convertHint')}</p>
                            <Button type="submit" loading={form.processing} disabled={!complete}>
                                {t('preq.convert')}
                            </Button>
                        </div>
                    </div>
                )}
            </form>

            <div className="mt-6">
                <ProcurementAttachmentsPanel attachments={attachments} />
            </div>

            {cancelling && can.cancel && <CancelDialog requestId={request.id} onClose={() => setCancelling(false)} />}
        </ProcurementLayout>
    );
}

function CancelDialog({ requestId, onClose }: { requestId: number; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;
    const formId = 'preq-cancel-form';

    return (
        <Dialog
            open
            danger
            onClose={onClose}
            size="sm"
            title={t('preq.cancel')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.close')}
                    </Button>
                    <Button type="submit" form={formId} variant="danger-solid" loading={form.processing} disabled={!form.data.reason.trim()}>
                        {t('preq.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="px-4 py-4 sm:px-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(`/procurement/purchase-requests/${requestId}/cancel`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <TextAreaField label={t('preq.cancelReason')} required maxLength={1000} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} error={errors.reason} />
                {errors.status && (
                    <p role="alert" className="mt-2 text-sm text-danger">
                        {errors.status}
                    </p>
                )}
            </form>
        </Dialog>
    );
}
