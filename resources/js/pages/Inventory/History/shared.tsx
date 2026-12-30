import { Alert } from '@/components/ui/Alert';
import { SelectField, TextField } from '@/components/ui/form';
import { Badge, type StatusVariant } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatMoney, formatQuantity, formatRoundingDifference } from '@/utils/format';
import { Link, router, usePage } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';

/* INV-02: helpers of the history pages. Amounts are decimal strings; an unknown figure is named, never shown as zero. */

export type Option = { id: number; name: string };
export type Can = { values: boolean; movements: boolean; close: boolean; reopen: boolean };
export type Identity = {
    product_variant_id: number;
    product_id: number | null;
    warehouse_id: number | null;
    warehouse: string | null;
    sku: string | null;
    reference: string | null;
    brand: string | null;
    designation: string | null;
};
export type Shared = { warehouses: Option[]; brands: Option[]; categories: Option[]; base_currency: string; can: Can };

export function Unknown() {
    const { t } = useI18n();

    return <span className="text-ink-muted">{t('invHist.unknown')}</span>;
}

export function Qty({ value }: { value: string | null | undefined }) {
    if (value === null || value === undefined) return <Unknown />;

    return (
        <bdi dir="ltr" className="tabular-nums">
            {formatQuantity(value)}
        </bdi>
    );
}

/** A NULL value over an empty quantity is just nothing; over stock it is unknown. */
export function Money({ value, currency, unit = false, empty = false }: { value: string | null | undefined; currency: string; unit?: boolean; empty?: boolean }) {
    if (value === null || value === undefined) return empty ? <span className="text-ink-muted">—</span> : <Unknown />;

    return (
        <bdi dir="ltr" className="tabular-nums">
            {unit ? formatRoundingDifference(value, currency) : formatMoney(value, currency)}
        </bdi>
    );
}

export const isZero = (value: string | null | undefined): boolean => !/[1-9]/.test(value ?? '');

/** "Untracked" (no valuation history) and "unvalued" (tracked, cost unknown) are different states. */
export function ValuationBadges({ status }: { status: string | null | undefined }) {
    const { t } = useI18n();
    if (!status) return <span className="text-ink-muted">—</span>;

    return (
        <span className="flex flex-wrap gap-1">
            {status === 'valued' && (
                <Badge size="sm" variant="success">
                    {t('invHist.status.valued')}
                </Badge>
            )}
            {(status === 'unvalued' || status === 'mixed') && (
                <Badge size="sm" variant="warning">
                    {t('invHist.status.unvalued')}
                </Badge>
            )}
            {(status === 'untracked' || status === 'mixed') && (
                <Badge size="sm" variant="neutral">
                    {t('invHist.status.untracked')}
                </Badge>
            )}
        </span>
    );
}

const classVariants: Record<string, StatusVariant> = { new: 'info', exhausted: 'danger', unchanged: 'neutral', adjusted: 'warning', active: 'success' };

export function ClassBadge({ value, flags = [] }: { value: string | null; flags?: string[] }) {
    const { t } = useI18n();
    if (value === null) return <span className="text-ink-muted">—</span>;

    return (
        <span className="flex flex-wrap gap-1">
            <Badge size="sm" variant={classVariants[value] ?? 'neutral'}>
                {t(`invHist.class.${value}` as TranslationKey)}
            </Badge>
            {flags.map((flag) => (
                <Badge key={flag} size="sm" variant={flag === 'unvalued' ? 'warning' : 'accent'}>
                    {t(`invHist.class.${flag}` as TranslationKey)}
                </Badge>
            ))}
        </span>
    );
}

export function CheckChip({ ok, label }: { ok: boolean; label: string }) {
    const { t } = useI18n();

    return (
        <Badge variant={ok ? 'success' : 'danger'}>
            {label} : {ok ? t('invHist.check.ok') : t('invHist.check.failed')}
        </Badge>
    );
}

export function Article({ row }: { row: Pick<Identity, 'sku' | 'reference' | 'designation' | 'brand' | 'product_id'> }) {
    return (
        <div className="min-w-0">
            {row.product_id ? (
                <Link href={`/catalog/products/${row.product_id}`} className="block truncate font-semibold text-ink underline-offset-2 hover:underline">
                    {row.designation ?? '—'}
                </Link>
            ) : (
                <span className="block truncate font-semibold text-ink">{row.designation ?? '—'}</span>
            )}
            <span className="block truncate text-xs text-ink-muted">
                <bdi dir="ltr">{row.sku || '—'}</bdi>
                {row.reference ? <> · <bdi>{row.reference}</bdi></> : null}
                {row.brand ? <> · {row.brand}</> : null}
            </span>
        </div>
    );
}

/** Drill-down to the movement journal, which carries the source documents. */
export function MovementsLink({ row, from, to, show }: { row: Identity; from?: string; to?: string; show: boolean }) {
    const { t } = useI18n();
    if (!show || !row.product_id) return null;
    const query = new URLSearchParams({
        product: String(row.product_id),
        ...(row.warehouse_id ? { warehouse: String(row.warehouse_id) } : {}),
        ...(from ? { from } : {}),
        ...(to ? { to } : {}),
    });

    return (
        <Link href={`/inventory/movements?${query.toString()}`} className="text-[13px] whitespace-nowrap text-ink underline hover:text-accent">
            {t('invHist.movements')}
        </Link>
    );
}

export type FilterDef = { name: string; label: string; type: 'date' | 'text' | 'number' | 'select'; options?: { value: string; label: string }[]; allLabel?: string };

/** URL-backed filter form: only the parameters the controller validates are sent. */
export function HistoryFilters({ path, defs, values, onBusy }: { path: string; defs: FilterDef[]; values: Record<string, string | null | undefined>; onBusy: (busy: boolean) => void }) {
    const { t } = useI18n();
    const [form, setForm] = useState<Record<string, string>>(() => Object.fromEntries(defs.map((d) => [d.name, values[d.name] ?? ''])));
    const errors = (usePage().props as { errors?: Record<string, string> }).errors ?? {};
    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.get(path, Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '')), {
            preserveState: true,
            onStart: () => onBusy(true),
            onFinish: () => onBusy(false),
        });
    };

    return (
        <div className="mb-4 space-y-3">
            {Object.values(errors).length > 0 && <Alert tone="danger">{Object.values(errors)[0]}</Alert>}
            <form onSubmit={submit} className="surface-card flex flex-wrap items-end gap-3 p-4">
                {defs.map((def) =>
                    def.type === 'select' ? (
                        <SelectField key={def.name} label={def.label} value={form[def.name]} onChange={(e) => setForm((f) => ({ ...f, [def.name]: e.target.value }))} className="min-w-44">
                            {def.allLabel && <option value="">{def.allLabel}</option>}
                            {def.options?.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </SelectField>
                    ) : (
                        <TextField key={def.name} type={def.type} label={def.label} value={form[def.name]} onChange={(e) => setForm((f) => ({ ...f, [def.name]: e.target.value }))} className="min-w-40" />
                    ),
                )}
                <button type="submit" className="min-h-11 cursor-pointer rounded-field bg-primary px-4 text-sm font-semibold text-primary-fg hover:bg-primary-hover focus-visible:outline-2 focus-visible:outline-offset-2">
                    {t('invHist.apply')}
                </button>
            </form>
        </div>
    );
}

export function useScopeDefs({ warehouses, brands, categories }: Pick<Shared, 'warehouses' | 'brands' | 'categories'>): FilterDef[] {
    const { t } = useI18n();
    const options = (list: Option[]) => list.map((item) => ({ value: String(item.id), label: item.name }));

    return [
        {
            name: 'group',
            label: t('invHist.group'),
            type: 'select',
            options: [
                { value: 'variant', label: t('invHist.group.variant') },
                { value: 'variant_warehouse', label: t('invHist.group.warehouse') },
            ],
        },
        { name: 'warehouse', label: t('invHist.warehouse'), type: 'select', options: options(warehouses), allLabel: t('invHist.all') },
        { name: 'brand', label: t('invHist.brand'), type: 'select', options: options(brands), allLabel: t('invHist.all') },
        { name: 'category', label: t('invHist.category'), type: 'select', options: options(categories), allLabel: t('invHist.all') },
        { name: 'search', label: t('invHist.search'), type: 'text' },
    ];
}

export type Column<R> = { label: string; numeric?: boolean; render: (row: R) => ReactNode };
