import ExportStudio from '@/components/exports/ExportStudio';
import { AdvancedFilterBar, ChoiceFilter, DateRangeFilter } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import { formatBusinessDate, formatMoney, formatQuantity, formatSignedQuantity } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { ArticleCell, formatSignedMoney, formatUnitCost, isNonZero, isPositive, UnvaluedBadge, type Paginated } from './shared';

type Row = {
    id: number;
    entry_type: string;
    effective_date: string;
    cost_source: string | null;
    cost_source_label: string | null;
    affects_state: boolean;
    quantity: string;
    valued_quantity_delta: string;
    unvalued_quantity_delta: string;
    unit_cost: string | null;
    value_delta: string;
    expense_amount: string;
    currency_code: string | null;
    original_unit_cost: string | null;
    exchange_rate: string | null;
    valued_quantity_after: string;
    unvalued_quantity_after: string;
    value_after: string;
    average_after: string | null;
    product_id: number;
    product: string;
    variant: string | null;
    sku: string | null;
    warehouse: string | null;
    source: { label: string; number: string | null; url: string } | null;
};
type Props = {
    rows: Paginated<Row>;
    filters: { product?: number | string; variant?: number | string; entry_type?: string; from?: string; to?: string };
    entry_types: string[];
    cost_sources: { value: string; label: string }[];
    base_currency: string;
    can: { export: boolean };
};

const SOURCE_KEYS: [string, TranslationKey][] = [
    ['/procurement/supplier-invoices/', 'valuation.source.supplierInvoice'],
    ['/procurement/purchase-orders/', 'valuation.source.purchaseOrder'],
    ['/inventory/valuation/openings/', 'valuation.source.opening'],
    ['/inventory/movements', 'valuation.source.movement'],
];

export default function ValuationEntries({ rows, filters, entry_types, cost_sources, base_currency, can }: Props) {
    const { t } = useI18n();
    const current = {
        product: filters.product != null ? String(filters.product) : undefined,
        variant: filters.variant != null ? String(filters.variant) : undefined,
        entry_type: filters.entry_type,
        from: filters.from,
        to: filters.to,
    };
    const f = useQueryFilters('/inventory/valuation/entries', current, { keys: ['product', 'variant', 'entry_type', 'from', 'to'] });

    const typeLabel = (value: string) => t(`valuation.type.${value}` as TranslationKey);
    const costSourceLabel = (row: Row) =>
        cost_sources.some((item) => item.value === row.cost_source) ? t(`valuation.costSource.${row.cost_source}` as TranslationKey) : (row.cost_source_label ?? '—');
    const productName = current.product ? rows.data[0]?.product : undefined;
    const title = current.product ? t('valuation.historyTitle') : t('valuation.journalTitle');

    const chips: FilterChip[] = [];
    if (current.product) chips.push({ key: 'product', label: t('inventory.product'), value: productName ?? `#${current.product}`, onRemove: () => f.remove('product') });
    if (current.variant) chips.push({ key: 'variant', label: t('valuation.variant'), value: `#${current.variant}`, onRemove: () => f.remove('variant') });
    if (current.entry_type) chips.push({ key: 'entry_type', label: t('valuation.entryType'), value: typeLabel(current.entry_type), onRemove: () => f.remove('entry_type') });
    if (current.from) chips.push({ key: 'from', label: t('filters.from'), value: formatBusinessDate(current.from), onRemove: () => f.remove('from') });
    if (current.to) chips.push({ key: 'to', label: t('filters.to'), value: formatBusinessDate(current.to), onRemove: () => f.remove('to') });

    const filtered = f.activeCount > 0;
    const empty = rows.data.length === 0;
    const emptyTitle = filtered ? t('filters.noMatch') : t('valuation.journalEmpty');
    const emptyDescription = filtered ? t('filters.noMatchHelp') : t('valuation.journalEmptyHelp');
    const resetAction = filtered ? (
        <Button variant="secondary" onClick={f.reset}>
            {t('filters.reset')}
        </Button>
    ) : undefined;
    const pager = <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />;

    const dash = <span className="text-ink-muted">—</span>;
    const delta = (value: string) => (isNonZero(value) ? <span dir="ltr" className="tabular-nums">{formatSignedQuantity(value)}</span> : dash);
    const type = (row: Row) => (
        <div>
            <span className="block text-ink">{typeLabel(row.entry_type)}</span>
            {!row.affects_state && <span className="block text-xs text-ink-muted">{t('valuation.noEffect')}</span>}
        </div>
    );
    const unitCost = (row: Row) => (row.unit_cost === null ? row.cost_source === 'unvalued' ? <UnvaluedBadge /> : dash : formatUnitCost(row.unit_cost, base_currency));
    const valueDelta = (row: Row) =>
        isNonZero(row.value_delta) ? (
            <span dir="ltr" className={`font-semibold tabular-nums ${isPositive(row.value_delta) ? 'text-success' : 'text-danger'}`}>
                {formatSignedMoney(row.value_delta, base_currency)}
            </span>
        ) : (
            dash
        );
    const expense = (row: Row) => (isNonZero(row.expense_amount) ? formatMoney(row.expense_amount, base_currency) : dash);
    const averageAfter = (row: Row) => (row.average_after === null ? dash : formatUnitCost(row.average_after, base_currency));
    const valueAfter = (row: Row) =>
        !isPositive(row.valued_quantity_after) && !isNonZero(row.value_after) && isPositive(row.unvalued_quantity_after) ? <UnvaluedBadge /> : formatMoney(row.value_after, base_currency);
    const source = (row: Row) => {
        const key = row.source ? SOURCE_KEYS.find(([prefix]) => row.source!.url.startsWith(prefix))?.[1] : undefined;

        return (
            <div>
                <span className="block text-ink">{costSourceLabel(row)}</span>
                {row.source && (
                    <Link href={row.source.url} className="block text-xs text-ink-muted underline hover:text-accent">
                        {key ? t(key) : row.source.label} <bdi>{row.source.number}</bdi>
                    </Link>
                )}
                {row.currency_code !== null && row.currency_code !== base_currency && (
                    <span className="block text-xs text-ink-muted">
                        {row.original_unit_cost !== null && <bdi dir="ltr">{formatUnitCost(row.original_unit_cost, row.currency_code)}</bdi>}
                        {row.original_unit_cost === null && <bdi>{row.currency_code}</bdi>}
                        {' · '}
                        {row.exchange_rate === null ? t('valuation.reason.missing_exchange_rate') : `${t('valuation.rate')} ${formatQuantity(row.exchange_rate)}`}
                    </span>
                )}
            </div>
        );
    };

    const columns: [string, boolean, (row: Row) => ReactNode][] = [
        [t('valuation.source.label'), false, source],
        [t('inventory.quantity'), true, (row) => <span dir="ltr" className="tabular-nums">{formatQuantity(row.quantity)}</span>],
        [t('valuation.valuedDelta'), true, (row) => delta(row.valued_quantity_delta)],
        [t('valuation.unvaluedDelta'), true, (row) => delta(row.unvalued_quantity_delta)],
        [t('valuation.unitCost'), true, unitCost],
        [t('valuation.valueDelta'), true, valueDelta],
        [t('valuation.expense'), true, expense],
        [t('valuation.averageAfter'), true, averageAfter],
        [t('valuation.valueAfter'), true, valueAfter],
    ];

    return (
        <InventoryLayout wide>
            <Head title={title} />
            <PageHeader
                title={productName ? `${title} — ${productName}` : title}
                description={current.product ? t('valuation.historyDescription') : t('valuation.journalDescription')}
                actions={can.export ? <ExportStudio reports={[{ key: 'inventory_valuation_entries', filters: current }]} /> : undefined}
            />

            <div className="mb-4">
                <AdvancedFilterBar chips={chips} activeCount={f.activeCount} loading={f.loading} onReset={f.reset}>
                    <ChoiceFilter label={t('valuation.entryType')} options={entry_types.map((value) => ({ value, label: typeLabel(value) }))} value={current.entry_type} onChange={(next) => f.set('entry_type', next)} />
                    <DateRangeFilter label={t('common.date')} from={current.from} to={current.to} onChange={({ from, to }) => f.patch({ from, to })} />
                </AdvancedFilterBar>
            </div>

            <TableShell label={title} state={empty ? 'empty' : 'ready'} busy={f.loading} emptyTitle={emptyTitle} emptyDescription={emptyDescription} emptyAction={resetAction} className="hidden lg:block" footer={empty ? undefined : pager}>
                <table className="erp-table min-w-[1500px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('common.date')}</th>
                            <th className="px-4 py-2.5">{t('valuation.entryType')}</th>
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="px-4 py-2.5">{t('inventory.warehouse')}</th>
                            {columns.map(([label, numeric]) => (
                                <th key={label} className={`px-4 py-2.5 ${numeric ? 'num' : ''}`}>
                                    {label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{formatBusinessDate(row.effective_date)}</td>
                                <td className="px-4 py-3">{type(row)}</td>
                                <td className="max-w-64 px-4 py-3">
                                    <ArticleCell product={row.product} variant={row.variant} sku={row.sku} productId={row.product_id} />
                                </td>
                                <td className="px-4 py-3">{row.warehouse ?? '—'}</td>
                                {columns.map(([label, numeric, render]) => (
                                    <td key={label} className={`px-4 py-3 ${numeric ? 'num whitespace-nowrap' : ''}`}>
                                        {render(row)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>

            <div className="lg:hidden" aria-busy={f.loading || undefined}>
                {empty ? (
                    <EmptyState compact title={emptyTitle} description={emptyDescription} actions={resetAction} />
                ) : (
                    <ul className={`grid gap-3 transition-opacity sm:grid-cols-2 ${f.loading ? 'opacity-55' : ''}`}>
                        {rows.data.map((row) => (
                            <li key={row.id} className="surface-card space-y-2 p-4 text-[13px]">
                                <ArticleCell product={row.product} variant={row.variant} sku={row.sku} productId={row.product_id} />
                                {type(row)}
                                <p className="text-ink-muted">
                                    {formatBusinessDate(row.effective_date)} · {row.warehouse ?? '—'}
                                </p>
                                <dl className="grid grid-cols-2 gap-2">
                                    {columns.map(([label, , render]) => (
                                        <div key={label}>
                                            <dt className="text-ink-muted">{label}</dt>
                                            <dd className="font-medium text-ink">{render(row)}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="mt-4">{pager}</div>
            </div>
        </InventoryLayout>
    );
}
