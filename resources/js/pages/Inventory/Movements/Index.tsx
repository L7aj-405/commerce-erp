import SandboxStockBadge from '@/components/SandboxStockBadge';
import ExportStudio from '@/components/exports/ExportStudio';
import { AdvancedFilterBar, ChoiceFilter, DateRangeFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import InventoryLayout from '@/layouts/InventoryLayout';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatDate, formatQuantity, formatRoundingDifference, formatSignedQuantity } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';

type Warehouse = { id: number; name: string; code: string };
type Movement = {
    id: number;
    movement_type: string;
    quantity: string;
    reason: string | null;
    quantity_before: string | null;
    quantity_after: string | null;
    effective_date: string;
    source: { label: string; number: string | null; url: string | null };
    warehouse: Warehouse;
    product_variant: { label: string | null; sku: string; product: { name: string } };
    performed_by: { name: string } | null;
    /** PUR-06: null without product_cost.view (no cost data is sent). */
    valuation: Valuation | null;
};
type Valuation =
    | { legacy: true }
    | { legacy: false; unit_cost: string | null; value: string | null; cost_source: string | null; unvalued_quantity: string };
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    movements: { data: Movement[]; links: LinkData[]; from?: number | null; to?: number | null; total?: number };
    filters: { search?: string; warehouse?: number | string; type?: string; from?: string; to?: string; product?: number | string };
    types: string[];
    product: { id: number; name: string } | null;
    warehouses: Warehouse[];
    can_view_costs: boolean;
    base_currency: string;
};

export default function MovementIndex({ movements, filters, types, product, warehouses, can_view_costs, base_currency }: Props) {
    const { t } = useI18n();
    const current = {
        search: filters.search,
        warehouse: filters.warehouse != null ? String(filters.warehouse) : undefined,
        type: filters.type,
        from: filters.from,
        to: filters.to,
        product: filters.product != null ? String(filters.product) : undefined,
    };
    // Exactly the params InventoryMovementController@index validates.
    const f = useQueryFilters('/inventory/movements', current, { keys: ['search', 'warehouse', 'type', 'from', 'to', 'product'] });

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
    const typeOptions = types.map((value) => ({ value, label: t(`inventory.movementType.${value}` as TranslationKey) }));
    if (current.product)
        chips.push({
            key: 'product',
            label: t('inventory.movements.productHistory'),
            value: product?.name ?? current.product,
            onRemove: () => f.remove('product'),
        });
    if (current.type) chips.push({ key: 'type', label: t('inventory.type'), value: typeOptions.find((o) => o.value === current.type)?.label ?? current.type, onRemove: () => f.remove('type') });
    if (current.from) chips.push({ key: 'from', label: t('filters.from'), value: formatDate(current.from), onRemove: () => f.remove('from') });
    if (current.to) chips.push({ key: 'to', label: t('filters.to'), value: formatDate(current.to), onRemove: () => f.remove('to') });

    const filtered = f.activeCount > 0;
    const emptyTitle = filtered ? t('filters.noMatch') : t('inventory.movements.empty');
    const emptyDescription = filtered ? t('filters.noMatchHelp') : t('inventory.movements.emptyHelp');
    const resetAction = filtered ? (
        <Button variant="secondary" onClick={f.reset}>
            {t('filters.reset')}
        </Button>
    ) : undefined;
    const pager = <TablePager links={movements.links} from={movements.from} to={movements.to} total={movements.total} />;

    return (
        <InventoryLayout wide>
            <Head title={t('inventory.movements.title')} />
            <PageHeader title={t('inventory.movements.title')} description={t('inventory.movements.description')} actions={<ExportStudio reports={[{ key: 'inventory_movements', filters: current }]} />} />
            <SandboxStockBadge />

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
                    <ChoiceFilter label={t('inventory.type')} options={typeOptions} value={current.type} onChange={(value) => f.set('type', value)} />
                    <DateRangeFilter label={t('common.date')} from={current.from} to={current.to} onChange={({ from, to }) => f.patch({ from, to })} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('inventory.movements.title')}
                state={movements.data.length === 0 ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={emptyTitle}
                emptyDescription={emptyDescription}
                emptyAction={resetAction}
                className="hidden lg:block"
                footer={movements.data.length === 0 ? undefined : pager}
            >
                <table className={`erp-table text-sm ${can_view_costs ? 'min-w-[1500px]' : 'min-w-[1180px]'}`}>
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('common.date')}</th>
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="px-4 py-2.5">{t('inventory.warehouse')}</th>
                            <th className="px-4 py-2.5">{t('inventory.type')}</th>
                            <th className="num px-4 py-2.5">{t('inventory.quantity')}</th>
                            <th className="num px-4 py-2.5">{t('inventory.movements.beforeAfter')}</th>
                            {can_view_costs && (
                                <>
                                    <th className="num px-4 py-2.5">{t('inventory.movements.unitCost' as TranslationKey)}</th>
                                    <th className="num px-4 py-2.5">{t('inventory.movements.value' as TranslationKey)}</th>
                                    <th className="px-4 py-2.5">{t('inventory.movements.costSource' as TranslationKey)}</th>
                                </>
                            )}
                            <th className="px-4 py-2.5">{t('inventory.movements.source')}</th>
                            <th className="px-4 py-2.5">{t('inventory.movements.reason')}</th>
                            <th className="px-4 py-2.5">{t('inventory.user')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {movements.data.map((movement) => (
                            <tr key={movement.id}>
                                <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{formatDate(movement.effective_date)}</td>
                                <td className="max-w-80 px-4 py-3">
                                    <span className="block truncate font-semibold text-ink">{movement.product_variant.product.name}</span>
                                    <span className="block truncate text-xs text-ink-muted">
                                        {movement.product_variant.label ?? t('inventory.mainVariant')} · <bdi dir="ltr">{movement.product_variant.sku || '—'}</bdi>
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    <span className="block font-medium text-ink">{movement.warehouse.name}</span>
                                    <span className="block text-xs text-ink-muted">
                                        <bdi>{movement.warehouse.code}</bdi>
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    <MovementType value={movement.movement_type} types={types} />
                                </td>
                                <td className="num px-4 py-3">
                                    <QuantityBadge quantity={movement.quantity} />
                                </td>
                                <td className="num px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">
                                    <BeforeAfter movement={movement} />
                                </td>
                                {can_view_costs && (
                                    <>
                                        <td className="num px-4 py-3 whitespace-nowrap tabular-nums text-ink">
                                            <UnitCost valuation={movement.valuation} currency={base_currency} />
                                        </td>
                                        <td className="num px-4 py-3 whitespace-nowrap tabular-nums text-ink">
                                            <CostValue valuation={movement.valuation} currency={base_currency} />
                                        </td>
                                        <td className="max-w-56 px-4 py-3 text-ink-muted">
                                            <CostSource valuation={movement.valuation} />
                                        </td>
                                    </>
                                )}
                                <td className="max-w-64 px-4 py-3">
                                    <Source source={movement.source} />
                                </td>
                                <td className="max-w-64 truncate px-4 py-3 text-ink-muted" title={movement.reason ?? undefined}>
                                    {movement.reason ?? '—'}
                                </td>
                                <td className="px-4 py-3 text-ink-muted">{movement.performed_by?.name ?? t('inventory.system')}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>

            {/* Mobile/tablet: stacked cards (filter bar above is shared). */}
            <div className="lg:hidden" aria-busy={f.loading || undefined}>
                {movements.data.length === 0 ? (
                    <EmptyState compact title={emptyTitle} description={emptyDescription} actions={resetAction} />
                ) : (
                    <ul className={`grid gap-3 transition-opacity sm:grid-cols-2 ${f.loading ? 'opacity-55' : ''}`}>
                        {movements.data.map((movement) => (
                            <li key={movement.id} className="surface-card p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="truncate font-semibold text-ink">{movement.product_variant.product.name}</p>
                                        <p className="truncate text-[13px] text-ink-muted">
                                            {movement.product_variant.label ?? t('inventory.mainVariant')} · <bdi dir="ltr">{movement.product_variant.sku || '—'}</bdi>
                                        </p>
                                    </div>
                                    <QuantityBadge quantity={movement.quantity} />
                                </div>
                                <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-[13px]">
                                    <Info label={t('common.date')} value={formatDate(movement.effective_date)} />
                                    <div className="min-w-0">
                                        <dt className="text-ink-muted">{t('inventory.type')}</dt>
                                        <dd className="mt-0.5">
                                            <MovementType value={movement.movement_type} types={types} />
                                        </dd>
                                    </div>
                                    <Info label={t('inventory.warehouse')} value={movement.warehouse.name} />
                                    <Info label={t('inventory.user')} value={movement.performed_by?.name ?? t('inventory.system')} />
                                    <div className="min-w-0">
                                        <dt className="text-ink-muted">{t('inventory.movements.beforeAfter')}</dt>
                                        <dd className="tabular-nums text-ink">
                                            <BeforeAfter movement={movement} />
                                        </dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-ink-muted">{t('inventory.movements.source')}</dt>
                                        <dd>
                                            <Source source={movement.source} />
                                        </dd>
                                    </div>
                                    {can_view_costs && (
                                        <>
                                            <div className="min-w-0">
                                                <dt className="text-ink-muted">{t('inventory.movements.unitCost' as TranslationKey)}</dt>
                                                <dd className="tabular-nums text-ink">
                                                    <UnitCost valuation={movement.valuation} currency={base_currency} />
                                                </dd>
                                            </div>
                                            <div className="min-w-0">
                                                <dt className="text-ink-muted">{t('inventory.movements.value' as TranslationKey)}</dt>
                                                <dd className="tabular-nums text-ink">
                                                    <CostValue valuation={movement.valuation} currency={base_currency} />
                                                </dd>
                                            </div>
                                            <div className="col-span-2 min-w-0">
                                                <dt className="text-ink-muted">{t('inventory.movements.costSource' as TranslationKey)}</dt>
                                                <dd className="text-ink">
                                                    <CostSource valuation={movement.valuation} />
                                                </dd>
                                            </div>
                                        </>
                                    )}
                                    {movement.reason && (
                                        <div className="col-span-2 min-w-0">
                                            <dt className="text-ink-muted">{t('inventory.movements.reason')}</dt>
                                            <dd className="text-ink">{movement.reason}</dd>
                                        </div>
                                    )}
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

/** Localised movement type; a value the server does not list falls back to the raw text. */
function MovementType({ value, types }: { value: string; types: string[] }) {
    const { t } = useI18n();
    return (
        <span className="inline-flex rounded-full bg-sage px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap text-ink">
            {types.includes(value) ? t(`inventory.movementType.${value}` as TranslationKey) : value.replaceAll('_', ' ')}
        </span>
    );
}

function BeforeAfter({ movement }: { movement: Movement }) {
    if (movement.quantity_before === null || movement.quantity_after === null) return <>—</>;
    return (
        <bdi dir="ltr">
            {formatQuantity(movement.quantity_before)} → {formatQuantity(movement.quantity_after)}
        </bdi>
    );
}

function UnitCost({ valuation, currency }: { valuation: Valuation | null; currency: string }) {
    const { t } = useI18n();
    if (!valuation || valuation.legacy) return <>—</>;
    if (valuation.unit_cost === null) return <span className="text-ink-muted">{t('inventory.movements.notValued' as TranslationKey)}</span>;
    return <bdi dir="ltr">{formatRoundingDifference(valuation.unit_cost, currency)}</bdi>;
}

/** An unvalued quantity is named, never shown as a zero amount. */
function CostValue({ valuation, currency }: { valuation: Valuation | null; currency: string }) {
    const { t } = useI18n();
    if (!valuation || valuation.legacy) return <>—</>;
    const unvalued = Number(valuation.unvalued_quantity) > 0;
    return (
        <>
            {valuation.value !== null && <bdi dir="ltr">{formatRoundingDifference(valuation.value, currency)}</bdi>}
            {unvalued && (
                <span className="block text-xs text-ink-muted">
                    <bdi dir="ltr">{formatQuantity(valuation.unvalued_quantity)}</bdi> {t('inventory.movements.notValued' as TranslationKey)}
                </span>
            )}
        </>
    );
}

function CostSource({ valuation }: { valuation: Valuation | null }) {
    const { t } = useI18n();
    if (valuation?.legacy) return <>{t('inventory.movements.notValuedLegacy' as TranslationKey)}</>;
    return <>{valuation?.cost_source ? t(`inventory.costSource.${valuation.cost_source}` as TranslationKey) : '—'}</>;
}

function Source({ source }: { source: Movement['source'] }) {
    const text = (
        <>
            {source.label}
            {source.number && (
                <>
                    {' '}
                    <bdi>{source.number}</bdi>
                </>
            )}
        </>
    );
    return source.url ? (
        <Link href={source.url} className="block truncate text-ink underline hover:text-accent">
            {text}
        </Link>
    ) : (
        <span className="block truncate text-ink-muted">{text}</span>
    );
}

function QuantityBadge({ quantity }: { quantity: string }) {
    const positive = Number(quantity) >= 0;
    return (
        <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold tabular-nums ${positive ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger'}`} dir="ltr">
            {formatSignedQuantity(quantity)}
        </span>
    );
}

function Info({ label, value }: { label: string; value: string }) {
    return (
        <div className="min-w-0">
            <dt className="text-ink-muted">{label}</dt>
            <dd className="truncate text-ink">{value}</dd>
        </div>
    );
}
