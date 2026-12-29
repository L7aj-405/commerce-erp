import ExportStudio from '@/components/exports/ExportStudio';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import HistoryTable from './HistoryTable';
import { Article, HistoryFilters, Money, MovementsLink, Qty, useScopeDefs, ValuationBadges, type Column, type Identity, type Shared } from './shared';

type Row = Identity & {
    quantity: string;
    valued_quantity?: string | null;
    unvalued_quantity?: string | null;
    untracked_quantity?: string | null;
    value?: string | null;
    average?: string | null;
    coverage?: string | null;
    valuation_status?: string;
};
type Filters = { date: string; group: string; warehouse: string | null; brand: string | null; category: string | null; search: string | null };
type Props = Shared & { rows: Paginated<Row>; filters: Filters };

export default function InventoryAsOf({ rows, filters, warehouses, brands, categories, base_currency, can }: Props) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const scope = useScopeDefs({ warehouses, brands, categories });
    const values = can.values && filters.group === 'variant';

    const columns: Column<Row>[] = [
        { label: t('invHist.article'), render: (row) => <Article row={row} /> },
        ...(filters.group === 'variant' ? [] : [{ label: t('invHist.warehouse'), render: (row: Row) => row.warehouse ?? '—' }]),
        { label: t('invHist.quantity'), numeric: true, render: (row) => <Qty value={row.quantity} /> },
        ...(values
            ? ([
                  { label: t('invHist.valuedQuantity'), numeric: true, render: (row) => <Qty value={row.valued_quantity} /> },
                  { label: t('invHist.unvaluedQuantity'), numeric: true, render: (row) => <Qty value={row.unvalued_quantity} /> },
                  { label: t('invHist.untrackedQuantity'), numeric: true, render: (row) => <Qty value={row.untracked_quantity} /> },
                  { label: t('invHist.average'), numeric: true, render: (row) => <Money value={row.average} currency={base_currency} unit /> },
                  { label: t('invHist.value'), numeric: true, render: (row) => <Money value={row.value} currency={base_currency} /> },
                  { label: t('invHist.coverage'), numeric: true, render: (row) => (row.coverage === null || row.coverage === undefined ? '—' : `${Math.round(Number(row.coverage) * 100)} %`) },
                  { label: t('invHist.valuation'), render: (row) => <ValuationBadges status={row.valuation_status} /> },
              ] as Column<Row>[])
            : []),
        { label: t('invHist.documents'), render: (row) => <MovementsLink row={row} to={filters.date} show={can.movements} /> },
    ];

    return (
        <InventoryLayout wide>
            <Head title={t('invHist.asOf.title')} />
            <PageHeader title={t('invHist.asOf.title')} description={t('invHist.asOf.description')} actions={<ExportStudio reports={[{ key: 'inventory_as_of', filters }]} />} />
            <HistoryFilters path="/inventory/history/as-of" values={filters} onBusy={setBusy} defs={[{ name: 'date', label: t('invHist.date'), type: 'date' }, ...scope]} />
            {can.values && filters.group !== 'variant' && <p className="mb-3 text-[13px] text-ink-muted">{t('invHist.warehouseNoValue')}</p>}
            <HistoryTable label={t('invHist.asOf.title')} rows={rows} columns={columns} rowKey={(row) => `${row.product_variant_id}:${row.warehouse_id ?? ''}`} busy={busy} emptyTitle={t('invHist.empty')} emptyDescription={t('invHist.emptyHelp')} />
        </InventoryLayout>
    );
}
