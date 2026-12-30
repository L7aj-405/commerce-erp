import { AdvancedFilterBar, ChoiceFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button, ButtonLink } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatDate, formatMoney } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';

const BASE = '/finance/supplier-credit-notes';

type Row = {
    id: number;
    internal_number: string;
    credit_note_number: string;
    credit_note_date: string | null;
    supplier: string | null;
    store: string | null;
    status: 'draft' | 'approved' | 'void';
    currency_code: string;
    total_ttc: string;
    allocated: string;
    allocation_state: 'none' | 'partial' | 'full' | null;
};
type Props = {
    creditNotes: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { status: string | null; supplier_id: number | string | null; allocation: string | null; search: string | null };
    suppliers: { id: number; name: string }[];
    can: { create: boolean };
};

const variant = { draft: 'neutral', approved: 'success', void: 'danger' } as const;

export default function SupplierCreditNotesIndex({ creditNotes, filters, suppliers, can }: Props) {
    const { t } = useI18n();
    const f = useQueryFilters(BASE, { search: filters.search ?? '', status: filters.status ?? '', supplier_id: String(filters.supplier_id ?? ''), allocation: filters.allocation ?? '' }, { keys: ['search', 'status', 'supplier_id', 'allocation'] });
    const statusOptions = (['draft', 'approved', 'void'] as const).map((value) => ({ value, label: t(`supplierCreditNotes.status.${value}`) }));
    const allocationOptions = (['none', 'partial', 'full'] as const).map((value) => ({ value, label: t(`supplierCreditNotes.allocation.${value}`) }));
    const supplierOptions = suppliers.map((s) => ({ value: String(s.id), label: s.name }));
    const chips: FilterChip[] = [];
    if (filters.search) chips.push({ key: 'search', label: t('filters.search'), value: filters.search, onRemove: () => f.remove('search') });
    const chip = (key: 'status' | 'supplier_id' | 'allocation', label: string, options: { value: string; label: string }[]) => {
        const current = filters[key];
        if (current) chips.push({ key, label, value: options.find((o) => o.value === String(current))?.label ?? String(current), onRemove: () => f.remove(key) });
    };
    chip('status', t('supplierCreditNotes.col.status'), statusOptions);
    chip('supplier_id', t('supplierCreditNotes.col.supplier'), supplierOptions);
    chip('allocation', t('supplierCreditNotes.col.allocation'), allocationOptions);
    const filtered = f.activeCount > 0;
    const create = can.create ? <ButtonLink href={`${BASE}/create`}>{t('supplierCreditNotes.new')}</ButtonLink> : undefined;

    return (
        <ApplicationShell wide>
            <Head title={t('supplierCreditNotes.title')} />
            <PageHeader title={t('supplierCreditNotes.title')} description={t('supplierCreditNotes.description')} actions={create} />
            <div className="mb-4">
                <AdvancedFilterBar
                    label={t('supplierCreditNotes.title')}
                    search={<FilterSearch value={f.search} onChange={f.setSearch} loading={f.searching} label={t('common.search')} placeholder={t('supplierCreditNotes.searchPlaceholder')} />}
                    chips={chips}
                    activeCount={f.activeCount}
                    loading={f.loading && !f.searching}
                    onReset={f.reset}
                >
                    <ChoiceFilter label={t('supplierCreditNotes.col.status')} allLabel={t('supplierCreditNotes.allStatuses')} options={statusOptions} value={filters.status ?? undefined} onChange={(v) => f.set('status', v)} />
                    <ChoiceFilter label={t('supplierCreditNotes.col.supplier')} allLabel={t('supplierCreditNotes.allSuppliers')} options={supplierOptions} searchable value={filters.supplier_id ? String(filters.supplier_id) : undefined} onChange={(v) => f.set('supplier_id', v)} />
                    <ChoiceFilter label={t('supplierCreditNotes.col.allocation')} allLabel={t('supplierCreditNotes.allAllocations')} options={allocationOptions} value={filters.allocation ?? undefined} onChange={(v) => f.set('allocation', v)} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('supplierCreditNotes.title')}
                state={creditNotes.data.length === 0 ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={filtered ? t('filters.noMatch') : t('supplierCreditNotes.empty')}
                emptyDescription={filtered ? t('filters.noMatchHelp') : t('supplierCreditNotes.emptyHelp')}
                emptyAction={filtered ? <Button variant="secondary" onClick={f.reset}>{t('filters.reset')}</Button> : create}
                footer={creditNotes.data.length === 0 ? undefined : <TablePager links={creditNotes.links} total={creditNotes.total} />}
            >
                <table className="erp-table min-w-[960px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-3">{t('supplierCreditNotes.col.internalNumber')}</th>
                            <th className="px-4 py-3">{t('supplierCreditNotes.col.supplierNumber')}</th>
                            <th className="px-4 py-3">{t('supplierCreditNotes.col.date')}</th>
                            <th className="px-4 py-3">{t('supplierCreditNotes.col.supplier')}</th>
                            <th className="px-4 py-3">{t('supplierCreditNotes.col.store')}</th>
                            <th className="px-4 py-3 text-end">{t('supplierCreditNotes.col.total')}</th>
                            <th className="px-4 py-3 text-end">{t('supplierCreditNotes.col.allocated')}</th>
                            <th className="px-4 py-3">{t('supplierCreditNotes.col.status')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {creditNotes.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3 font-semibold">
                                    <Link href={`${BASE}/${row.id}`} className="text-ink hover:text-accent hover:underline">
                                        <bdi>{row.internal_number}</bdi>
                                    </Link>
                                </td>
                                <td className="px-4 py-3"><bdi>{row.credit_note_number}</bdi></td>
                                <td className="px-4 py-3 text-ink-muted">{row.credit_note_date ? formatDate(row.credit_note_date) : '—'}</td>
                                <td className="px-4 py-3">{row.supplier}</td>
                                <td className="px-4 py-3 text-ink-muted">{row.store}</td>
                                <td className="px-4 py-3 text-end font-medium tabular-nums">{formatMoney(row.total_ttc, row.currency_code)}</td>
                                <td className="px-4 py-3 text-end tabular-nums">{formatMoney(row.allocated, row.currency_code)}</td>
                                <td className="px-4 py-3">
                                    <div className="flex flex-wrap gap-1">
                                        <Badge variant={variant[row.status]}>{t(`supplierCreditNotes.status.${row.status}`)}</Badge>
                                        {row.allocation_state && <Badge variant={row.allocation_state === 'full' ? 'success' : row.allocation_state === 'partial' ? 'warning' : 'neutral'}>{t(`supplierCreditNotes.allocation.${row.allocation_state}`)}</Badge>}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </ApplicationShell>
    );
}
