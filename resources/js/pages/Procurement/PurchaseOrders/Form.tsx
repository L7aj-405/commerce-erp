import { contactJson, firstErrors } from '@/components/contacts/api';
import type { ContactRequestError } from '@/components/contacts/api';
import SandboxProcurementBadge from '@/components/SandboxProcurementBadge';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Checkbox, DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { SearchableSelect } from '@/components/ui/SearchableSelect';
import type { SelectOption } from '@/components/ui/SearchableSelect';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatMoney } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { newOperationId } from '@/utils/uuid';
import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import type { FormEvent } from 'react';

type DemandType = 'sales_order' | 'stock' | 'new_product';
type Supplier = { id: number; name: string; currency_code: string };
type Variant = { id: number; sku: string | null; label: string | null; product_name: string | null };
type VariantHit = Variant & {
    status: string;
    tax_rate: string | null;
    catalog: null | { unit_price: string | null; currency_code: string | null; hint: string | null };
    /** PUR-UAT-FIX-01: active catalogue relation with the chosen supplier (null without a supplier). */
    known_supplier?: boolean | null;
};
type ExistingLine = {
    id: number;
    demand_type: DemandType;
    locked: boolean;
    product_variant_id: number;
    variant: Variant & { tax_rate: string | null };
    quantity: string;
    unit_price: string | null;
    price_source: 'manual' | 'catalog' | 'quotation' | null;
    discount_rate: string;
    tax_rate: string | null;
    supplier_sku: string | null;
    line_total_ht: string | null;
};
type Draft = {
    id: number;
    purchase_order_number: string;
    supplier_id: number;
    supplier: { id: number; name: string } | null;
    currency_code: string;
    expected_delivery_date: string | null;
    notes: string | null;
    freight_ht: string;
    exchange_rate: string | null;
    exchange_rate_date: string | null;
    updated_at: string | null;
    rejection_reason: string | null;
    lines: ExistingLine[];
};
type Props = { suppliers: Supplier[]; store_id: number | null; demand_types: DemandType[]; base_currency: string; purchaseOrder: Draft | null };

type Row = {
    key: string;
    id: number | null;
    locked: boolean;
    demand_type: DemandType;
    variant: Variant | null;
    quantity: string;
    unit_price: string;
    discount_rate: string;
    tax_rate: string;
    supplier_sku: string;
    /** The variant's own rate: the server applies it when the VAT field is left empty. */
    variant_tax: string | null;
    /** The price was prefilled from the supplier catalogue and not edited since. */
    from_catalog: boolean;
    hint: string | null;
};

const demandKey = {
    sales_order: 'po.demand.salesOrder',
    stock: 'po.demand.stock',
    new_product: 'po.demand.newProduct',
} as const;

const emptyRow = (): Row => ({
    key: newOperationId(),
    id: null,
    locked: false,
    demand_type: 'stock',
    variant: null,
    quantity: '1',
    unit_price: '',
    discount_rate: '',
    tax_rate: '',
    supplier_sku: '',
    variant_tax: null,
    from_catalog: false,
    hint: null,
});

const existingRow = (line: ExistingLine): Row => ({
    key: String(line.id),
    id: line.id,
    locked: line.locked,
    demand_type: line.demand_type,
    variant: line.variant,
    quantity: editablePrice(line.quantity),
    unit_price: editablePrice(line.unit_price),
    discount_rate: editablePrice(line.discount_rate),
    tax_rate: editablePrice(line.tax_rate),
    supplier_sku: line.supplier_sku ?? '',
    variant_tax: line.variant.tax_rate,
    from_catalog: false,
    hint: null,
});

/*
 * Display-only twin of App\Services\Procurement\PurchaseOrderTotals: scale 4, half-up at each line, on integers so no
 * floating point is involved. The server recomputes and stores the real figures.
 */
const SCALE = 10000n;
const toUnits = (value: string): bigint | null => {
    const match = /^(\d+)(?:\.(\d{0,4}))?$/.exec(normalizePriceInput(value));
    return match ? BigInt(match[1]) * SCALE + BigInt((match[2] ?? '').padEnd(4, '0')) : null;
};
const divideHalfUp = (value: bigint, divisor: bigint) => (value + divisor / 2n) / divisor;
const fromUnits = (value: bigint) => `${value / SCALE}.${String(value % SCALE).padStart(4, '0')}`;

function lineAmounts(row: Row): { gross: bigint; net: bigint; tax: bigint } | null {
    const quantity = toUnits(row.quantity);
    const price = toUnits(row.unit_price);
    if (quantity === null || price === null) return null;
    const gross = divideHalfUp(quantity * price, SCALE);
    const net = gross - divideHalfUp(gross * (toUnits(row.discount_rate) ?? 0n), 100n * SCALE);
    const tax = divideHalfUp(net * (toUnits(row.tax_rate || row.variant_tax || '0') ?? 0n), 100n * SCALE);
    return { gross, net, tax };
}

export default function PurchaseOrderForm({ suppliers, store_id, demand_types, base_currency: baseCurrency, purchaseOrder }: Props) {
    const { t } = useI18n();
    const [operationId] = useState(newOperationId);
    const [newProductRow, setNewProductRow] = useState<string | null>(null);
    const form = useForm({
        supplier_id: purchaseOrder ? String(purchaseOrder.supplier_id) : '',
        expected_delivery_date: purchaseOrder?.expected_delivery_date ?? '',
        notes: purchaseOrder?.notes ?? '',
        freight_ht: purchaseOrder && Number(purchaseOrder.freight_ht) > 0 ? editablePrice(purchaseOrder.freight_ht) : '',
        exchange_rate: editablePrice(purchaseOrder?.exchange_rate ?? null),
        exchange_rate_date: purchaseOrder?.exchange_rate_date ?? '',
        lines: purchaseOrder ? purchaseOrder.lines.map(existingRow) : [emptyRow()],
    });
    const errors = form.errors as Record<string, string>;
    const rows: Row[] = form.data.lines;
    const supplier = suppliers.find((s) => String(s.id) === form.data.supplier_id) ?? null;
    const supplierPinned = rows.some((row) => row.locked);
    const supplierUnchanged = purchaseOrder !== null && String(purchaseOrder.supplier_id) === form.data.supplier_id;
    const currency = supplierUnchanged ? purchaseOrder.currency_code : (supplier?.currency_code ?? null);
    const foreignCurrency = currency !== null && currency !== baseCurrency;
    const backUrl = purchaseOrder ? `/procurement/purchase-orders/${purchaseOrder.id}` : '/procurement/purchase-orders';
    const title = purchaseOrder ? t('po.form.editTitle') : t('po.form.newTitle');

    const patchRow = (key: string, patch: Partial<Row>) =>
        form.setData((data) => ({ ...data, lines: data.lines.map((row: Row) => (row.key === key ? { ...row, ...patch } : row)) }));

    const changeSupplier = (supplierId: string) => {
        // Catalogue proposals belong to the previous supplier: drop them.
        form.setData((data) => ({
            ...data,
            supplier_id: supplierId,
            // A rate belongs to one currency: another supplier may trade in another one.
            exchange_rate: '',
            exchange_rate_date: '',
            lines: data.lines.map((row: Row) => (row.locked ? row : { ...row, unit_price: row.from_catalog ? '' : row.unit_price, from_catalog: false, hint: null })),
        }));
    };

    const removeRow = (key: string) => {
        // Server errors are indexed by position: they no longer match once a line is gone.
        form.clearErrors();
        form.setData((data) => ({ ...data, lines: data.lines.filter((row: Row) => row.key !== key) }));
    };

    let subtotal = 0n;
    let discount = 0n;
    let tax = 0n;
    let net = 0n;
    let unpriced = false;
    for (const row of rows) {
        const amounts = lineAmounts(row);
        if (amounts === null) {
            if (row.variant) unpriced = true;
            continue;
        }
        subtotal += amounts.gross;
        discount += amounts.gross - amounts.net;
        tax += amounts.tax;
        net += amounts.net;
    }
    const freight = toUnits(form.data.freight_ht) ?? 0n;
    const money = (value: bigint) => (unpriced || currency === null ? '—' : formatMoney(fromUnits(value), currency));

    /** An untouched catalogue price is left out so that the server keeps recording its source as "catalogue". */
    const keepsCatalogPrice = (row: Row) => {
        const original = purchaseOrder?.lines.find((line) => line.id === row.id);
        const variantChanged = !original || original.product_variant_id !== row.variant?.id;
        if (row.from_catalog) return variantChanged && /^\d+$/.test(row.quantity.trim());

        return (
            !variantChanged &&
            supplierUnchanged &&
            original.price_source === 'catalog' &&
            editablePrice(original.unit_price) === row.unit_price &&
            editablePrice(original.quantity) === row.quantity
        );
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            supplier_id: data.supplier_id,
            expected_delivery_date: data.expected_delivery_date || null,
            notes: data.notes || null,
            freight_ht: data.freight_ht ? normalizePriceInput(data.freight_ht) : null,
            exchange_rate: foreignCurrency && data.exchange_rate ? normalizePriceInput(data.exchange_rate) : null,
            exchange_rate_date: foreignCurrency && data.exchange_rate_date ? data.exchange_rate_date : null,
            ...(purchaseOrder ? { expected_updated_at: purchaseOrder.updated_at } : { client_operation_id: operationId }),
            lines: data.lines
                .filter((row: Row) => !row.locked)
                .map((row: Row) => ({
                    ...(row.id !== null ? { id: row.id } : {}),
                    product_variant_id: row.variant?.id ?? null,
                    demand_type: row.demand_type,
                    quantity: normalizePriceInput(row.quantity),
                    ...(keepsCatalogPrice(row) ? {} : { unit_price: row.unit_price ? normalizePriceInput(row.unit_price) : null }),
                    discount_rate: row.discount_rate ? normalizePriceInput(row.discount_rate) : null,
                    tax_rate: row.tax_rate ? normalizePriceInput(row.tax_rate) : null,
                    supplier_sku: row.supplier_sku || null,
                })),
        }));
        if (purchaseOrder) form.put(`/procurement/purchase-orders/${purchaseOrder.id}`, { preserveScroll: true });
        else form.post('/procurement/purchase-orders', { preserveScroll: true });
    };

    const generalErrors = [errors.status, errors.lines, errors.purchase_order, errors.client_operation_id].filter(Boolean);
    // Position of each row in the payload (locked lines are not sent): the server indexes its errors that way.
    const payloadKeys = rows.filter((row) => !row.locked).map((row) => row.key);

    return (
        <ProcurementLayout>
            <Head title={title} />
            <div className="mb-3 text-sm">
                <Link href={backUrl} className="text-ink-muted hover:text-ink">
                    ← {purchaseOrder ? <bdi>{purchaseOrder.purchase_order_number}</bdi> : t('purchaseOrders.title')}
                </Link>
            </div>
            <PageHeader title={title} description={purchaseOrder ? purchaseOrder.purchase_order_number : t('po.form.description')} />
            <SandboxProcurementBadge />

            {purchaseOrder?.rejection_reason && (
                <Alert tone="warning" title={t('po.approval.rejectedTitle')} className="mb-4">
                    <span className="whitespace-pre-line">{purchaseOrder.rejection_reason}</span>
                </Alert>
            )}
            {!purchaseOrder && store_id === null && (
                <Alert tone="warning" className="mb-4">
                    {t('po.form.noStore')}
                </Alert>
            )}
            {generalErrors.length > 0 && (
                <Alert tone="danger" className="mb-4">
                    {generalErrors.join(' ')}
                </Alert>
            )}

            <form onSubmit={submit} className="space-y-6">
                <section className="surface-card p-5">
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <SelectField
                            label={t('purchaseOrders.supplier')}
                            required
                            disabled={supplierPinned}
                            hint={supplierPinned ? t('po.form.supplierPinned') : undefined}
                            value={form.data.supplier_id}
                            onChange={(e) => changeSupplier(e.target.value)}
                            error={errors.supplier_id}
                        >
                            <option value="">{t('po.form.chooseSupplier')}</option>
                            {purchaseOrder && !suppliers.some((s) => s.id === purchaseOrder.supplier_id) && (
                                <option value={purchaseOrder.supplier_id}>{purchaseOrder.supplier?.name ?? `#${purchaseOrder.supplier_id}`}</option>
                            )}
                            {suppliers.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </SelectField>
                        <TextField label={t('po.form.currency')} value={currency ?? '—'} readOnly />
                        {foreignCurrency && (
                            <>
                                <TextField
                                    label={t('exchangeRate.label').replace('{base}', baseCurrency)}
                                    inputMode="decimal"
                                    dir="ltr"
                                    hint={t('exchangeRate.hint.order').replace('{currency}', currency).replace('{base}', baseCurrency)}
                                    value={form.data.exchange_rate}
                                    onChange={(e) => form.setData('exchange_rate', e.target.value)}
                                    error={errors.exchange_rate}
                                />
                                <DateField
                                    label={t('exchangeRate.date')}
                                    max={new Date().toISOString().slice(0, 10)}
                                    value={form.data.exchange_rate_date}
                                    onChange={(value) => form.setData('exchange_rate_date', value)}
                                    error={errors.exchange_rate_date}
                                />
                            </>
                        )}
                        <DateField
                            label={t('purchaseOrders.expectedDelivery')}
                            value={form.data.expected_delivery_date}
                            onChange={(value) => form.setData('expected_delivery_date', value)}
                            error={errors.expected_delivery_date}
                        />
                        <TextField
                            label={t('po.form.freight')}
                            inputMode="decimal"
                            value={form.data.freight_ht}
                            onChange={(e) => form.setData('freight_ht', e.target.value)}
                            error={errors.freight_ht}
                        />
                        <TextAreaField
                            label={t('purchaseOrders.notes')}
                            maxLength={2000}
                            className="sm:col-span-2 lg:col-span-4"
                            value={form.data.notes}
                            onChange={(e) => form.setData('notes', e.target.value)}
                            error={errors.notes}
                        />
                    </div>
                </section>

                <section className="surface-card">
                    <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('purchaseOrders.lines')}</h2>
                    <ul className="divide-y divide-line">
                        {rows.map((row) => {
                            const amounts = lineAmounts(row);
                            const lineTotal = amounts && currency ? formatMoney(fromUnits(amounts.net), currency) : '—';

                            if (row.locked) {
                                return (
                                    <li key={row.key} className="px-5 py-4 text-sm">
                                        <p className="font-medium text-ink">{variantLabel(row.variant)}</p>
                                        <p className="mt-0.5 text-xs text-ink-muted">
                                            {t(demandKey[row.demand_type])} · {t('purchaseOrders.quantity')} <bdi>{row.quantity}</bdi> · {t('purchaseOrders.unitPrice')}{' '}
                                            <bdi>{row.unit_price || '—'}</bdi> · {t('po.form.discount')} <bdi>{row.discount_rate || '0'}</bdi> · {t('po.form.vat')}{' '}
                                            <bdi>{row.tax_rate || '—'}</bdi> · {t('po.form.lineTotal')} <bdi>{lineTotal}</bdi>
                                        </p>
                                        <p className="mt-1 text-xs text-ink-faint">{t('po.form.lockedLine')}</p>
                                    </li>
                                );
                            }

                            const index = payloadKeys.indexOf(row.key);
                            const error = (field: string) => errors[`lines.${index}.${field}`];

                            return (
                                <li key={row.key} className="px-5 py-4">
                                    <div className="grid grid-cols-2 gap-3 md:grid-cols-6">
                                        <div className="col-span-2 md:col-span-4">
                                            <VariantSearch
                                                value={row.variant}
                                                supplierId={form.data.supplier_id}
                                                currency={currency}
                                                includeInactive={row.demand_type === 'new_product'}
                                                quantity={row.quantity}
                                                error={error('product_variant_id') ?? error('id')}
                                                onSelect={(hit) =>
                                                    patchRow(row.key, {
                                                        variant: hit ? { id: hit.id, sku: hit.sku, label: hit.label, product_name: hit.product_name } : null,
                                                        variant_tax: hit?.tax_rate ?? null,
                                                        tax_rate: editablePrice(hit?.tax_rate ?? null),
                                                        unit_price: editablePrice(hit?.catalog?.unit_price ?? null),
                                                        from_catalog: Boolean(hit?.catalog?.unit_price),
                                                        hint: hit?.catalog?.hint ?? null,
                                                    })
                                                }
                                            />
                                            {row.hint && <p className="mt-1 text-xs text-ink-muted">{row.hint}</p>}
                                            {row.demand_type === 'new_product' && (
                                                <Button type="button" size="sm" variant="secondary" className="mt-2" onClick={() => setNewProductRow(row.key)}>
                                                    {t('po.newProduct.button')}
                                                </Button>
                                            )}
                                        </div>
                                        <SelectField
                                            label={t('po.form.demandType')}
                                            className="col-span-2"
                                            value={row.demand_type}
                                            onChange={(e) => patchRow(row.key, { demand_type: e.target.value as DemandType })}
                                            error={error('demand_type')}
                                        >
                                            {demand_types.map((type) => (
                                                <option key={type} value={type}>
                                                    {t(demandKey[type])}
                                                </option>
                                            ))}
                                        </SelectField>
                                        <TextField
                                            label={t('purchaseOrders.quantity')}
                                            inputMode="decimal"
                                            required
                                            value={row.quantity}
                                            onChange={(e) => patchRow(row.key, { quantity: e.target.value })}
                                            error={error('quantity')}
                                        />
                                        <TextField
                                            label={t('purchaseOrders.unitPrice')}
                                            inputMode="decimal"
                                            value={row.unit_price}
                                            onChange={(e) => patchRow(row.key, { unit_price: e.target.value, from_catalog: false })}
                                            error={error('unit_price')}
                                        />
                                        <TextField
                                            label={t('po.form.discount')}
                                            inputMode="decimal"
                                            value={row.discount_rate}
                                            onChange={(e) => patchRow(row.key, { discount_rate: e.target.value })}
                                            error={error('discount_rate')}
                                        />
                                        <TextField
                                            label={t('po.form.vat')}
                                            inputMode="decimal"
                                            value={row.tax_rate}
                                            onChange={(e) => patchRow(row.key, { tax_rate: e.target.value })}
                                            error={error('tax_rate')}
                                        />
                                        <TextField
                                            label={t('po.form.supplierSku')}
                                            maxLength={100}
                                            className="col-span-2"
                                            value={row.supplier_sku}
                                            onChange={(e) => patchRow(row.key, { supplier_sku: e.target.value })}
                                            error={error('supplier_sku')}
                                        />
                                    </div>
                                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                                        <p className="text-sm text-ink-muted">
                                            {t('po.form.lineTotal')} <bdi className="font-semibold tabular-nums text-ink">{lineTotal}</bdi>
                                        </p>
                                        <Button type="button" size="sm" variant="ghost" onClick={() => removeRow(row.key)}>
                                            {t('common.remove')}
                                        </Button>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                    <div className="border-t border-line px-5 py-3">
                        <Button type="button" size="sm" variant="secondary" onClick={() => form.setData('lines', [...rows, emptyRow()])}>
                            {t('po.form.addLine')}
                        </Button>
                    </div>
                </section>

                <section className="surface-card ms-auto w-full p-5 sm:max-w-sm">
                    <dl className="space-y-1.5 text-sm tabular-nums">
                        {(
                            [
                                ['po.totals.subtotal', money(subtotal)],
                                ['po.totals.discount', money(discount)],
                                ['po.totals.freight', currency ? formatMoney(fromUnits(freight), currency) : '—'],
                                ['po.totals.tax', money(tax)],
                            ] as const
                        ).map(([label, value]) => (
                            <div key={label} className="flex justify-between gap-4">
                                <dt className="text-ink-muted">{t(label)}</dt>
                                <dd className="text-ink">
                                    <bdi>{value}</bdi>
                                </dd>
                            </div>
                        ))}
                        <div className="flex justify-between gap-4 border-t border-line pt-2 text-base font-semibold text-ink">
                            <dt>{t('po.totals.total')}</dt>
                            <dd>
                                <bdi>{money(net + freight + tax)}</bdi>
                            </dd>
                        </div>
                    </dl>
                    {unpriced && <p className="mt-2 text-xs text-warning">{t('po.totals.missingPrice')}</p>}
                </section>

                <div className="flex flex-wrap justify-end gap-2">
                    <ButtonLink href={backUrl} variant="secondary">
                        {t('common.cancel')}
                    </ButtonLink>
                    <Button type="submit" loading={form.processing} disabled={!purchaseOrder && store_id === null}>
                        {t('po.form.save')}
                    </Button>
                </div>
            </form>

            {/* Outside the order form: the dialog has a form of its own. */}
            {newProductRow !== null && (
                <NewProductDialog
                    onClose={() => setNewProductRow(null)}
                    onCreated={(hit) => {
                        const row = rows.find((candidate) => candidate.key === newProductRow);
                        patchRow(newProductRow, {
                            variant: { id: hit.id, sku: hit.sku, label: hit.label, product_name: hit.product_name },
                            variant_tax: hit.tax_rate,
                            tax_rate: editablePrice(hit.tax_rate),
                            unit_price: row?.from_catalog ? '' : (row?.unit_price ?? ''),
                            from_catalog: false,
                            hint: t('po.newProduct.hint'),
                        });
                        setNewProductRow(null);
                    }}
                />
            )}
        </ProcurementLayout>
    );
}

function variantLabel(variant: Variant | null): string {
    if (!variant) return '—';

    return [variant.product_name, variant.label].filter(Boolean).join(' · ') || `#${variant.id}`;
}

const toOption = (variant: Variant): SelectOption => ({ value: String(variant.id), label: variantLabel(variant), description: variant.sku ?? undefined });

/** Debounced server-side article search (min 2 characters), on the shared keyboard-operable SearchableSelect. */
function VariantSearch({
    value,
    supplierId,
    currency,
    includeInactive,
    quantity,
    error,
    onSelect,
}: {
    value: Variant | null;
    supplierId: string;
    currency: string | null;
    includeInactive: boolean;
    quantity: string;
    error?: string;
    onSelect: (hit: VariantHit | null) => void;
}) {
    const { t } = useI18n();
    const [query, setQuery] = useState('');
    const [hits, setHits] = useState<VariantHit[]>([]);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    // PUR-UAT-FIX-01: the general catalogue by default (a new supplier stays possible); optionally this supplier's articles.
    const [supplierOnly, setSupplierOnly] = useState(false);
    // Only a quantity the server accepts is sent; the catalogue hint follows it.
    const searchQuantity = (toUnits(quantity) ?? 0n) > 0n ? normalizePriceInput(quantity) : '';

    useEffect(() => {
        const term = query.trim();
        setHits([]);
        setFailed(false);
        if (term.length < 2) {
            setLoading(false);
            return;
        }
        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(async () => {
            const params = new URLSearchParams({ q: term, include_inactive: includeInactive ? '1' : '0' });
            if (supplierId) params.set('supplier_id', supplierId);
            if (supplierId && supplierOnly) params.set('supplier_only', '1');
            if (currency) params.set('currency_code', currency);
            if (searchQuantity) params.set('quantity', searchQuantity);
            try {
                const response = await fetch(`/procurement/purchase-orders/variant-search?${params}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error(String(response.status));
                const json = (await response.json()) as { data?: VariantHit[] };
                setHits(json.data ?? []);
            } catch (caught) {
                if ((caught as { name?: string }).name === 'AbortError') return;
                setFailed(true);
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 250);
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [query, supplierId, currency, includeInactive, searchQuantity, supplierOnly]);

    const options = useMemo(() => {
        const list = hits.map((hit) => {
            const option = toOption(hit);
            return hit.known_supplier ? { ...option, description: [option.description, t('po.form.knownSupplier')].filter(Boolean).join(' · ') } : option;
        });
        if (value && !list.some((option) => option.value === String(value.id))) list.unshift(toOption(value));
        return list;
    }, [hits, value, t]);

    return (
        <>
        <SearchableSelect
            label={t('purchaseOrders.article')}
            required
            options={options}
            value={value ? String(value.id) : null}
            onChange={(next) => onSelect(next === null ? null : (hits.find((hit) => String(hit.id) === next) ?? null))}
            onQueryChange={setQuery}
            loading={loading}
            placeholder={t('po.form.searchPlaceholder')}
            emptyLabel={failed ? t('po.form.searchError') : query.trim().length < 2 ? t('po.form.searchMin') : supplierOnly ? t('po.form.searchEmptySupplier') : t('po.form.searchEmpty')}
            error={error}
        />
        {supplierId && (
            <Checkbox className="mt-1 text-xs text-ink-muted" label={t('po.form.supplierOnly')} checked={supplierOnly} onChange={(event) => setSupplierOnly(event.target.checked)} />
        )}
        </>
    );
}

/** PUR-03 T08: creates an (inactive) article without leaving the order; the server checks products.create. */
function NewProductDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (hit: VariantHit) => void }) {
    const { t } = useI18n();
    const [values, setValues] = useState({ name: '', sku: '', label: '', price: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failure, setFailure] = useState('');
    const [processing, setProcessing] = useState(false);
    const formId = 'po-new-product-form';

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (processing) return;
        setProcessing(true);
        setErrors({});
        setFailure('');
        try {
            const response = await contactJson<{ data: VariantHit }>('/procurement/purchase-orders/new-product', 'POST', {
                name: values.name,
                variant: { sku: values.sku, label: values.label || null, public_price_ttc: normalizePriceInput(values.price) },
            });
            onCreated(response.data);
        } catch (caught) {
            const { status, errors: fieldErrors } = caught as ContactRequestError;
            if (status === 403) setFailure(t('po.newProduct.forbidden'));
            else if (status === 422 && fieldErrors) {
                const first = firstErrors(fieldErrors);
                const shown = ['name', 'variant.sku', 'variant.label', 'variant.public_price_ttc'];
                setErrors(first);
                setFailure(
                    Object.entries(first)
                        .filter(([key]) => !shown.includes(key))
                        .map(([, message]) => message)
                        .join(' '),
                );
            } else setFailure(t('po.newProduct.error'));
            setProcessing(false);
        }
    };

    const field = (key: keyof typeof values) => ({
        value: values[key],
        onChange: (e: { target: { value: string } }) => {
            const { value } = e.target;
            setValues((current) => ({ ...current, [key]: value }));
        },
    });

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t('po.newProduct.button')}
            description={t('po.newProduct.hint')}
            dismissible={!processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} loading={processing}>
                        {t('po.newProduct.create')}
                    </Button>
                </div>
            }
        >
            <form id={formId} onSubmit={submit} className="grid gap-4 px-4 py-4 sm:grid-cols-2 sm:px-6">
                {failure && (
                    <div className="sm:col-span-2">
                        <Alert tone="danger">{failure}</Alert>
                    </div>
                )}
                <TextField label={t('po.newProduct.name')} required maxLength={255} className="sm:col-span-2" error={errors.name} {...field('name')} />
                <TextField label={t('po.newProduct.sku')} required maxLength={255} error={errors['variant.sku']} {...field('sku')} />
                <TextField label={t('po.newProduct.label')} maxLength={255} error={errors['variant.label']} {...field('label')} />
                <TextField label={t('po.newProduct.publicPrice')} required inputMode="decimal" error={errors['variant.public_price_ttc']} {...field('price')} />
            </form>
        </Dialog>
    );
}
