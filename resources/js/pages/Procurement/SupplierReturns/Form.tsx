import { interpolate, parseScaled } from '@/components/finance/supplier-invoices/math';
import { ErrorsAlert } from '@/components/procurement/SupplierDocumentDialogs';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatQuantity } from '@/utils/format';
import { normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';

const BASE = '/procurement/supplier-returns';

type Source = 'stock' | 'quarantine';
type Resolution = 'credit' | 'replacement';
type Quarantine = { goods_receipt_line_id: number; receipt_number: string; warehouse_id: number; variant_id: number; held: string };
type OrderLine = {
    id: number;
    position: number;
    ordered_variant_id: number | null;
    variants: { id: number; name: string; sku: string | null }[];
    ordered_quantity: string;
    received_quantity: string;
    returned_quantity: string;
    returnable_quantity: string;
    quarantine: Quarantine[];
};
type SavedLine = {
    purchase_order_line_id: number;
    product_variant_id: number;
    source: Source;
    goods_receipt_line_id: number | null;
    quantity: string;
    resolution: Resolution;
    reason: string | null;
};
type Props = {
    order: { id: number; number: string; supplier: string | null; store: string | null; lines: OrderLine[] };
    warehouses: { id: number; name: string; code: string | null }[];
    today: string;
    grnLineId: number | null;
    supplierReturn: null | {
        id: number;
        return_number: string;
        warehouse_id: number;
        return_date: string | null;
        reason: string;
        carrier_reference: string | null;
        notes: string | null;
        row_version: number;
        lines: SavedLine[];
    };
};
type Row = Omit<SavedLine, 'reason'> & { key: string; reason: string };

/** One row per way of returning an order line: from stock, or from one quarantined receipt line. */
function initialRows(order: Props['order'], saved: SavedLine[], grnLineId: number | null): Row[] {
    const rows: Row[] = saved.map((line, index) => ({ ...line, reason: line.reason ?? '', key: `saved-${index}` }));
    for (const line of order.lines) {
        const has = (source: Source, grn: number | null) => rows.some((r) => r.purchase_order_line_id === line.id && r.source === source && r.goods_receipt_line_id === grn);
        const base = { purchase_order_line_id: line.id, resolution: 'credit' as Resolution, reason: '' };
        if ((parseScaled(line.returnable_quantity) ?? 0n) > 0n && !has('stock', null)) {
            rows.push({ ...base, key: `s-${line.id}`, source: 'stock', goods_receipt_line_id: null, product_variant_id: line.ordered_variant_id ?? line.variants[0]?.id ?? 0, quantity: '' });
        }
        for (const q of line.quarantine) {
            if (has('quarantine', q.goods_receipt_line_id)) continue;
            rows.push({ ...base, key: `q-${q.goods_receipt_line_id}`, source: 'quarantine', goods_receipt_line_id: q.goods_receipt_line_id, product_variant_id: q.variant_id, quantity: q.goods_receipt_line_id === grnLineId ? q.held : '' });
        }
    }
    return rows;
}

export default function SupplierReturnForm({ order, warehouses, today, grnLineId, supplierReturn }: Props) {
    const { t } = useI18n();
    const linked = order.lines.flatMap((l) => l.quarantine).find((q) => q.goods_receipt_line_id === grnLineId);
    const [header, setHeader] = useState({
        warehouse_id: String(supplierReturn?.warehouse_id ?? linked?.warehouse_id ?? (warehouses.length === 1 ? warehouses[0]!.id : '')),
        return_date: supplierReturn?.return_date ?? today,
        reason: supplierReturn?.reason ?? '',
        carrier_reference: supplierReturn?.carrier_reference ?? '',
        notes: supplierReturn?.notes ?? '',
    });
    const [rows, setRows] = useState<Row[]>(() => initialRows(order, supplierReturn?.lines ?? [], grnLineId));
    const [sent, setSent] = useState<string[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const update = (key: string, patch: Partial<Row>) => setRows((current) => current.map((row) => (row.key === key ? { ...row, ...patch } : row)));
    const quarantineOf = (row: Row) => order.lines.flatMap((l) => l.quarantine).find((q) => q.goods_receipt_line_id === row.goods_receipt_line_id);
    const usable = (row: Row) => row.source === 'stock' || String(quarantineOf(row)?.warehouse_id ?? '') === header.warehouse_id;
    const filled = rows.filter((row) => usable(row) && row.quantity.trim() !== '');
    const ready = header.warehouse_id !== '' && header.reason.trim().length >= 3 && filled.length > 0;
    const rowError = (row: Row, field: string) => errors[`lines.${sent.indexOf(row.key)}.${field}`];

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!ready) return;
        setSent(filled.map((row) => row.key));
        const payload = {
            ...header,
            purchase_order_id: order.id,
            row_version: supplierReturn?.row_version ?? null,
            lines: filled.map(({ key: _key, ...row }) => ({ ...row, quantity: normalizePriceInput(row.quantity), reason: row.reason.trim() || null })),
        };
        const options = {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: (bag: Record<string, string>) => setErrors(bag),
        };
        if (supplierReturn) router.put(`${BASE}/${supplierReturn.id}`, payload, options);
        else router.post(BASE, payload, options);
    };

    const title = supplierReturn ? supplierReturn.return_number : t('supplierReturns.new');
    const back = supplierReturn ? `${BASE}/${supplierReturn.id}` : `/procurement/purchase-orders/${order.id}`;

    return (
        <ProcurementLayout>
            <Head title={title} />
            <PageHeader title={title} description={[order.number, order.supplier, order.store].filter(Boolean).join(' · ')} actions={<ButtonLink href={back} variant="secondary">{t('common.cancel')}</ButtonLink>} />
            <ErrorsAlert errors={errors} />
            <Alert tone="info" className="mb-4">
                <p>{t('supplierReturns.resolutionHelp')}</p>
            </Alert>
            <form onSubmit={submit} className="space-y-6">
                <section className="surface-card grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
                    <SelectField label={t('supplierReturns.col.warehouse')} required value={header.warehouse_id} onChange={(e) => setHeader({ ...header, warehouse_id: e.target.value })} error={errors.warehouse_id}>
                        <option value="">{t('supplierReturns.chooseWarehouse')}</option>
                        {warehouses.map((w) => (
                            <option key={w.id} value={w.id}>
                                {w.name}
                            </option>
                        ))}
                    </SelectField>
                    <DateField label={t('supplierReturns.col.date')} required max={today} value={header.return_date} onChange={(value) => setHeader({ ...header, return_date: value })} error={errors.return_date} />
                    <TextField label={t('supplierReturns.carrier')} maxLength={255} value={header.carrier_reference} onChange={(e) => setHeader({ ...header, carrier_reference: e.target.value })} />
                    <TextAreaField className="sm:col-span-2 lg:col-span-4" label={t('supplierReturns.reason')} required maxLength={1000} value={header.reason} onChange={(e) => setHeader({ ...header, reason: e.target.value })} error={errors.reason} />
                    <TextAreaField className="sm:col-span-2 lg:col-span-4" label={t('supplierReturns.notes')} maxLength={5000} value={header.notes} onChange={(e) => setHeader({ ...header, notes: e.target.value })} />
                </section>

                {order.lines.length === 0 ? (
                    <p className="surface-card p-5 text-sm text-ink-muted">{t('supplierReturns.nothingToReturn')}</p>
                ) : (
                    order.lines.map((line) => (
                        <section key={line.id} className="surface-card p-5">
                            <h2 className="text-sm font-semibold text-ink">
                                {line.position}. {line.variants.find((v) => v.id === line.ordered_variant_id)?.name ?? line.variants[0]?.name}
                            </h2>
                            <p className="mt-1 text-xs text-ink-muted">
                                {interpolate(t('supplierReturns.lineFigures'), {
                                    ordered: formatQuantity(line.ordered_quantity),
                                    received: formatQuantity(line.received_quantity),
                                    returned: formatQuantity(line.returned_quantity),
                                    returnable: formatQuantity(line.returnable_quantity),
                                })}
                            </p>
                            <ul className="mt-3 divide-y divide-line">
                                {rows
                                    .filter((row) => row.purchase_order_line_id === line.id)
                                    .map((row) => {
                                        const q = quarantineOf(row);
                                        const disabled = !usable(row);
                                        return (
                                            <li key={row.key} className="grid gap-3 py-3 sm:grid-cols-2 lg:grid-cols-4">
                                                <div className="text-sm">
                                                    <p className="font-medium text-ink">{t(`supplierReturns.source.${row.source}`)}</p>
                                                    {q && (
                                                        <p className="text-xs text-ink-muted">
                                                            <bdi>{q.receipt_number}</bdi> · {t('supplierReturns.held')} {formatQuantity(q.held)}
                                                        </p>
                                                    )}
                                                    {disabled && <p className="text-xs text-warning">{t('supplierReturns.otherWarehouse')}</p>}
                                                    {row.source === 'stock' && line.variants.length > 1 && (
                                                        <SelectField label={t('supplierReturns.col.article')} value={String(row.product_variant_id)} onChange={(e) => update(row.key, { product_variant_id: Number(e.target.value) })} error={rowError(row, 'product_variant_id')}>
                                                            {line.variants.map((v) => (
                                                                <option key={v.id} value={v.id}>
                                                                    {v.name} {v.sku ?? ''}
                                                                </option>
                                                            ))}
                                                        </SelectField>
                                                    )}
                                                </div>
                                                <TextField label={t('supplierReturns.col.quantity')} inputMode="decimal" disabled={disabled} value={row.quantity} onChange={(e) => update(row.key, { quantity: e.target.value })} error={rowError(row, 'quantity') ?? rowError(row, 'goods_receipt_line_id')} />
                                                <SelectField label={t('supplierReturns.col.resolution')} disabled={disabled} value={row.resolution} onChange={(e) => update(row.key, { resolution: e.target.value as Resolution })} error={rowError(row, 'resolution')}>
                                                    <option value="credit">{t('supplierReturns.resolution.credit')}</option>
                                                    <option value="replacement">{t('supplierReturns.resolution.replacement')}</option>
                                                </SelectField>
                                                <TextField label={t('supplierReturns.lineReason')} maxLength={1000} disabled={disabled} value={row.reason} onChange={(e) => update(row.key, { reason: e.target.value })} error={rowError(row, 'purchase_order_line_id')} />
                                            </li>
                                        );
                                    })}
                            </ul>
                        </section>
                    ))
                )}

                <div className="flex justify-end">
                    <Button type="submit" disabled={!ready} loading={processing}>
                        {t('supplierReturns.saveDraft')}
                    </Button>
                </div>
            </form>
        </ProcurementLayout>
    );
}
