import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { formatQuantity } from '@/utils/format';
import { normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { newOperationId } from '@/utils/uuid';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { PurchaseSubstitution } from './PurchaseOrderDeliveries';
import { substituteName } from './PurchaseOrderDeliveries';

export type DeliveryLine = {
    id: number;
    article: string;
    reference: string | null;
    demand_type: 'sales_order' | 'stock' | 'new_product';
    article_active: boolean;
    received_quantity: string;
    remaining_quantity: string;
};

type Row = { accepted: string; quarantine: string; rejected: string; rejection_reason: string; note: string; substitution: string };

const emptyRow: Row = { accepted: '', quarantine: '', rejected: '', rejection_reason: '', note: '', substitution: '' };
const positive = (value: string) => Number(normalizePriceInput(value)) > 0;
const hasQuantity = (row: Row) => positive(row.accepted) || positive(row.quarantine) || positive(row.rejected);

/** PUR-05: one supplier delivery covering several open lines, posted as a single numbered goods receipt. */
export default function GoodsDeliveryDialog({
    orderId,
    orderNumber,
    lines,
    substitutions,
    warehouses,
    today,
    onClose,
}: {
    orderId: number;
    orderNumber: string;
    lines: DeliveryLine[];
    substitutions: PurchaseSubstitution[];
    warehouses: Array<{ id: number; name: string }>;
    today: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    // One operation id per opened dialog: a double submit records one delivery.
    const form = useForm({
        warehouse_id: warehouses.length === 1 ? String(warehouses[0].id) : '',
        received_on: today,
        supplier_delivery_reference: '',
        notes: '',
        client_operation_id: newOperationId(),
        rows: {} as Record<string, Row>,
    });
    // Server errors are indexed by position in the posted payload.
    const [sentIds, setSentIds] = useState<number[]>([]);
    const errors = form.errors as Record<string, string>;
    const formId = `po-delivery-${orderId}`;
    const rowOf = (id: number): Row => form.data.rows[id] ?? emptyRow;
    const patch = (id: number, values: Partial<Row>) =>
        form.setData((data) => ({ ...data, rows: { ...data.rows, [id]: { ...(data.rows[id] ?? emptyRow), ...values } } }));
    const filled = lines.filter((line) => hasQuantity(rowOf(line.id)));
    const lineError = (lineId: number, field: string) => {
        const index = sentIds.indexOf(lineId);
        return index < 0 ? undefined : errors[`lines.${index}.${field}`];
    };
    const headerFields = ['warehouse_id', 'received_on', 'supplier_delivery_reference', 'notes'];
    const otherErrors = Object.entries(errors)
        .filter(([key]) => !headerFields.includes(key) && !/^lines\.\d+\./.test(key))
        .map(([, message]) => message);

    const submit = () => {
        if (filled.length === 0) return;
        setSentIds(filled.map((line) => line.id));
        const quantity = (value: string) => (value.trim() === '' ? null : normalizePriceInput(value));
        form.transform((data) => ({
            warehouse_id: data.warehouse_id,
            received_on: data.received_on || null,
            supplier_delivery_reference: data.supplier_delivery_reference || null,
            notes: data.notes || null,
            client_operation_id: data.client_operation_id,
            lines: filled.map((line) => {
                const row = data.rows[line.id] ?? emptyRow;
                return {
                    purchase_order_line_id: line.id,
                    accepted_quantity: quantity(row.accepted),
                    quarantine_quantity: line.demand_type === 'sales_order' ? null : quantity(row.quarantine),
                    rejected_quantity: quantity(row.rejected),
                    rejection_reason: positive(row.rejected) ? row.rejection_reason : null,
                    note: row.note || null,
                    // Stale-page guard: the line's received figure when the form was prepared.
                    expected_received_quantity: line.received_quantity,
                    purchase_substitution_id: row.substitution ? Number(row.substitution) : null,
                };
            }),
        }));
        form.post(`/procurement/purchase-orders/${orderId}/goods-receipts`, { preserveScroll: true, preserveState: 'errors' });
    };

    return (
        <Dialog
            open
            onClose={onClose}
            size="xl"
            title={t('grn.delivery.title')}
            description={orderNumber}
            dismissible={!form.processing}
            footer={
                <div className="flex flex-wrap items-center justify-end gap-2">
                    {filled.length === 0 && <p className="me-auto text-xs text-ink-muted">{t('grn.delivery.empty')}</p>}
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} disabled={filled.length === 0} loading={form.processing}>
                        {t('grn.delivery.submit')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="space-y-4 px-4 py-4 sm:px-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    submit();
                }}
            >
                {otherErrors.length > 0 && <Alert tone="danger">{otherErrors.join(' ')}</Alert>}
                <div className="grid gap-3 sm:grid-cols-3">
                    <SelectField
                        label={t('grn.warehouse')}
                        required
                        value={form.data.warehouse_id}
                        onChange={(e) => form.setData('warehouse_id', e.target.value)}
                        error={errors.warehouse_id}
                    >
                        <option value="">{t('grn.delivery.chooseWarehouse')}</option>
                        {warehouses.map((warehouse) => (
                            <option key={warehouse.id} value={warehouse.id}>
                                {warehouse.name}
                            </option>
                        ))}
                    </SelectField>
                    <DateField label={t('grn.date')} required max={today} value={form.data.received_on} onChange={(value) => form.setData('received_on', value)} error={errors.received_on} />
                    <TextField
                        label={t('grn.deliveryRef')}
                        maxLength={255}
                        value={form.data.supplier_delivery_reference}
                        onChange={(e) => form.setData('supplier_delivery_reference', e.target.value)}
                        error={errors.supplier_delivery_reference}
                    />
                </div>
                <TextAreaField label={t('grn.notes')} rows={2} maxLength={2000} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} error={errors.notes} />

                <ul className="space-y-3">
                    {lines.map((line) => {
                        const row = rowOf(line.id);
                        const usable = substitutions.filter((s) => s.purchase_order_line_id === line.id && s.status === 'approved' && Number(s.remaining) > 0);
                        const sales = line.demand_type === 'sales_order';
                        // A new article is validated before anything enters stock; an approved substitute may still be received.
                        const blocked = !sales && !line.article_active && !row.substitution;
                        const number = (field: 'accepted' | 'quarantine' | 'rejected', disabled = false) => (
                            <TextField
                                label={t(`grn.qty.${field}` as const)}
                                inputMode="decimal"
                                pattern="\s*\d+([.,]\d{0,4})?\s*"
                                disabled={disabled}
                                value={disabled ? '' : row[field]}
                                onChange={(e) => patch(line.id, { [field]: e.target.value })}
                                error={lineError(line.id, `${field}_quantity`)}
                            />
                        );

                        return (
                            <li key={line.id}>
                                <fieldset className="rounded-field border border-line p-3">
                                    <legend className="px-1 text-sm font-medium text-ink">{line.article || '—'}</legend>
                                    <p className="text-xs text-ink-muted">
                                        {line.reference ? <><bdi>{line.reference}</bdi> · </> : null}
                                        {t('grn.delivery.remaining')} <bdi className="font-medium tabular-nums text-ink">{formatQuantity(line.remaining_quantity)}</bdi>
                                    </p>
                                    {lineError(line.id, 'purchase_order_line_id') && <p role="alert" className="mt-1 text-xs text-danger">{lineError(line.id, 'purchase_order_line_id')}</p>}
                                    {blocked && <p className="mt-1 text-xs text-warning">{t('po.receive.validateFirst')}</p>}
                                    <div className="mt-2 grid gap-3 sm:grid-cols-3">
                                        {number('accepted', blocked)}
                                        {!sales && number('quarantine', blocked)}
                                        {number('rejected')}
                                        {positive(row.rejected) && (
                                            <TextField
                                                className="sm:col-span-3"
                                                label={t('grn.rejectionReason')}
                                                required
                                                maxLength={1000}
                                                value={row.rejection_reason}
                                                onChange={(e) => patch(line.id, { rejection_reason: e.target.value })}
                                                error={lineError(line.id, 'rejection_reason')}
                                            />
                                        )}
                                        {usable.length > 0 && (
                                            <SelectField
                                                className="sm:col-span-2"
                                                label={t('psub.use')}
                                                value={row.substitution}
                                                onChange={(e) => patch(line.id, { substitution: e.target.value })}
                                                error={lineError(line.id, 'purchase_substitution_id')}
                                            >
                                                <option value="">{t('psub.useNone')}</option>
                                                {usable.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {substituteName(s)} ({t('psub.remaining')} {formatQuantity(s.remaining ?? '0')})
                                                    </option>
                                                ))}
                                            </SelectField>
                                        )}
                                        <TextField
                                            className={usable.length > 0 ? '' : 'sm:col-span-3'}
                                            label={t('grn.note')}
                                            maxLength={1000}
                                            value={row.note}
                                            onChange={(e) => patch(line.id, { note: e.target.value })}
                                            error={lineError(line.id, 'note')}
                                        />
                                    </div>
                                </fieldset>
                            </li>
                        );
                    })}
                </ul>
            </form>
        </Dialog>
    );
}
