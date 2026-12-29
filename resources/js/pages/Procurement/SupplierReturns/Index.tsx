import { AdvancedFilterBar, ChoiceFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button, ButtonLink } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';

const BASE = '/procurement/supplier-returns';

type Status = 'draft' | 'shipped' | 'cancelled';
type Row = {
    id: number;
    return_number: string;
    status: Status;
    return_date: string | null;
    supplier: string | null;
    store: string | null;
    warehouse: string | null;
    lines_count: number;
    purchase_order: { id: number; number: string | null };
};
type Props = {
    returns: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { status: string | null; supplier_id: number | string | null; search: string | null };
    suppliers: { id: number; name: string }[];
};

const variant = { draft: 'neutral', shipped: 'success', cancelled: 'danger' } as const;

export default function SupplierReturnsIndex({ returns, filters, suppliers }: Props) {
    const { t } = useI18n();
    const f = useQueryFilters(BASE, { search: filters.search ?? '', status: filters.status ?? '', supplier_id: String(filters.supplier_id ?? '') }, { keys: ['search', 'status', 'supplier_id'] });
    const statusOptions = (['draft', 'shipped', 'cancelled'] as const).map((value) => ({ value, label: t(`supplierReturns.status.${value}`) }));
    const supplierOptions = suppliers.map((s) => ({ value: String(s.id), label: s.name }));
    const chips: FilterChip[] = [];
    if (filters.search) chips.push({ key: 'search', label: t('filters.search'), value: filters.search, onRemove: () => f.remove('search') });
    if (filters.status) chips.push({ key: 'status', label: t('supplierReturns.col.status'), value: statusOptions.find((o) => o.value === filters.status)?.label ?? filters.status, onRemove: () => f.remove('status') });
    if (filters.supplier_id) chips.push({ key: 'supplier_id', label: t('supplierReturns.col.supplier'), value: supplierOptions.find((o) => o.value === String(filters.supplier_id))?.label ?? String(filters.supplier_id), onRemove: () => f.remove('supplier_id') });
    const filtered = f.activeCount > 0;

    return (
        <ProcurementLayout>
            <Head title={t('supplierReturns.title')} />
            <PageHeader
                title={t('supplierReturns.title')}
                description={t('supplierReturns.description')}
                actions={<ButtonLink href="/procurement/purchase-orders" variant="secondary">{t('supplierReturns.chooseOrder')}</ButtonLink>}
            />
            <div className="mb-4">
                <AdvancedFilterBar
                    label={t('supplierReturns.title')}
                    search={<FilterSearch value={f.search} onChange={f.setSearch} loading={f.searching} label={t('common.search')} placeholder={t('supplierReturns.searchPlaceholder')} />}
                    chips={chips}
                    activeCount={f.activeCount}
                    loading={f.loading && !f.searching}
                    onReset={f.reset}
                >
                    <ChoiceFilter label={t('supplierReturns.col.status')} allLabel={t('supplierReturns.allStatuses')} options={statusOptions} value={filters.status ?? undefined} onChange={(v) => f.set('status', v)} />
                    <ChoiceFilter label={t('supplierReturns.col.supplier')} allLabel={t('supplierReturns.allSuppliers')} options={supplierOptions} searchable value={filters.supplier_id ? String(filters.supplier_id) : undefined} onChange={(v) => f.set('supplier_id', v)} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('supplierReturns.title')}
                state={returns.data.length === 0 ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={filtered ? t('filters.noMatch') : t('supplierReturns.empty')}
                emptyDescription={filtered ? t('filters.noMatchHelp') : t('supplierReturns.emptyHelp')}
                emptyAction={filtered ? <Button variant="secondary" onClick={f.reset}>{t('filters.reset')}</Button> : undefined}
                footer={returns.data.length === 0 ? undefined : <TablePager links={returns.links} total={returns.total} />}
            >
                <table className="erp-table min-w-[860px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-3">{t('supplierReturns.col.number')}</th>
                            <th className="px-4 py-3">{t('supplierReturns.col.date')}</th>
                            <th className="px-4 py-3">{t('supplierReturns.col.supplier')}</th>
                            <th className="px-4 py-3">{t('supplierReturns.col.order')}</th>
                            <th className="px-4 py-3">{t('supplierReturns.col.warehouse')}</th>
                            <th className="px-4 py-3 text-end">{t('supplierReturns.col.lines')}</th>
                            <th className="px-4 py-3">{t('supplierReturns.col.status')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {returns.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3 font-semibold">
                                    <Link href={`${BASE}/${row.id}`} className="text-ink hover:text-accent hover:underline">
                                        <bdi>{row.return_number}</bdi>
                                    </Link>
                                </td>
                                <td className="px-4 py-3 text-ink-muted">{row.return_date ? formatDate(row.return_date) : '—'}</td>
                                <td className="px-4 py-3">{row.supplier}</td>
                                <td className="px-4 py-3">
                                    <Link href={`/procurement/purchase-orders/${row.purchase_order.id}`} className="text-ink hover:underline">
                                        <bdi>{row.purchase_order.number}</bdi>
                                    </Link>
                                </td>
                                <td className="px-4 py-3 text-ink-muted">{row.warehouse}</td>
                                <td className="px-4 py-3 text-end tabular-nums">{row.lines_count}</td>
                                <td className="px-4 py-3">
                                    <Badge variant={variant[row.status]}>{t(`supplierReturns.status.${row.status}`)}</Badge>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </ProcurementLayout>
    );
}
