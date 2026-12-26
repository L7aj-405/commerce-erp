import ExportStudio from '@/components/exports/ExportStudio';
import { SelectField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatBusinessDate } from '@/utils/format';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import HistoryTable from '../HistoryTable';
import { Article, isZero, Money, MovementsLink, Qty, ValuationBadges, type Column, type Identity, type Shared } from '../shared';
import type { Closure } from './Index';

type Row = Identity & {
    quantity: string;
    quarantine_quantity: string | null;
    valued_quantity?: string | null;
    unvalued_quantity?: string | null;
    untracked_quantity?: string | null;
    value?: string | null;
    average?: string | null;
    valuation_status?: string;
};
type Props = Shared & { closure: Closure; rows: Paginated<Row>; filters: { level: 'organisation' | 'warehouse' } };

export default function InventoryClosureShow({ closure, rows, filters, base_currency, can }: Props) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const warehouse = filters.level === 'warehouse';
    const title = `${t('invHist.closure.title')} ${formatBusinessDate(closure.period_end)}`;

    const columns: Column<Row>[] = [
        { label: t('invHist.article'), render: (row) => <Article row={row} /> },
        ...(warehouse ? [{ label: t('invHist.warehouse'), render: (row: Row) => row.warehouse ?? '—' }] : []),
        { label: t('invHist.quantity'), numeric: true, render: (row) => <Qty value={row.quantity} /> },
        ...(warehouse ? [{ label: t('invHist.quarantine'), numeric: true, render: (row: Row) => <Qty value={row.quarantine_quantity} /> }] : []),
        ...(can.values && !warehouse
            ? ([
                  { label: t('invHist.valuedQuantity'), numeric: true, render: (row) => <Qty value={row.valued_quantity} /> },
                  { label: t('invHist.unvaluedQuantity'), numeric: true, render: (row) => <Qty value={row.unvalued_quantity} /> },
                  { label: t('invHist.untrackedQuantity'), numeric: true, render: (row) => <Qty value={row.untracked_quantity} /> },
                  { label: t('invHist.average'), numeric: true, render: (row) => <Money value={row.average} currency={base_currency} unit empty={isZero(row.quantity)} /> },
                  { label: t('invHist.value'), numeric: true, render: (row) => <Money value={row.value} currency={base_currency} empty={isZero(row.quantity)} /> },
                  { label: t('invHist.valuation'), render: (row) => <ValuationBadges status={row.valuation_status} /> },
              ] as Column<Row>[])
            : []),
        { label: t('invHist.documents'), render: (row) => <MovementsLink row={row} to={closure.period_end} show={can.movements} /> },
    ];

    return (
        <InventoryLayout wide>
            <Head title={title} />
            <PageHeader
                title={title}
                description={t('invHist.closure.description')}
                actions={<ExportStudio reports={[{ key: 'inventory_period_snapshot', filters: { closure: closure.id, level: filters.level } }]} />}
            />
            <div className="mb-4 flex flex-wrap items-center gap-3 text-sm">
                <Link href="/inventory/history/closures" className="underline">{t('common.back')}</Link>
                <Badge variant={closure.status === 'closed' ? 'success' : 'warning'}>{t(closure.status === 'closed' ? 'invHist.closure.closed' : 'invHist.closure.reopened')}</Badge>
                {closure.notes && <span className="text-ink-muted">{closure.notes}</span>}
                {closure.reopen_reason && <span className="text-ink-muted">{t('invHist.reason')} : {closure.reopen_reason}</span>}
            </div>
            <dl className="surface-card mb-4 grid gap-3 p-4 text-sm sm:grid-cols-4">
                <div><dt className="text-ink-muted">{t('invHist.quantity')}</dt><dd className="font-semibold"><Qty value={closure.total_quantity} /></dd></div>
                {can.values && (
                    <>
                        <div><dt className="text-ink-muted">{t('invHist.unvaluedQuantity')}</dt><dd className="font-semibold"><Qty value={closure.unvalued_quantity} /></dd></div>
                        <div><dt className="text-ink-muted">{t('invHist.untrackedQuantity')}</dt><dd className="font-semibold"><Qty value={closure.untracked_quantity} /></dd></div>
                        <div><dt className="text-ink-muted">{t('invHist.value')}</dt><dd className="font-semibold"><Money value={closure.total_value} currency={base_currency} /></dd></div>
                    </>
                )}
            </dl>
            <SelectField
                className="mb-3 max-w-xs"
                label={t('invHist.level')}
                value={filters.level}
                onChange={(e) => router.get(`/inventory/history/closures/${closure.id}`, { level: e.target.value }, { preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) })}
            >
                <option value="organisation">{t('invHist.level.organisation')}</option>
                <option value="warehouse">{t('invHist.level.warehouse')}</option>
            </SelectField>
            <HistoryTable label={title} rows={rows} columns={columns} rowKey={(row) => `${row.product_variant_id}:${row.warehouse_id ?? ''}`} busy={busy} emptyTitle={t('invHist.empty')} />
        </InventoryLayout>
    );
}
