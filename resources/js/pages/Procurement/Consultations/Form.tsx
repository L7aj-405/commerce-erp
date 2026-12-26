import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Checkbox, DateField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { SearchableSelect } from '@/components/ui/SearchableSelect';
import type { SelectOption } from '@/components/ui/SearchableSelect';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatQuantity } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { newOperationId } from '@/utils/uuid';
import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';

type Supplier = { id: number; name: string; default_currency_code: string | null };
type Variant = { id: number; sku: string | null; label: string | null; product_name: string | null };
type Consultation = {
    id: number;
    consultation_number: string;
    status: string;
    currency_code: string;
    reply_by: string | null;
    notes: string | null;
    updated_at: string | null;
    lines: { id: number; quantity: string; note: string | null; purchase_request_line_id: number | null; variant: Variant }[];
    suppliers: { id: number; name: string | null; currency_code: string | null }[];
};
type Props = { consultation: Consultation | null; suppliers: Supplier[]; defaultCurrency: string };
type Row = { key: string; variant: Variant; quantity: string; note: string; purchase_request_line_id: number | null };

const MAX_SUPPLIERS = 20;
const MAX_LINES = 200;

const variantLabel = (variant: Variant) => [variant.product_name, variant.label].filter(Boolean).join(' · ') || `#${variant.id}`;

export default function ConsultationForm({ consultation, suppliers, defaultCurrency }: Props) {
    const { t } = useI18n();
    /* A sent consultation freezes its currency and lines; suppliers can only be added (server rule). */
    const sent = consultation?.status === 'sent';
    const invited = consultation?.suppliers.map((s) => s.id) ?? [];
    const form = useForm({
        currency_code: consultation?.currency_code ?? defaultCurrency,
        reply_by: consultation?.reply_by ?? '',
        notes: consultation?.notes ?? '',
        supplier_ids: invited,
        lines: (consultation?.lines.map((line) => ({
            key: String(line.id),
            variant: line.variant,
            quantity: editablePrice(line.quantity),
            note: line.note ?? '',
            purchase_request_line_id: line.purchase_request_line_id,
        })) ?? []) as Row[],
    });
    const errors = form.errors as Record<string, string>;
    const rows: Row[] = form.data.lines;
    const selected: number[] = form.data.supplier_ids;
    const currency = form.data.currency_code.trim().toUpperCase();
    const backUrl = consultation ? `/procurement/consultations/${consultation.id}` : '/procurement/consultations';
    const title = consultation ? t('cons.editTitle') : t('cons.new');

    /* An invited supplier that is no longer in the active list stays visible. */
    const supplierList: Supplier[] = [
        ...suppliers,
        ...(consultation?.suppliers ?? [])
            .filter((row) => !suppliers.some((s) => s.id === row.id))
            .map((row) => ({ id: row.id, name: row.name ?? `#${row.id}`, default_currency_code: row.currency_code })),
    ];

    const patchRow = (key: string, patch: Partial<Row>) =>
        form.setData((data) => ({ ...data, lines: data.lines.map((row: Row) => (row.key === key ? { ...row, ...patch } : row)) }));

    const addLine = (variant: Variant) =>
        form.setData((data) => ({
            ...data,
            lines: [...data.lines, { key: newOperationId(), variant, quantity: '1', note: '', purchase_request_line_id: null }],
        }));

    const removeLine = (key: string) => {
        // Server errors are indexed by position: they no longer match once a line is gone.
        form.clearErrors();
        form.setData((data) => ({ ...data, lines: data.lines.filter((row: Row) => row.key !== key) }));
    };

    const toggleSupplier = (id: number, checked: boolean) => {
        form.clearErrors();
        form.setData('supplier_ids', checked ? [...selected, id] : selected.filter((other) => other !== id));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            reply_by: data.reply_by || null,
            notes: data.notes || null,
            supplier_ids: data.supplier_ids,
            ...(consultation ? { expected_updated_at: consultation.updated_at } : {}),
            ...(sent
                ? {}
                : {
                      currency_code: data.currency_code.trim().toUpperCase() || null,
                      lines: data.lines.map((row: Row) => ({
                          product_variant_id: row.variant.id,
                          quantity: normalizePriceInput(row.quantity),
                          note: row.note || null,
                          purchase_request_line_id: row.purchase_request_line_id,
                      })),
                  }),
        }));
        if (consultation) form.put(`/procurement/consultations/${consultation.id}`, { preserveScroll: true });
        else form.post('/procurement/consultations', { preserveScroll: true });
    };

    const generalErrors = [errors.status, errors.lines, errors.supplier_ids, errors.expected_updated_at, errors.store_id].filter(Boolean);
    const supplierErrors = Object.entries(errors)
        .filter(([key]) => key.startsWith('supplier_ids.'))
        .map(([, message]) => message);

    return (
        <ProcurementLayout>
            <Head title={title} />
            <div className="mb-3 text-sm">
                <Link href={backUrl} className="text-ink-muted hover:text-ink">
                    ← {consultation ? <bdi>{consultation.consultation_number}</bdi> : t('cons.title')}
                </Link>
            </div>
            <PageHeader title={title} description={consultation ? consultation.consultation_number : t('cons.formDescription')} />

            {sent && (
                <Alert tone="info" className="mb-4">
                    {t('cons.sentLocked')}
                </Alert>
            )}
            {generalErrors.length > 0 && (
                <Alert tone="danger" className="mb-4">
                    {generalErrors.join(' ')}
                </Alert>
            )}

            <form onSubmit={submit} className="space-y-6">
                <section className="surface-card p-5">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <TextField
                            label={t('po.form.currency')}
                            maxLength={3}
                            dir="ltr"
                            readOnly={sent}
                            value={form.data.currency_code}
                            onChange={(e) => form.setData('currency_code', e.target.value.toUpperCase())}
                            error={errors.currency_code}
                        />
                        <DateField label={t('cons.replyBy')} value={form.data.reply_by} onChange={(value) => form.setData('reply_by', value)} error={errors.reply_by} />
                        <TextAreaField
                            label={t('purchaseOrders.notes')}
                            maxLength={2000}
                            className="sm:col-span-2"
                            value={form.data.notes}
                            onChange={(e) => form.setData('notes', e.target.value)}
                            error={errors.notes}
                        />
                    </div>
                </section>

                <section className="surface-card">
                    <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('cons.articles')}</h2>
                    {rows.length === 0 ? (
                        <p className="px-5 py-6 text-center text-sm text-ink-muted">{t('cons.noLines')}</p>
                    ) : (
                        <ul className="divide-y divide-line">
                            {rows.map((row, index) => (
                                <li key={row.key} className="px-5 py-4">
                                    <p className="text-sm font-medium text-ink">{variantLabel(row.variant)}</p>
                                    {row.variant.sku && <bdi className="block text-xs text-ink-muted">{row.variant.sku}</bdi>}
                                    {sent ? (
                                        <p className="mt-1 text-sm text-ink-muted">
                                            {t('purchaseOrders.quantity')} <bdi className="tabular-nums">{formatQuantity(row.quantity)}</bdi>
                                            {row.note && <span className="block whitespace-pre-line">{row.note}</span>}
                                        </p>
                                    ) : (
                                        <>
                                            <div className="mt-2 grid gap-3 sm:grid-cols-[10rem_1fr_auto] sm:items-end">
                                                <TextField
                                                    label={t('purchaseOrders.quantity')}
                                                    inputMode="decimal"
                                                    required
                                                    value={row.quantity}
                                                    onChange={(e) => patchRow(row.key, { quantity: e.target.value })}
                                                    error={errors[`lines.${index}.quantity`]}
                                                />
                                                <TextField
                                                    label={t('cons.lineNote')}
                                                    maxLength={1000}
                                                    value={row.note}
                                                    onChange={(e) => patchRow(row.key, { note: e.target.value })}
                                                    error={errors[`lines.${index}.note`]}
                                                />
                                                <Button type="button" variant="ghost" onClick={() => removeLine(row.key)}>
                                                    {t('common.remove')}
                                                </Button>
                                            </div>
                                            {(errors[`lines.${index}.product_variant_id`] ?? errors[`lines.${index}.purchase_request_line_id`]) && (
                                                <p role="alert" className="mt-1 text-sm text-danger">
                                                    {errors[`lines.${index}.product_variant_id`] ?? errors[`lines.${index}.purchase_request_line_id`]}
                                                </p>
                                            )}
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {!sent && rows.length < MAX_LINES && (
                        <div className="border-t border-line px-5 py-4">
                            <VariantPicker onPick={addLine} />
                        </div>
                    )}
                </section>

                <fieldset className="surface-card p-5">
                    <legend className="sr-only">{t('cons.invited')}</legend>
                    <p aria-hidden="true" className="text-sm font-semibold text-ink">
                        {t('cons.invited')} <bdi className="tabular-nums text-ink-muted">({selected.length}/{MAX_SUPPLIERS})</bdi>
                    </p>
                    {supplierList.length === 0 ? (
                        <p className="mt-2 text-sm text-ink-muted">{t('cons.noSuppliers')}</p>
                    ) : (
                        <ul className="mt-3 grid max-h-80 gap-x-4 gap-y-1 overflow-y-auto sm:grid-cols-2 lg:grid-cols-3">
                            {supplierList.map((supplier) => {
                                const checked = selected.includes(supplier.id);
                                const supplierCurrency = (supplier.default_currency_code || defaultCurrency).toUpperCase();

                                return (
                                    <li key={supplier.id}>
                                        <Checkbox
                                            label={
                                                <span>
                                                    {supplier.name} <bdi className="text-xs text-ink-muted">{supplierCurrency}</bdi>
                                                </span>
                                            }
                                            checked={checked}
                                            disabled={(sent && invited.includes(supplier.id)) || (!checked && selected.length >= MAX_SUPPLIERS)}
                                            onChange={(e) => toggleSupplier(supplier.id, e.target.checked)}
                                        />
                                        {checked && supplierCurrency !== currency && <span className="block text-xs text-warning">{t('cons.currencyMismatch')}</span>}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {supplierErrors.length > 0 && (
                        <p role="alert" className="mt-2 text-sm text-danger">
                            {supplierErrors.join(' ')}
                        </p>
                    )}
                </fieldset>

                <div className="flex flex-wrap justify-end gap-2">
                    <ButtonLink href={backUrl} variant="secondary">
                        {t('common.cancel')}
                    </ButtonLink>
                    <Button type="submit" loading={form.processing} disabled={!sent && rows.length === 0}>
                        {t('common.save')}
                    </Button>
                </div>
            </form>
        </ProcurementLayout>
    );
}

/** Debounced article search (min 2 characters), same endpoint as the purchase-order form; each pick adds a line. */
function VariantPicker({ onPick }: { onPick: (variant: Variant) => void }) {
    const { t } = useI18n();
    const [query, setQuery] = useState('');
    const [hits, setHits] = useState<Variant[]>([]);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const term = query.trim();
        setFailed(false);
        if (term.length < 2) {
            setLoading(false);
            return;
        }
        setHits([]);
        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(async () => {
            const params = new URLSearchParams({ q: term, include_inactive: '1' });
            try {
                const response = await fetch(`/procurement/purchase-orders/variant-search?${params}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error(String(response.status));
                const json = (await response.json()) as { data?: Variant[] };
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
    }, [query]);

    const options: SelectOption[] = hits.map((hit) => ({ value: String(hit.id), label: variantLabel(hit), description: hit.sku ?? undefined }));

    return (
        <SearchableSelect
            label={t('cons.addArticle')}
            options={query.trim().length < 2 ? [] : options}
            value={null}
            onChange={(next) => {
                const hit = hits.find((candidate) => String(candidate.id) === next);
                if (hit) onPick({ id: hit.id, sku: hit.sku, label: hit.label, product_name: hit.product_name });
                setQuery('');
            }}
            onQueryChange={setQuery}
            loading={loading}
            placeholder={t('po.form.searchPlaceholder')}
            emptyLabel={failed ? t('po.form.searchError') : query.trim().length < 2 ? t('po.form.searchMin') : t('po.form.searchEmpty')}
        />
    );
}
