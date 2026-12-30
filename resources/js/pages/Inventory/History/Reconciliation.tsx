import ExportStudio from '@/components/exports/ExportStudio';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import HistoryTable from './HistoryTable';
import { Article, CheckChip, ClassBadge, HistoryFilters, isZero, Money, MovementsLink, Qty, useScopeDefs, ValuationBadges, type Column, type Identity, type Shared } from './shared';

export const CATEGORIES = ['opening', 'receipts', 'receipt_reversals', 'sales', 'customer_returns', 'supplier_returns', 'transfers_in', 'transfers_out', 'adjustments', 'count_variances', 'other'] as const;

type Row = Identity &
    Record<(typeof CATEGORIES)[number], string> & {
        opening_quantity: string;
        theoretical_closing: string;
        closing_quantity: string;
        identity_gap: string;
        counted_quantity: string | null;
        count_sessions: string[];
        quarantine_held: string;
        written_off: string;
        class: string;
        flags: string[];
        opening_average?: string | null;
        closing_average?: string | null;
        opening_value?: string | null;
        closing_value?: string | null;
        valuation_status?: string | null;
    };
type Totals = Record<string, string | number | null | Record<string, number>>;
type Filters = { from: string; to: string; group: string; warehouse: string | null; brand: string | null; category: string | null; search: string | null };
type Props = Shared & { rows: Paginated<Row>; totals: Totals; checks: { quantity_identity: boolean; transfers_cancel_out: boolean }; filters: Filters };

export default function InventoryReconciliation({ rows, totals, checks, filters, warehouses, brands, categories, base_currency, can }: Props) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const scope = useScopeDefs({ warehouses, brands, categories });
    const byVariant = filters.group === 'variant';
    const quantity = (label: TranslationKey, key: keyof Row): Column<Row> => ({ label: t(label), numeric: true, render: (row) => <Qty value={row[key] as string} /> });

    const columns: Column<Row>[] = [
        { label: t('invHist.article'), render: (row) => <Article row={row} /> },
        ...(byVariant ? [] : [{ label: t('invHist.warehouse'), render: (row: Row) => row.warehouse ?? '—' }]),
        quantity('invHist.openingQuantity', 'opening_quantity'),
        ...CATEGORIES.map((category) => quantity(`invHist.category.${category}` as TranslationKey, category)),
        quantity('invHist.theoretical', 'theoretical_closing'),
        quantity('invHist.closingQuantity', 'closing_quantity'),
        { label: t('invHist.identityGap'), numeric: true, render: (row) => <span className={isZero(row.identity_gap) ? '' : 'font-semibold text-danger'}><Qty value={row.identity_gap} /></span> },
        {
            label: t('invHist.counted'),
            numeric: true,
            render: (row) =>
                row.counted_quantity === null ? (
                    '—'
                ) : (
                    <>
                        <Qty value={row.counted_quantity} />
                        <span className="block text-xs text-ink-muted"><bdi>{row.count_sessions.join(', ')}</bdi></span>
                    </>
                ),
        },
        quantity('invHist.quarantine', 'quarantine_held'),
        quantity('invHist.writtenOff', 'written_off'),
        { label: t('invHist.class'), render: (row) => <ClassBadge value={row.class} flags={row.flags} /> },
        ...(can.values
            ? ([
                  { label: t('invHist.openingAverage'), numeric: true, render: (row) => <Money value={row.opening_average} currency={base_currency} unit empty={isZero(row.opening_quantity)} /> },
                  { label: t('invHist.closingAverage'), numeric: true, render: (row) => <Money value={row.closing_average} currency={base_currency} unit empty={isZero(row.closing_quantity)} /> },
                  ...(byVariant
                      ? [
                            { label: t('invHist.openingValue'), numeric: true, render: (row: Row) => <Money value={row.opening_value} currency={base_currency} empty={isZero(row.opening_quantity)} /> },
                            { label: t('invHist.closingValue'), numeric: true, render: (row: Row) => <Money value={row.closing_value} currency={base_currency} empty={isZero(row.closing_quantity)} /> },
                            { label: t('invHist.valuation'), render: (row: Row) => <ValuationBadges status={row.valuation_status} /> },
                        ]
                      : []),
              ] as Column<Row>[])
            : []),
        { label: t('invHist.documents'), render: (row) => <MovementsLink row={row} from={filters.from} to={filters.to} show={can.movements} /> },
    ];

    return (
        <InventoryLayout wide>
            <Head title={t('invHist.reconciliation.title')} />
            <PageHeader title={t('invHist.reconciliation.title')} description={t('invHist.reconciliation.description')} actions={<ExportStudio reports={[{ key: 'inventory_period_reconciliation', filters }]} />} />
            <HistoryFilters path="/inventory/history/reconciliation" values={filters} onBusy={setBusy} defs={[{ name: 'from', label: t('invHist.from'), type: 'date' }, { name: 'to', label: t('invHist.to'), type: 'date' }, ...scope]} />

            <section aria-label={t('invHist.totals')} className="surface-card mb-4 space-y-3 p-4">
                <div className="flex flex-wrap gap-2">
                    <CheckChip ok={checks.quantity_identity} label={t('invHist.check.identity')} />
                    <CheckChip ok={checks.transfers_cancel_out} label={t('invHist.check.transfers')} />
                </div>
                <dl className="grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-5">
                    {(['opening_quantity', 'theoretical_closing', 'closing_quantity'] as const).map((key) => (
                        <div key={key}>
                            <dt className="text-ink-muted">{t(key === 'opening_quantity' ? 'invHist.openingQuantity' : key === 'closing_quantity' ? 'invHist.closingQuantity' : 'invHist.theoretical')}</dt>
                            <dd className="font-semibold text-ink"><Qty value={totals[key] as string} /></dd>
                        </div>
                    ))}
                    {can.values && byVariant && (
                        <>
                            <div>
                                <dt className="text-ink-muted">{t('invHist.openingValue')}</dt>
                                <dd className="font-semibold text-ink"><Money value={totals.opening_value as string | null} currency={base_currency} /></dd>
                            </div>
                            <div>
                                <dt className="text-ink-muted">{t('invHist.closingValue')}</dt>
                                <dd className="font-semibold text-ink"><Money value={totals.closing_value as string | null} currency={base_currency} /></dd>
                            </div>
                        </>
                    )}
                </dl>
                {can.values && byVariant && <p className="text-[13px] text-ink-muted">{t('invHist.knownValuesOnly')}</p>}
            </section>

            <HistoryTable label={t('invHist.reconciliation.title')} rows={rows} columns={columns} rowKey={(row) => `${row.product_variant_id}:${row.warehouse_id ?? ''}`} busy={busy} emptyTitle={t('invHist.empty')} emptyDescription={t('invHist.emptyHelp')} />
        </InventoryLayout>
    );
}
