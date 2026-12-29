import { AdvancedFilterBar, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import { formatBusinessDate, formatQuantity } from '@/utils/format';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArticleCell, type Paginated } from './shared';

type Row = {
    product_variant_id: number;
    product_id: number;
    product: string;
    variant: string | null;
    sku: string | null;
    unvalued_quantity: string;
    unvalued_reason: string | null;
    last_entry_date: string | null;
};
type Props = { rows: Paginated<Row>; filters: { search?: string }; can: { declare: boolean } };

const REASONS = ['legacy', 'missing_price', 'missing_exchange_rate', 'no_average', 'unvalued_stock'];

export default function ValuationUnvalued({ rows, filters, can }: Props) {
    const { t } = useI18n();
    const current = { search: filters.search };
    const f = useQueryFilters('/inventory/valuation/unvalued', current, { keys: ['search'] });
    const [selected, setSelected] = useState<number[]>([]);

    // Selection applies to the rows currently listed.
    const visibleIds = rows.data.map((row) => row.product_variant_id);
    const chosen = selected.filter((id) => visibleIds.includes(id));
    const allChosen = visibleIds.length > 0 && chosen.length === visibleIds.length;
    const toggle = (id: number) => setSelected((list) => (list.includes(id) ? list.filter((item) => item !== id) : [...list, id]));

    const chips: FilterChip[] = [];
    if (current.search) chips.push({ key: 'search', label: t('filters.search'), value: current.search, onRemove: () => f.remove('search') });
    const filtered = f.activeCount > 0;
    const empty = rows.data.length === 0;
    const reason = (value: string | null) => (value === null ? '—' : REASONS.includes(value) ? t(`valuation.reason.${value}` as TranslationKey) : value);

    return (
        <InventoryLayout wide>
            <Head title={t('valuation.unvaluedTitle')} />
            <PageHeader
                title={t('valuation.unvaluedTitle')}
                description={t('valuation.unvaluedDescription')}
                actions={
                    can.declare ? (
                        <Button disabled={chosen.length === 0} onClick={() => router.get('/inventory/valuation/openings/create', { variants: chosen })}>
                            {t('valuation.declareOpening')}
                            {chosen.length > 0 ? ` (${chosen.length})` : ''}
                        </Button>
                    ) : undefined
                }
            />

            <div className="mb-4">
                <AdvancedFilterBar
                    search={<FilterSearch value={f.search} onChange={f.setSearch} loading={f.searching} label={t('common.search')} placeholder={t('valuation.searchPlaceholder')} />}
                    chips={chips}
                    activeCount={f.activeCount}
                    loading={f.loading && !f.searching}
                    onReset={f.reset}
                />
            </div>

            <TableShell
                label={t('valuation.unvaluedTitle')}
                state={empty ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={filtered ? t('filters.noMatch') : t('valuation.unvaluedEmpty')}
                emptyDescription={filtered ? t('filters.noMatchHelp') : t('valuation.unvaluedEmptyHelp')}
                emptyAction={
                    filtered ? (
                        <Button variant="secondary" onClick={f.reset}>
                            {t('filters.reset')}
                        </Button>
                    ) : undefined
                }
                footer={empty ? undefined : <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />}
            >
                <table className="erp-table min-w-[720px] text-sm">
                    <thead>
                        <tr>
                            {can.declare && (
                                <th className="w-10 px-4 py-2.5">
                                    <input type="checkbox" className="size-[18px] accent-primary" aria-label={t('valuation.selectAll')} checked={allChosen} onChange={() => setSelected(allChosen ? [] : visibleIds)} />
                                </th>
                            )}
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="num px-4 py-2.5">{t('valuation.unvaluedQuantity')}</th>
                            <th className="px-4 py-2.5">{t('valuation.reasonLabel')}</th>
                            <th className="px-4 py-2.5">{t('valuation.lastEntry')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.product_variant_id}>
                                {can.declare && (
                                    <td className="px-4 py-3">
                                        <input
                                            type="checkbox"
                                            className="size-[18px] accent-primary"
                                            aria-label={`${t('valuation.select')} ${row.product} ${row.sku ?? ''}`}
                                            checked={chosen.includes(row.product_variant_id)}
                                            onChange={() => toggle(row.product_variant_id)}
                                        />
                                    </td>
                                )}
                                <td className="max-w-80 px-4 py-3">
                                    <ArticleCell product={row.product} variant={row.variant} sku={row.sku} productId={row.product_id} />
                                </td>
                                <td className="num px-4 py-3 font-semibold tabular-nums">{formatQuantity(row.unvalued_quantity)}</td>
                                <td className="px-4 py-3">{reason(row.unvalued_reason)}</td>
                                <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{formatBusinessDate(row.last_entry_date)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </InventoryLayout>
    );
}
