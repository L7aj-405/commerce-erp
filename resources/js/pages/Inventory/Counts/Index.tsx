import ExportStudio from '@/components/exports/ExportStudio';
import { CountStatusBadge, type CountSummary } from '@/components/inventory/counts/shared';
import { ButtonLink } from '@/components/ui/Button';
import { SelectField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatBusinessDate } from '@/utils/format';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

type Props = {
    rows: Paginated<CountSummary>;
    filters: { status?: string | null; warehouse?: number | string | null };
    statuses: string[];
    warehouses: Array<{ id: number; name: string }>;
    can: { manage: boolean };
};

export default function InventoryCountsIndex({ rows, filters, statuses, warehouses, can }: Props) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const empty = rows.data.length === 0;
    const current = { status: filters.status ?? '', warehouse: filters.warehouse ? String(filters.warehouse) : '' };
    const filter = (next: Partial<typeof current>) => {
        const query = Object.fromEntries(Object.entries({ ...current, ...next }).filter(([, value]) => value !== ''));
        router.get('/inventory/counts', query, { preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    };
    const create = can.manage ? <ButtonLink href="/inventory/counts/create">{t('counts.new')}</ButtonLink> : undefined;
    const actions = (
        <>
            <ExportStudio reports={[{ key: 'inventory_count_variances', filters: { warehouse: current.warehouse } }]} />
            {create}
        </>
    );

    return (
        <InventoryLayout wide>
            <Head title={t('counts.title')} />
            <PageHeader title={t('counts.title')} description={t('counts.description')} actions={actions} />
            <div className="mb-3 flex flex-wrap gap-3">
                <SelectField label={t('counts.field.status')} value={current.status} onChange={(event) => filter({ status: event.target.value })}>
                    <option value="">{t('counts.all')}</option>
                    {statuses.map((status) => (
                        <option key={status} value={status}>
                            {t(`counts.status.${status}` as TranslationKey)}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('counts.field.warehouse')} value={current.warehouse} onChange={(event) => filter({ warehouse: event.target.value })}>
                    <option value="">{t('counts.all')}</option>
                    {warehouses.map((warehouse) => (
                        <option key={warehouse.id} value={warehouse.id}>
                            {warehouse.name}
                        </option>
                    ))}
                </SelectField>
            </div>
            <TableShell
                label={t('counts.title')}
                busy={busy}
                state={empty ? 'empty' : 'ready'}
                emptyTitle={t('counts.empty')}
                emptyDescription={t('counts.emptyHelp')}
                footer={empty ? undefined : <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />}
            >
                <table className="erp-table min-w-[820px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('counts.field.number')}</th>
                            <th className="px-4 py-2.5">{t('counts.field.warehouse')}</th>
                            <th className="px-4 py-2.5">{t('counts.field.mode')}</th>
                            <th className="px-4 py-2.5">{t('counts.field.status')}</th>
                            <th className="px-4 py-2.5">{t('counts.field.date')}</th>
                            <th className="num px-4 py-2.5">{t('counts.field.lines')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3">
                                    <Link href={`/inventory/counts/${row.id}`} className="font-semibold text-ink underline hover:text-accent">
                                        <bdi>{row.number}</bdi>
                                    </Link>
                                    {row.title && <span className="block truncate text-xs text-ink-muted">{row.title}</span>}
                                </td>
                                <td className="px-4 py-3">{row.warehouse ?? '—'}</td>
                                <td className="px-4 py-3">{t(`counts.mode.${row.mode}` as TranslationKey)}</td>
                                <td className="px-4 py-3">
                                    <CountStatusBadge status={row.status} />
                                </td>
                                <td className="px-4 py-3 tabular-nums">{formatBusinessDate(row.count_date)}</td>
                                <td className="num px-4 py-3">{row.line_count}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </InventoryLayout>
    );
}
