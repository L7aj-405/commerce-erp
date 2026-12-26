import ExportStudio from '@/components/exports/ExportStudio';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import HistoryTable from './HistoryTable';
import { Article, CheckChip, ClassBadge, HistoryFilters, isZero, Money, MovementsLink, Qty, useScopeDefs, type Column, type Identity, type Shared } from './shared';

type Row = Identity & {
    previous_closing_quantity: string;
    current_closing_quantity: string;
    quantity_change: string;
    previous_closing_value?: string | null;
    current_closing_value?: string | null;
    value_change?: string | null;
    previous_class: string | null;
    current_class: string;
    flags: string[];
    continuity: boolean;
};
type Totals = { closing_quantity: string; closing_value?: string | null };
type Filters = { year: string; group: string; class: string | null; warehouse: string | null; brand: string | null; category: string | null; search: string | null };
type Props = Shared & {
    rows: Paginated<Row>;
    current_totals: Totals;
    previous_totals: Totals;
    checks: { continuity: boolean; continuity_breaks: number; quantity_identity: boolean; transfers_cancel_out: boolean };
    filters: Filters;
    current_year: number;
};

export default function InventoryComparison({ rows, current_totals, previous_totals, checks, filters, current_year, warehouses, brands, categories, base_currency, can }: Props) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const scope = useScopeDefs({ warehouses, brands, categories });
    const byVariant = filters.group === 'variant';
    const year = Number(filters.year);
    const classes = ['new', 'exhausted', 'unchanged', 'adjusted', 'active', ...(can.values ? ['unvalued'] : [])];
    const named = (key: TranslationKey, value: number) => `${t(key)} ${value}`;

    const columns: Column<Row>[] = [
        { label: t('invHist.article'), render: (row) => <Article row={row} /> },
        ...(byVariant ? [] : [{ label: t('invHist.warehouse'), render: (row: Row) => row.warehouse ?? '—' }]),
        { label: named('invHist.closingQuantity', year - 1), numeric: true, render: (row) => <Qty value={row.previous_closing_quantity} /> },
        { label: named('invHist.closingQuantity', year), numeric: true, render: (row) => <Qty value={row.current_closing_quantity} /> },
        { label: t('invHist.change'), numeric: true, render: (row) => <Qty value={row.quantity_change} /> },
        ...(can.values && byVariant
            ? ([
                  { label: named('invHist.value', year - 1), numeric: true, render: (row) => <Money value={row.previous_closing_value} currency={base_currency} empty={isZero(row.previous_closing_quantity)} /> },
                  { label: named('invHist.value', year), numeric: true, render: (row) => <Money value={row.current_closing_value} currency={base_currency} empty={isZero(row.current_closing_quantity)} /> },
                  { label: t('invHist.valueChange'), numeric: true, render: (row) => <Money value={row.value_change} currency={base_currency} /> },
              ] as Column<Row>[])
            : []),
        { label: named('invHist.class', year - 1), render: (row) => <ClassBadge value={row.previous_class} /> },
        { label: named('invHist.class', year), render: (row) => <ClassBadge value={row.current_class} flags={row.flags} /> },
        { label: t('invHist.check.continuity'), render: (row) => <span className={row.continuity ? 'text-ink-muted' : 'font-semibold text-danger'}>{t(row.continuity ? 'invHist.check.ok' : 'invHist.check.failed')}</span> },
        { label: t('invHist.documents'), render: (row) => <MovementsLink row={row} from={`${year}-01-01`} to={`${year}-12-31`} show={can.movements} /> },
    ];

    return (
        <InventoryLayout wide>
            <Head title={t('invHist.comparison.title')} />
            <PageHeader title={t('invHist.comparison.title')} description={t('invHist.comparison.description')} actions={<ExportStudio reports={[{ key: 'inventory_annual_comparison', filters }]} />} />
            <HistoryFilters
                path="/inventory/history/comparison"
                values={filters}
                onBusy={setBusy}
                defs={[
                    { name: 'year', label: t('invHist.year'), type: 'select', options: Array.from({ length: 8 }, (_, i) => ({ value: String(current_year - i), label: String(current_year - i) })) },
                    { name: 'class', label: t('invHist.class'), type: 'select', allLabel: t('invHist.all'), options: classes.map((value) => ({ value, label: t(`invHist.class.${value}` as TranslationKey) })) },
                    ...scope,
                ]}
            />

            <section aria-label={t('invHist.totals')} className="surface-card mb-4 space-y-3 p-4">
                <div className="flex flex-wrap gap-2">
                    <CheckChip ok={checks.continuity} label={t('invHist.check.continuity')} />
                    <CheckChip ok={checks.quantity_identity} label={t('invHist.check.identity')} />
                    <CheckChip ok={checks.transfers_cancel_out} label={t('invHist.check.transfers')} />
                </div>
                <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                    {([[year - 1, previous_totals], [year, current_totals]] as const).map(([label, totals]) => (
                        <div key={label}>
                            <dt className="text-ink-muted">{named('invHist.closingQuantity', label)}</dt>
                            <dd className="font-semibold text-ink"><Qty value={totals.closing_quantity} /></dd>
                            {can.values && byVariant && <dd className="text-ink"><Money value={totals.closing_value} currency={base_currency} /></dd>}
                        </div>
                    ))}
                </dl>
            </section>

            <HistoryTable label={t('invHist.comparison.title')} rows={rows} columns={columns} rowKey={(row) => `${row.product_variant_id}:${row.warehouse_id ?? ''}`} busy={busy} emptyTitle={t('invHist.empty')} emptyDescription={t('invHist.emptyHelp')} />
        </InventoryLayout>
    );
}
