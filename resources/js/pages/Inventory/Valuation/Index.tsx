import ExportStudio from '@/components/exports/ExportStudio';
import { AdvancedFilterBar, ChoiceFilter, DateFilter, DateRangeFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import { formatBusinessDate, formatMoney, formatQuantity } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { ArticleCell, formatUnitCost, isNonZero, isPositive, UnvaluedBadge, type Paginated } from './shared';

type Row = {
    product_variant_id: number;
    product_id: number;
    product: string;
    variant: string | null;
    sku: string | null;
    valued_quantity: string;
    unvalued_quantity: string;
    value: string;
    average_cost: string | null;
    warehouse_on_hand: string | null;
    warehouse_estimate: string | null;
};
type ExpenseLine = { supplier_invoice_id: number; internal_number: string | null; invoice_number: string | null; invoice_date: string; currency_code: string; description: string | null; line_ht: string };
type FreightLine = { id: number; purchase_order_number: string; order_date: string; currency_code: string; freight_ht: string };
type Props = {
    rows: Paginated<Row>;
    totals: { value: string; valued_quantity: string; unvalued_quantity: string; unvalued_articles: number; articles: number };
    filters: { search?: string; warehouse?: number | string; as_of?: string };
    period: { from: string; to: string };
    expense_total: string;
    exclusions: { expense_lines: ExpenseLine[]; freight: FreightLine[] };
    base_currency: string;
    warehouses: { id: number; name: string; code: string }[];
    can: { export: boolean };
};

export default function ValuationIndex({ rows, totals, filters, period, expense_total, exclusions, base_currency, warehouses, can }: Props) {
    const { t } = useI18n();
    const current = {
        search: filters.search,
        warehouse: filters.warehouse != null ? String(filters.warehouse) : undefined,
        as_of: filters.as_of,
    };
    const f = useQueryFilters('/inventory/valuation', current, { keys: ['search', 'warehouse', 'as_of'] });
    // The exclusions period has its own URL keys; the report filters are preserved alongside.
    const periodFilters = useQueryFilters('/inventory/valuation', { from: period.from, to: period.to }, { keys: ['from', 'to'] });

    const warehouseOptions = warehouses.map((item) => ({ value: String(item.id), label: `${item.code} · ${item.name}` }));
    const chips: FilterChip[] = [];
    if (current.search) chips.push({ key: 'search', label: t('filters.search'), value: current.search, onRemove: () => f.remove('search') });
    if (current.warehouse)
        chips.push({
            key: 'warehouse',
            label: t('inventory.warehouse'),
            value: warehouseOptions.find((o) => o.value === current.warehouse)?.label ?? current.warehouse,
            onRemove: () => f.remove('warehouse'),
        });
    if (current.as_of) chips.push({ key: 'as_of', label: t('valuation.asOf'), value: formatBusinessDate(current.as_of), onRemove: () => f.remove('as_of') });

    const filtered = f.activeCount > 0;
    const empty = rows.data.length === 0;
    // Warehouse estimate only for the current state: balances are not historical, so the server withholds it with an as-of date.
    const byWarehouse = Boolean(current.warehouse) && !current.as_of;
    const emptyTitle = filtered ? t('filters.noMatch') : t('valuation.empty');
    const emptyDescription = filtered ? t('filters.noMatchHelp') : t('valuation.emptyHelp');
    const resetAction = filtered ? (
        <Button variant="secondary" onClick={f.reset}>
            {t('filters.reset')}
        </Button>
    ) : undefined;
    const pager = <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />;

    const quantity = (value: string) => <span className="tabular-nums" dir="ltr">{formatQuantity(value)}</span>;
    const unvaluedQuantity = (row: Row) =>
        isPositive(row.unvalued_quantity) ? (
            <span className="inline-flex flex-wrap items-center justify-end gap-2">
                {quantity(row.unvalued_quantity)}
                <UnvaluedBadge />
            </span>
        ) : (
            <span className="text-ink-muted">—</span>
        );
    const average = (row: Row) => (row.average_cost === null ? <span className="text-ink-muted">—</span> : formatUnitCost(row.average_cost, base_currency));
    const value = (row: Row) => (isPositive(row.valued_quantity) || isNonZero(row.value) ? formatMoney(row.value, base_currency) : <UnvaluedBadge />);
    const estimate = (row: Row) => (row.warehouse_estimate === null ? <UnvaluedBadge /> : formatMoney(row.warehouse_estimate, base_currency));

    const card = (label: string, content: ReactNode, hint?: string) => (
        <div className="surface-card p-4">
            <p className="text-[13px] font-medium text-ink-muted">{label}</p>
            <p className="mt-1 text-xl font-semibold tabular-nums text-ink">{content}</p>
            {hint && <p className="mt-1 text-xs text-ink-muted">{hint}</p>}
        </div>
    );
    // With nothing valued at all, a total of zero would read as "worth nothing": show a dash.
    const totalValue = isPositive(totals.valued_quantity) || isNonZero(totals.value) || !isPositive(totals.unvalued_quantity) ? formatMoney(totals.value, base_currency) : '—';

    return (
        <InventoryLayout wide>
            <Head title={t('valuation.title')} />
            <PageHeader
                title={t('valuation.title')}
                description={t('valuation.description')}
                actions={
                    <>
                        {can.export && (
                            <ExportStudio
                                reports={[
                                    { key: 'inventory_valuation', filters: current },
                                    { key: 'purchase_price_differences', filters: { from: period.from, to: period.to } },
                                ]}
                            />
                        )}
                        <ButtonLink href="/inventory/valuation/entries" variant="secondary">
                            {t('nav.ia.valuationJournal')}
                        </ButtonLink>
                        <ButtonLink href="/inventory/valuation/openings" variant="secondary">
                            {t('nav.ia.valuationOpenings')}
                        </ButtonLink>
                    </>
                }
            />

            <div className="mb-4 grid gap-3 sm:grid-cols-3">
                {card(t('valuation.totalValue'), totalValue, t('valuation.totalValueHint'))}
                {card(t('valuation.articles'), totals.articles)}
                {card(t('valuation.unvaluedQuantity'), formatQuantity(totals.unvalued_quantity), t('valuation.unvaluedArticles').replace('{count}', String(totals.unvalued_articles)))}
            </div>

            {totals.unvalued_articles > 0 && (
                <Alert
                    tone="warning"
                    className="mb-4"
                    actions={
                        <ButtonLink href="/inventory/valuation/unvalued" variant="secondary" size="sm">
                            {t('valuation.openWorklist')}
                        </ButtonLink>
                    }
                >
                    {t('valuation.unvaluedWarning').replace('{count}', String(totals.unvalued_articles))}
                </Alert>
            )}

            <div className="mb-4">
                <AdvancedFilterBar
                    search={<FilterSearch value={f.search} onChange={f.setSearch} loading={f.searching} label={t('common.search')} placeholder={t('valuation.searchPlaceholder')} />}
                    chips={chips}
                    activeCount={f.activeCount}
                    loading={f.loading && !f.searching}
                    onReset={f.reset}
                >
                    <ChoiceFilter
                        label={t('inventory.warehouse')}
                        allLabel={t('inventory.allLocations')}
                        options={warehouseOptions}
                        value={current.warehouse}
                        onChange={(next) => f.set('warehouse', next)}
                        searchable={warehouses.length > 8}
                    />
                    <DateFilter label={t('valuation.asOf')} value={current.as_of} onChange={(next) => f.set('as_of', next)} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('valuation.title')}
                state={empty ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={emptyTitle}
                emptyDescription={emptyDescription}
                emptyAction={resetAction}
                className="hidden lg:block"
                footer={empty ? undefined : pager}
            >
                <table className="erp-table min-w-[1000px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="num px-4 py-2.5">{t('valuation.valuedQuantity')}</th>
                            <th className="num px-4 py-2.5">{t('valuation.unvaluedQuantity')}</th>
                            <th className="num px-4 py-2.5">{t('valuation.average')}</th>
                            <th className="num px-4 py-2.5">{t('valuation.value')}</th>
                            {byWarehouse && <th className="num px-4 py-2.5">{t('valuation.warehouseQuantity')}</th>}
                            {byWarehouse && <th className="num px-4 py-2.5">{t('valuation.warehouseEstimate')} *</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.product_variant_id}>
                                <td className="max-w-72 px-4 py-3">
                                    <ArticleCell product={row.product} variant={row.variant} sku={row.sku} productId={row.product_id} />
                                </td>
                                <td className="num px-4 py-3">{quantity(row.valued_quantity)}</td>
                                <td className="num px-4 py-3">{unvaluedQuantity(row)}</td>
                                <td className="num px-4 py-3">{average(row)}</td>
                                <td className="num px-4 py-3 font-semibold">{value(row)}</td>
                                {byWarehouse && <td className="num px-4 py-3">{quantity(row.warehouse_on_hand ?? '0')}</td>}
                                {byWarehouse && <td className="num px-4 py-3">{estimate(row)}</td>}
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
                            <li key={row.product_variant_id} className="surface-card space-y-2 p-4 text-[13px]">
                                <ArticleCell product={row.product} variant={row.variant} sku={row.sku} productId={row.product_id} />
                                <dl className="grid grid-cols-2 gap-2">
                                    {(
                                        [
                                            [t('valuation.valuedQuantity'), quantity(row.valued_quantity)],
                                            [t('valuation.unvaluedQuantity'), unvaluedQuantity(row)],
                                            [t('valuation.average'), average(row)],
                                            [t('valuation.value'), value(row)],
                                            ...(byWarehouse
                                                ? [
                                                      [t('valuation.warehouseQuantity'), quantity(row.warehouse_on_hand ?? '0')],
                                                      [`${t('valuation.warehouseEstimate')} *`, estimate(row)],
                                                  ]
                                                : []),
                                        ] as [string, ReactNode][]
                                    ).map(([label, content]) => (
                                        <div key={label}>
                                            <dt className="text-ink-muted">{label}</dt>
                                            <dd className="font-medium text-ink">{content}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="mt-4">{pager}</div>
            </div>
            {byWarehouse && <p className="mt-2 text-xs text-ink-muted">* {t('valuation.warehouseFootnote')}</p>}

            <section className="mt-8 space-y-3" aria-label={t('valuation.exclusions.title')}>
                <div>
                    <h2 className="text-base font-semibold text-ink">{t('valuation.exclusions.title')}</h2>
                    <p className="mt-1 text-sm text-ink-muted">{t('valuation.exclusions.description')}</p>
                </div>
                <div className="surface-card flex flex-wrap items-center justify-between gap-3 p-4">
                    <DateRangeFilter label={t('valuation.period')} from={periodFilters.values.from} to={periodFilters.values.to} onChange={({ from, to }) => periodFilters.patch({ from, to })} />
                    <p className="text-sm text-ink-muted">
                        {t('valuation.exclusions.expenseTotal')} : <span className="font-semibold tabular-nums text-ink">{formatMoney(expense_total, base_currency)}</span>
                    </p>
                </div>
                <TableShell label={t('valuation.exclusions.expenseLines')} state={exclusions.expense_lines.length === 0 ? 'empty' : 'ready'} busy={periodFilters.loading} emptyTitle={t('valuation.exclusions.noExpenseLines')}>
                    <table className="erp-table min-w-[640px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-4 py-2.5">{t('common.date')}</th>
                                <th className="px-4 py-2.5">{t('valuation.source.supplierInvoice')}</th>
                                <th className="px-4 py-2.5">{t('valuation.exclusions.expenseLines')}</th>
                                <th className="num px-4 py-2.5">{t('valuation.exclusions.amount')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {exclusions.expense_lines.map((line, index) => (
                                <tr key={`${line.supplier_invoice_id}-${index}`}>
                                    <td className="px-4 py-3 whitespace-nowrap tabular-nums">{formatBusinessDate(line.invoice_date)}</td>
                                    <td className="px-4 py-3">
                                        <Link href={`/procurement/supplier-invoices/${line.supplier_invoice_id}`} className="underline hover:text-accent">
                                            <bdi>{line.internal_number ?? line.invoice_number}</bdi>
                                        </Link>
                                    </td>
                                    <td className="px-4 py-3">{line.description ?? '—'}</td>
                                    <td className="num px-4 py-3">{formatMoney(line.line_ht, line.currency_code)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </TableShell>
                <TableShell label={t('valuation.exclusions.freight')} state={exclusions.freight.length === 0 ? 'empty' : 'ready'} busy={periodFilters.loading} emptyTitle={t('valuation.exclusions.noFreight')}>
                    <table className="erp-table min-w-[520px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-4 py-2.5">{t('common.date')}</th>
                                <th className="px-4 py-2.5">{t('valuation.source.purchaseOrder')}</th>
                                <th className="num px-4 py-2.5">{t('valuation.exclusions.freight')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {exclusions.freight.map((order) => (
                                <tr key={order.id}>
                                    <td className="px-4 py-3 whitespace-nowrap tabular-nums">{formatBusinessDate(order.order_date)}</td>
                                    <td className="px-4 py-3">
                                        <Link href={`/procurement/purchase-orders/${order.id}`} className="underline hover:text-accent">
                                            <bdi>{order.purchase_order_number}</bdi>
                                        </Link>
                                    </td>
                                    <td className="num px-4 py-3">{formatMoney(order.freight_ht, order.currency_code)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </TableShell>
            </section>
        </InventoryLayout>
    );
}
