import { calculateLine, calculateTotals } from '@/components/finance/supplier-invoices/math';
import { ErrorsAlert } from '@/components/procurement/SupplierDocumentDialogs';
import { Button, ButtonLink } from '@/components/ui/Button';
import { DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatMoney, formatQuantity } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';

const BASE = '/finance/supplier-credit-notes';

type Kind = 'return' | 'price' | 'other';
type ReturnOption = {
    id: number;
    number: string;
    supplier_id: number;
    purchase_order_id: number;
    currency_code: string | null;
    lines: { id: number; purchase_order_line_id: number; description: string; open: string; unit_price: string; tax_rate: string }[];
};
type OrderOption = {
    id: number;
    number: string;
    supplier_id: number;
    currency_code: string;
    lines: { id: number; product_variant_id: number | null; label: string; quantity: string; unit_price: string; tax_rate: string }[];
};
type SavedLine = {
    kind: Kind;
    description: string;
    supplier_return_line_id: number | null;
    purchase_order_line_id: number | null;
    product_variant_id: number | null;
    quantity: string;
    unit_price_ht: string;
    tax_rate_percent: string;
};
type Header = {
    supplier_id: number | null;
    supplier_return_id: number | null;
    purchase_order_id: number | null;
    supplier_invoice_id: number | null;
    currency_code: string | null;
};
type Props = {
    creditNote:
        | null
        | (Header & {
              id: number;
              internal_number: string;
              credit_note_number: string;
              credit_note_date: string | null;
              exchange_rate: string | null;
              exchange_rate_date: string | null;
              notes: string | null;
              row_version: number;
              lines: SavedLine[];
          });
    prefill: Header | null;
    suppliers: { id: number; name: string; default_currency_code: string | null }[];
    store: { id: number; name: string } | null;
    returns: ReturnOption[];
    orders: OrderOption[];
    taxRates: { id: number; name: string; rate: string }[];
    base_currency: string;
    today: string;
};
type Row = SavedLine & { key: number };

let sequence = 0;
const blank = (kind: Kind): Row => ({ key: ++sequence, kind, description: '', supplier_return_line_id: null, purchase_order_line_id: null, product_variant_id: null, quantity: '1', unit_price_ht: '', tax_rate_percent: '0' });
const returnRow = (line: ReturnOption['lines'][number]): Row => ({
    ...blank('return'),
    description: line.description,
    supplier_return_line_id: line.id,
    purchase_order_line_id: line.purchase_order_line_id,
    quantity: editablePrice(line.open),
    unit_price_ht: line.unit_price === '' ? '' : editablePrice(line.unit_price),
    tax_rate_percent: editablePrice(line.tax_rate),
});

export default function SupplierCreditNoteForm({ creditNote, prefill, suppliers, store, returns, orders, taxRates, base_currency: base, today }: Props) {
    const { t } = useI18n();
    const source = creditNote ?? prefill;
    const [header, setHeader] = useState({
        supplier_id: String(source?.supplier_id ?? ''),
        supplier_return_id: String(source?.supplier_return_id ?? ''),
        purchase_order_id: String(source?.purchase_order_id ?? ''),
        supplier_invoice_id: source?.supplier_invoice_id ?? null,
        currency_code: source?.currency_code ?? base,
        exchange_rate: creditNote?.exchange_rate ? editablePrice(creditNote.exchange_rate) : '',
        exchange_rate_date: creditNote?.exchange_rate_date ?? '',
        credit_note_number: creditNote?.credit_note_number ?? '',
        credit_note_date: creditNote?.credit_note_date ?? today,
        notes: creditNote?.notes ?? '',
    });
    const [rows, setRows] = useState<Row[]>(() => {
        if (creditNote) return creditNote.lines.map((line) => ({ ...line, key: ++sequence, quantity: editablePrice(line.quantity), unit_price_ht: editablePrice(line.unit_price_ht), tax_rate_percent: editablePrice(line.tax_rate_percent) }));
        const lines = returns.find((r) => r.id === prefill?.supplier_return_id)?.lines ?? [];
        return lines.length > 0 ? lines.map(returnRow) : [blank(prefill?.purchase_order_id ? 'price' : 'other')];
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    // A linked document fixes the supplier and the currency.
    const locked = Boolean(creditNote || header.supplier_return_id || header.purchase_order_id || header.supplier_invoice_id);
    const supplierReturns = returns.filter((r) => String(r.supplier_id) === header.supplier_id);
    const supplierOrders = orders.filter((o) => String(o.supplier_id) === header.supplier_id);
    const returnLines = supplierReturns
        .filter((r) => !header.supplier_return_id || String(r.id) === header.supplier_return_id)
        .filter((r) => !header.purchase_order_id || String(r.purchase_order_id) === header.purchase_order_id)
        .filter((r) => r.currency_code === header.currency_code)
        .flatMap((r) => r.lines.map((line) => ({ ...line, number: r.number })));
    const orderLines = supplierOrders
        .filter((o) => (!header.purchase_order_id || String(o.id) === header.purchase_order_id) && o.currency_code === header.currency_code)
        .flatMap((o) => o.lines.map((line) => ({ ...line, number: o.number })));
    const calculated = rows.map((row) => calculateLine(normalizePriceInput(row.quantity), normalizePriceInput(row.unit_price_ht), normalizePriceInput(row.tax_rate_percent)));
    const totals = calculateTotals(calculated, '0');

    const patch = (key: number, values: Partial<Row>) => setRows((current) => current.map((row) => (row.key === key ? { ...row, ...values } : row)));

    const chooseSupplier = (id: string) => {
        const supplier = suppliers.find((s) => String(s.id) === id);
        setHeader({ ...header, supplier_id: id, currency_code: supplier?.default_currency_code ?? base });
        setRows([blank('other')]);
    };
    const chooseReturn = (id: string) => {
        const chosen = returns.find((r) => String(r.id) === id);
        setHeader({ ...header, supplier_return_id: id, purchase_order_id: chosen ? String(chosen.purchase_order_id) : header.purchase_order_id, currency_code: chosen?.currency_code ?? header.currency_code });
        if (chosen) setRows(chosen.lines.map(returnRow));
    };
    const chooseOrder = (id: string) => {
        const chosen = orders.find((o) => String(o.id) === id);
        setHeader({ ...header, purchase_order_id: id, currency_code: chosen?.currency_code ?? header.currency_code });
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        const payload = {
            ...header,
            supplier_id: header.supplier_id,
            store_id: store?.id ?? null,
            supplier_return_id: header.supplier_return_id || null,
            purchase_order_id: header.purchase_order_id || null,
            exchange_rate: header.currency_code === base ? null : normalizePriceInput(header.exchange_rate) || null,
            exchange_rate_date: header.currency_code === base ? null : header.exchange_rate_date || null,
            row_version: creditNote?.row_version ?? null,
            lines: rows.map(({ key: _key, ...row }) => ({
                ...row,
                quantity: normalizePriceInput(row.quantity),
                unit_price_ht: normalizePriceInput(row.unit_price_ht),
                tax_rate_percent: normalizePriceInput(row.tax_rate_percent) || '0',
            })),
        };
        const options = {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: (bag: Record<string, string>) => setErrors(bag),
        };
        if (creditNote) router.put(`${BASE}/${creditNote.id}`, payload, options);
        else router.post(BASE, payload, options);
    };

    const title = creditNote ? creditNote.internal_number : t('supplierCreditNotes.new');

    return (
        <ApplicationShell wide>
            <Head title={title} />
            <PageHeader title={title} description={store?.name} actions={<ButtonLink href={creditNote ? `${BASE}/${creditNote.id}` : BASE} variant="secondary">{t('common.cancel')}</ButtonLink>} />
            <ErrorsAlert errors={errors} />
            <form onSubmit={submit} className="space-y-6">
                <section className="surface-card grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
                    <SelectField label={t('supplierCreditNotes.col.supplier')} required disabled={locked} value={header.supplier_id} onChange={(e) => chooseSupplier(e.target.value)} error={errors.supplier_id}>
                        <option value="">{t('supplierCreditNotes.choose')}</option>
                        {suppliers.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}
                            </option>
                        ))}
                    </SelectField>
                    <SelectField label={t('supplierCreditNotes.linkedReturn')} value={header.supplier_return_id} onChange={(e) => chooseReturn(e.target.value)} error={errors.supplier_return_id}>
                        <option value="">{t('supplierCreditNotes.none')}</option>
                        {supplierReturns.map((r) => (
                            <option key={r.id} value={r.id}>
                                {r.number}
                            </option>
                        ))}
                    </SelectField>
                    <SelectField label={t('supplierCreditNotes.linkedOrder')} disabled={Boolean(header.supplier_return_id)} value={header.purchase_order_id} onChange={(e) => chooseOrder(e.target.value)} error={errors.purchase_order_id}>
                        <option value="">{t('supplierCreditNotes.none')}</option>
                        {supplierOrders.map((o) => (
                            <option key={o.id} value={o.id}>
                                {o.number}
                            </option>
                        ))}
                    </SelectField>
                    <TextField label={t('supplierCreditNotes.col.supplierNumber')} required maxLength={64} value={header.credit_note_number} onChange={(e) => setHeader({ ...header, credit_note_number: e.target.value })} error={errors.credit_note_number} />
                    <DateField label={t('supplierCreditNotes.col.date')} required max={today} value={header.credit_note_date} onChange={(value) => setHeader({ ...header, credit_note_date: value })} error={errors.credit_note_date} />
                    <TextField label={t('supplierCreditNotes.currency')} required maxLength={3} disabled={Boolean(header.supplier_return_id || header.purchase_order_id || header.supplier_invoice_id)} value={header.currency_code} onChange={(e) => setHeader({ ...header, currency_code: e.target.value.toUpperCase() })} error={errors.currency_code} />
                    {header.currency_code !== base && (
                        <>
                            <TextField label={`${t('supplierCreditNotes.exchangeRate')} (${base})`} inputMode="decimal" value={header.exchange_rate} onChange={(e) => setHeader({ ...header, exchange_rate: e.target.value })} error={errors.exchange_rate} />
                            <DateField label={t('exchangeRate.date')} max={today} value={header.exchange_rate_date} onChange={(value) => setHeader({ ...header, exchange_rate_date: value })} error={errors.exchange_rate_date} />
                        </>
                    )}
                    <TextAreaField className="sm:col-span-2 lg:col-span-4" label={t('supplierCreditNotes.notes')} maxLength={5000} value={header.notes} onChange={(e) => setHeader({ ...header, notes: e.target.value })} />
                </section>

                <section className="surface-card p-5">
                    <h2 className="text-base font-semibold text-ink">{t('supplierCreditNotes.lines')}</h2>
                    <ul className="mt-3 divide-y divide-line">
                        {rows.map((row, index) => {
                            const error = (field: string) => errors[`lines.${index}.${field}`];
                            return (
                                <li key={row.key} className="grid gap-3 py-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <SelectField label={t('supplierCreditNotes.kind')} value={row.kind} onChange={(e) => patch(row.key, { ...blank(e.target.value as Kind), key: row.key })} error={error('kind')}>
                                        {(['return', 'price', 'other'] as const).map((kind) => (
                                            <option key={kind} value={kind}>
                                                {t(`supplierCreditNotes.kind.${kind}`)}
                                            </option>
                                        ))}
                                    </SelectField>
                                    {row.kind === 'return' && (
                                        <SelectField
                                            label={t('supplierCreditNotes.returnLine')}
                                            value={String(row.supplier_return_line_id ?? '')}
                                            onChange={(e) => {
                                                const line = returnLines.find((l) => String(l.id) === e.target.value);
                                                patch(row.key, line ? { ...returnRow(line), key: row.key } : { supplier_return_line_id: null });
                                            }}
                                            error={error('supplier_return_line_id')}
                                        >
                                            <option value="">{t('supplierCreditNotes.choose')}</option>
                                            {returnLines.map((line) => (
                                                <option key={line.id} value={line.id}>
                                                    {line.number} · {line.description} ({formatQuantity(line.open)})
                                                </option>
                                            ))}
                                        </SelectField>
                                    )}
                                    {row.kind === 'price' && (
                                        <SelectField
                                            label={t('supplierCreditNotes.orderLine')}
                                            value={String(row.purchase_order_line_id ?? '')}
                                            onChange={(e) => {
                                                const line = orderLines.find((l) => String(l.id) === e.target.value);
                                                patch(row.key, {
                                                    purchase_order_line_id: line?.id ?? null,
                                                    product_variant_id: line?.product_variant_id ?? null,
                                                    description: line ? `${line.number} · ${line.label}`.slice(0, 255) : '',
                                                    quantity: line ? editablePrice(line.quantity) : '1',
                                                    tax_rate_percent: line ? editablePrice(line.tax_rate) : '0',
                                                });
                                            }}
                                            error={error('purchase_order_line_id') ?? error('product_variant_id')}
                                        >
                                            <option value="">{t('supplierCreditNotes.choose')}</option>
                                            {orderLines.map((line) => (
                                                <option key={line.id} value={line.id}>
                                                    {line.number} · {line.label}
                                                </option>
                                            ))}
                                        </SelectField>
                                    )}
                                    <TextField className={row.kind === 'other' ? 'lg:col-span-3' : 'lg:col-span-2'} label={t('supplierCreditNotes.lineDescription')} maxLength={255} value={row.description} onChange={(e) => patch(row.key, { description: e.target.value })} error={error('description')} />
                                    <TextField label={t('supplierCreditNotes.quantity')} required inputMode="decimal" value={row.quantity} onChange={(e) => patch(row.key, { quantity: e.target.value })} error={error('quantity')} />
                                    <TextField label={t(row.kind === 'price' ? 'supplierCreditNotes.unitRebate' : 'supplierCreditNotes.unitPrice')} required inputMode="decimal" value={row.unit_price_ht} onChange={(e) => patch(row.key, { unit_price_ht: e.target.value })} error={error('unit_price_ht')} />
                                    <TextField label={t('supplierCreditNotes.taxRate')} inputMode="decimal" list="credit-note-tax-rates" value={row.tax_rate_percent} onChange={(e) => patch(row.key, { tax_rate_percent: e.target.value })} error={error('tax_rate_percent')} />
                                    <div className="flex items-end justify-between gap-2 text-sm">
                                        <span className="tabular-nums text-ink">{calculated[index] ? formatMoney(calculated[index]!.line_ttc, header.currency_code) : '—'}</span>
                                        {rows.length > 1 && (
                                            <Button type="button" size="sm" variant="ghost" onClick={() => setRows(rows.filter((other) => other.key !== row.key))}>
                                                {t('supplierCreditNotes.removeLine')}
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                    <datalist id="credit-note-tax-rates">
                        {taxRates.map((rate) => (
                            <option key={rate.id} value={editablePrice(rate.rate)}>
                                {rate.name}
                            </option>
                        ))}
                    </datalist>
                    <Button type="button" size="sm" variant="secondary" onClick={() => setRows([...rows, blank('other')])}>
                        {t('supplierCreditNotes.addLine')}
                    </Button>
                    <dl className="mt-4 space-y-1 text-end text-sm">
                        <div>
                            <dt className="inline text-ink-muted">{t('supplierCreditNotes.subtotalHt')} : </dt>
                            <dd className="inline tabular-nums">{formatMoney(totals.subtotal_ht, header.currency_code)}</dd>
                        </div>
                        <div>
                            <dt className="inline text-ink-muted">{t('supplierCreditNotes.totalTva')} : </dt>
                            <dd className="inline tabular-nums">{formatMoney(totals.total_tva, header.currency_code)}</dd>
                        </div>
                        <div className="font-semibold">
                            <dt className="inline">{t('supplierCreditNotes.col.total')} : </dt>
                            <dd className="inline tabular-nums">{formatMoney(totals.total_ttc, header.currency_code)}</dd>
                        </div>
                    </dl>
                </section>

                <div className="flex justify-end">
                    <Button type="submit" disabled={!header.supplier_id || !header.credit_note_number.trim()} loading={processing}>
                        {t('supplierCreditNotes.saveDraft')}
                    </Button>
                </div>
            </form>
        </ApplicationShell>
    );
}
