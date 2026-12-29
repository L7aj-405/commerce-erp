import ExportStudio from '@/components/exports/ExportStudio';
import { AdvancedFilterBar, ChoiceFilter, DateRangeFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import { formatDate, formatDateTime, formatSignedQuantity } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';

type Row = {
    id: number;
    at: string;
    condition: string;
    kind: string;
    quantity: string;
    reason: string | null;
    user: string | null;
    warehouse: string | null;
    product: string;
    variant: string | null;
    sku: string | null;
    source: { label: string; number: string | null; url: string } | null;
};
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    rows: { data: Row[]; links: LinkData[]; from?: number | null; to?: number | null; total?: number };
    filters: { search?: string; warehouse?: number | string; condition?: string; kind?: string; from?: string; to?: string };
    conditions: string[];
    kinds: string[];
    warehouses: { id: number; name: string; code: string }[];
};

export default function ConditionLedgerIndex({ rows, filters, conditions, kinds, warehouses }: Props) {
    const { t } = useI18n();
    const current = {
        search: filters.search,
        warehouse: filters.warehouse != null ? String(filters.warehouse) : undefined,
        condition: filters.condition,
        kind: filters.kind,
        from: filters.from,
        to: filters.to,
    };
    const f = useQueryFilters('/inventory/condition-ledger', current, { keys: ['search', 'warehouse', 'condition', 'kind', 'from', 'to'] });

    const conditionLabel = (value: string) => t(`condLedger.condition.${value}` as TranslationKey);
    const kindLabel = (value: string) => t(`condLedger.kind.${value}` as TranslationKey);
    const warehouseOptions = warehouses.map((item) => ({ value: String(item.id), label: `${item.code} · ${item.name}` }));
    const conditionOptions = conditions.map((value) => ({ value, label: conditionLabel(value) }));
    const kindOptions = kinds.map((value) => ({ value, label: kindLabel(value) }));

    const chips: FilterChip[] = [];
    if (current.search) chips.push({ key: 'search', label: t('filters.search'), value: current.search, onRemove: () => f.remove('search') });
    if (current.warehouse)
        chips.push({
            key: 'warehouse',
            label: t('inventory.warehouse'),
            value: warehouseOptions.find((o) => o.value === current.warehouse)?.label ?? current.warehouse,
            onRemove: () => f.remove('warehouse'),
        });
    if (current.condition) chips.push({ key: 'condition', label: t('condLedger.condition'), value: conditionLabel(current.condition), onRemove: () => f.remove('condition') });
    if (current.kind) chips.push({ key: 'kind', label: t('condLedger.operation'), value: kindLabel(current.kind), onRemove: () => f.remove('kind') });
    if (current.from) chips.push({ key: 'from', label: t('filters.from'), value: formatDate(current.from), onRemove: () => f.remove('from') });
    if (current.to) chips.push({ key: 'to', label: t('filters.to'), value: formatDate(current.to), onRemove: () => f.remove('to') });

    const filtered = f.activeCount > 0;
    const empty = rows.data.length === 0;
    const emptyTitle = filtered ? t('filters.noMatch') : t('condLedger.empty');
    const emptyDescription = filtered ? t('filters.noMatchHelp') : t('condLedger.emptyHelp');
    const resetAction = filtered ? (
        <Button variant="secondary" onClick={f.reset}>
            {t('filters.reset')}
        </Button>
    ) : undefined;
    const pager = <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />;

    const article = (row: Row) => (
        <div className="min-w-0">
            <span className="block truncate font-semibold text-ink">{row.product}</span>
            <span className="block truncate text-xs text-ink-muted">
                {row.variant ?? t('inventory.mainVariant')} · <bdi dir="ltr">{row.sku || '—'}</bdi>
            </span>
        </div>
    );
    const condition = (row: Row) => (
        <Badge size="sm" variant={row.condition === 'damaged' ? 'danger' : 'accent'}>
            {conditionLabel(row.condition)}
        </Badge>
    );
    const quantity = (row: Row) => (
        <span className={`font-semibold tabular-nums ${Number(row.quantity) >= 0 ? 'text-success' : 'text-danger'}`} dir="ltr">
            {formatSignedQuantity(row.quantity)}
        </span>
    );
    const source = (row: Row) =>
        row.source ? (
            <Link href={row.source.url} className="text-ink underline hover:text-accent">
                {row.source.label} <bdi>{row.source.number}</bdi>
            </Link>
        ) : (
            <span className="text-ink-muted">—</span>
        );

    return (
        <InventoryLayout wide>
            <Head title={t('condLedger.title')} />
            <PageHeader title={t('condLedger.title')} description={t('condLedger.description')} actions={<ExportStudio reports={[{ key: 'inventory_condition_ledger', filters: current }]} />} />

            <div className="mb-4">
                <AdvancedFilterBar
                    search={<FilterSearch value={f.search} onChange={f.setSearch} loading={f.searching} label={t('common.search')} placeholder={t('inventory.movements.searchPlaceholder')} />}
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
                        onChange={(value) => f.set('warehouse', value)}
                        searchable={warehouses.length > 8}
                    />
                    <ChoiceFilter label={t('condLedger.condition')} options={conditionOptions} value={current.condition} onChange={(value) => f.set('condition', value)} />
                    <ChoiceFilter label={t('condLedger.operation')} options={kindOptions} value={current.kind} onChange={(value) => f.set('kind', value)} />
                    <DateRangeFilter label={t('common.date')} from={current.from} to={current.to} onChange={({ from, to }) => f.patch({ from, to })} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('condLedger.title')}
                state={empty ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={emptyTitle}
                emptyDescription={emptyDescription}
                emptyAction={resetAction}
                className="hidden lg:block"
                footer={empty ? undefined : pager}
            >
                <table className="erp-table min-w-[1100px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('common.date')}</th>
                            <th className="px-4 py-2.5">{t('condLedger.condition')}</th>
                            <th className="px-4 py-2.5">{t('condLedger.operation')}</th>
                            <th className="px-4 py-2.5">{t('inventory.warehouse')}</th>
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="num px-4 py-2.5">{t('inventory.quantity')}</th>
                            <th className="px-4 py-2.5">{t('inventory.movements.source')}</th>
                            <th className="px-4 py-2.5">{t('inventory.movements.reason')}</th>
                            <th className="px-4 py-2.5">{t('inventory.user')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{formatDateTime(row.at)}</td>
                                <td className="px-4 py-3">{condition(row)}</td>
                                <td className="px-4 py-3 text-ink">{kindLabel(row.kind)}</td>
                                <td className="px-4 py-3 text-ink">{row.warehouse ?? '—'}</td>
                                <td className="max-w-72 px-4 py-3">{article(row)}</td>
                                <td className="num px-4 py-3">{quantity(row)}</td>
                                <td className="px-4 py-3">{source(row)}</td>
                                <td className="max-w-64 truncate px-4 py-3 text-ink-muted" title={row.reason ?? undefined}>
                                    {row.reason ?? '—'}
                                </td>
                                <td className="px-4 py-3 text-ink-muted">{row.user ?? t('inventory.system')}</td>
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
                                <div className="flex items-start justify-between gap-3">
                                    {article(row)}
                                    {quantity(row)}
                                </div>
                                <p className="flex flex-wrap items-center gap-2 text-ink">
                                    {condition(row)}
                                    <span>{kindLabel(row.kind)}</span>
                                </p>
                                <p className="text-ink-muted">
                                    {formatDateTime(row.at)} · {row.warehouse ?? '—'} · {row.user ?? t('inventory.system')}
                                </p>
                                <p>{source(row)}</p>
                                {row.reason && <p className="text-ink-muted">{row.reason}</p>}
                            </li>
                        ))}
                    </ul>
                )}
                <div className="mt-4">{pager}</div>
            </div>
        </InventoryLayout>
    );
}
