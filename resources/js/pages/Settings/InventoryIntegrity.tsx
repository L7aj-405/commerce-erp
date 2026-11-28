import CorrectionDialog from '@/components/inventory-integrity/CorrectionDialog';
import RecordsDialog, { type RecordsTarget } from '@/components/inventory-integrity/RecordsDialog';
import { blockerText, isSelectable, typeHelpKey, typeKey, type Anomaly, type Stock } from '@/components/inventory-integrity/types';
import { AdvancedFilterBar, ChoiceFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button } from '@/components/ui/Button';
import { MetricCard } from '@/components/ui/MetricCard';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatDateTime, formatInteger, formatQuantity } from '@/utils/format';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';

const BASE = '/settings/maintenance/inventory-integrity';

type PageLink = { url: string | null; label: string; active: boolean };
type Paginated<T> = { data: T[]; links: PageLink[]; from: number | null; to: number | null; total: number };
type HistoryRow = {
    id: number; created_at: string; actor: string | null; anomaly_type: string; sku: string | null;
    warehouse: string | null; reason: string | null; before: Stock | null; after: Stock | null;
};
type Props = {
    organization: { name: string };
    anomalies: Paginated<Anomaly>;
    summary: { total: number; repairable: number; by_type: { type: string; count: number; quantity: string }[] };
    filters: { warehouse: string | null; search: string | null; type: string | null; repairable: string | null; product: string | null };
    warehouses: { id: number; name: string }[];
    types: string[];
    lastScan: { scanned_at: string; trigger: 'manual' | 'scheduled'; total: number; repairable: number } | null;
    schedule: { enabled: boolean; frequency: 'daily' | 'weekly' };
    history: Paginated<HistoryRow> | null;
    can: { preview: boolean; apply: boolean; history: boolean };
};

export default function InventoryIntegrity({ organization, anomalies, summary, filters, warehouses, types, lastScan, schedule, history, can }: Props) {
    const { t } = useI18n();
    const f = useQueryFilters(BASE, filters, { keys: ['search', 'warehouse', 'type', 'repairable', 'product'] });
    const [selected, setSelected] = useState<string[]>([]);
    const [previewing, setPreviewing] = useState<string[] | null>(null);
    const [target, setTarget] = useState<RecordsTarget | null>(null);
    const [scanning, setScanning] = useState(false);

    const selectable = anomalies.data.filter(isSelectable).map((anomaly) => anomaly.key);
    // A selection never outlives the rows it was made on.
    useEffect(() => {
        setSelected((current) => current.filter((key) => anomalies.data.some((anomaly) => anomaly.key === key && isSelectable(anomaly))));
    }, [anomalies.data]);
    const toggle = (key: string) => setSelected((current) => (current.includes(key) ? current.filter((item) => item !== key) : [...current, key]));
    const allSelected = selectable.length > 0 && selectable.every((key) => selected.includes(key));

    const scan = () => router.post(`${BASE}/scan`, {}, { preserveScroll: true, onStart: () => setScanning(true), onFinish: () => setScanning(false) });

    const warehouseOptions = warehouses.map((item) => ({ value: String(item.id), label: item.name }));
    const typeOptions = types.map((type) => ({ value: type, label: t(typeKey(type)) }));
    const repairOptions = [{ value: 'yes', label: t('integrity.repairable') }, { value: 'no', label: t('integrity.manual') }];
    const chip = (key: keyof Props['filters'] & string, label: string, value: string): FilterChip => ({ key, label, value, onRemove: () => f.remove(key) });
    const chips: FilterChip[] = [
        ...(filters.search ? [chip('search', t('filters.search'), filters.search)] : []),
        ...(filters.warehouse ? [chip('warehouse', t('inventory.warehouse'), warehouseOptions.find((o) => o.value === filters.warehouse)?.label ?? filters.warehouse)] : []),
        ...(filters.type ? [chip('type', t('integrity.anomalyType'), t(typeKey(filters.type)))] : []),
        ...(filters.repairable ? [chip('repairable', t('integrity.correction'), repairOptions.find((o) => o.value === filters.repairable)?.label ?? '')] : []),
        ...(filters.product ? [chip('product', t('integrity.product'), `#${filters.product}`)] : []),
    ];
    const filtered = f.activeCount > 0;

    return (
        <ApplicationShell width="full">
            <Head title={t('integrity.title')} />
            <PageHeader
                title={t('integrity.title')}
                description={`${t('integrity.description')} ${organization.name}.`}
                actions={<Button onClick={scan} loading={scanning} loadingText={t('integrity.scanning')}>{t('integrity.scan')}</Button>}
            />

            <p className="-mt-4 mb-5 text-[13px] text-ink-muted" role="status">
                {lastScan
                    ? `${t('integrity.lastScan')} : ${formatDateTime(lastScan.scanned_at)} (${t(`integrity.trigger.${lastScan.trigger}`)})`
                    : t('integrity.neverScanned')}
                {' · '}{t('integrity.liveNotice')}
            </p>

            <div className="grid gap-3 sm:grid-cols-3">
                <MetricCard label={t('integrity.total')} value={formatInteger(summary.total)} tone={summary.total ? 'warning' : 'positive'} />
                <MetricCard label={t('integrity.repairable')} value={formatInteger(summary.repairable)} />
                <MetricCard label={t('integrity.manual')} value={formatInteger(summary.total - summary.repairable)} />
            </div>

            {summary.by_type.length > 0 && (
                <ul className="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-4" aria-label={t('integrity.byType')}>
                    {summary.by_type.map((row) => (
                        <li key={row.type}>
                            <button
                                type="button"
                                aria-pressed={filters.type === row.type}
                                onClick={() => f.set('type', filters.type === row.type ? null : row.type)}
                                className={`h-full w-full cursor-pointer rounded-card border bg-surface px-3 py-2.5 text-start transition-soft hover:border-line-strong ${filters.type === row.type ? 'border-primary' : 'border-line'}`}
                            >
                                <span className="block text-[13px] font-medium text-ink">{t(typeKey(row.type))}</span>
                                <span className="mt-0.5 block text-[12.5px] text-ink-muted">
                                    {formatInteger(row.count)} · {t('integrity.affectedQuantity')} <bdi>{formatQuantity(row.quantity)}</bdi>
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            <div className="mt-5 space-y-3">
                <AdvancedFilterBar
                    search={<FilterSearch value={f.search} onChange={f.setSearch} label={t('integrity.search')} placeholder={t('integrity.search')} loading={f.searching} />}
                    chips={chips}
                    activeCount={f.activeCount}
                    loading={f.loading}
                    onReset={f.reset}
                >
                    <ChoiceFilter label={t('inventory.warehouse')} options={warehouseOptions} value={filters.warehouse} onChange={(value) => f.set('warehouse', value)} />
                    <ChoiceFilter label={t('integrity.anomalyType')} options={typeOptions} value={filters.type} onChange={(value) => f.set('type', value)} />
                    <ChoiceFilter label={t('integrity.correction')} options={repairOptions} value={filters.repairable} onChange={(value) => f.set('repairable', value)} />
                </AdvancedFilterBar>

                <TableShell
                    label={t('integrity.anomalies')}
                    busy={f.loading}
                    state={anomalies.total === 0 ? 'empty' : 'ready'}
                    emptyTitle={filtered ? t('filters.noMatch') : t('integrity.empty')}
                    emptyDescription={filtered ? t('filters.noMatchHelp') : t('integrity.emptyHelp')}
                    emptyAction={filtered ? <Button variant="secondary" onClick={f.reset}>{t('filters.reset')}</Button> : undefined}
                    toolbar={
                        can.preview ? (
                            <>
                                <p className="me-auto text-[13px] text-ink-muted" aria-live="polite">{t('integrity.selected')} : {formatInteger(selected.length)}</p>
                                <Button size="sm" disabled={selected.length === 0} onClick={() => setPreviewing([...selected])}>{t('integrity.preview')}</Button>
                            </>
                        ) : undefined
                    }
                    footer={<TablePager links={anomalies.links} from={anomalies.from} to={anomalies.to} total={anomalies.total} />}
                >
                    <table className="erp-table w-full">
                        <thead>
                            <tr>
                                {can.preview && (
                                    <th scope="col" className="px-4 py-2.5 w-10">
                                        <input
                                            type="checkbox"
                                            aria-label={t('integrity.selectAll')}
                                            checked={allSelected}
                                            disabled={selectable.length === 0}
                                            onChange={() => setSelected(allSelected ? [] : selectable)}
                                        />
                                    </th>
                                )}
                                <th className="px-4 py-2.5" scope="col">{t('integrity.product')}</th>
                                <th className="px-4 py-2.5" scope="col">{t('inventory.warehouse')}</th>
                                <th className="px-4 py-2.5" scope="col">{t('integrity.anomaly')}</th>
                                <th scope="col" className="px-4 py-2.5 text-end">{t('integrity.affectedQuantity')}</th>
                                <th className="px-4 py-2.5" scope="col">{t('integrity.correction')}</th>
                                <th className="px-4 py-2.5" scope="col"><span className="sr-only">{t('integrity.inspect')}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {anomalies.data.map((anomaly) => (
                                <tr key={anomaly.key}>
                                    {can.preview && (
                                        <td className="px-4 py-3">
                                            <input
                                                type="checkbox"
                                                aria-label={`${t('integrity.select')} ${anomaly.sku ?? anomaly.key}`}
                                                checked={selected.includes(anomaly.key)}
                                                disabled={!isSelectable(anomaly)}
                                                onChange={() => toggle(anomaly.key)}
                                            />
                                        </td>
                                    )}
                                    <td className="px-4 py-3 min-w-40">
                                        {anomaly.product_id ? (
                                            <Link href={`/catalog/products/${anomaly.product_id}`} className="font-semibold text-ink underline"><bdi>{anomaly.sku ?? '—'}</bdi></Link>
                                        ) : <bdi>{anomaly.sku ?? '—'}</bdi>}
                                        <span className="block text-[12.5px] text-ink-muted">{anomaly.product}</span>
                                    </td>
                                    <td className="px-4 py-3">{anomaly.warehouse ?? '—'}</td>
                                    <td className="px-4 py-3 min-w-64">
                                        <span className="font-medium text-ink">{t(typeKey(anomaly.type))}</span>
                                        <span className="block text-[12.5px] text-ink-muted">{t(typeHelpKey(anomaly.type))}</span>
                                        {anomaly.order_id && anomaly.details.order_number && (
                                            <Link href={`/sales/orders/${anomaly.order_id}`} className="me-2 text-[12.5px] font-semibold underline"><bdi>{anomaly.details.order_number}</bdi></Link>
                                        )}
                                        {anomaly.reservation_id && <span className="text-[12.5px] text-ink-muted">{t('integrity.reservation')} <bdi>#{anomaly.reservation_id}</bdi></span>}
                                        {anomaly.details.return_number && <span className="block text-[12.5px] text-ink-muted"><bdi>{anomaly.details.return_number}</bdi></span>}
                                        {anomaly.blockers.map((blocker) => <span key={blocker.code} className="block text-[12.5px] text-danger">{blockerText(t, blocker)}</span>)}
                                    </td>
                                    <td className="px-4 py-3 text-end tabular-nums" dir="ltr">{formatQuantity(anomaly.quantity)}</td>
                                    <td className="px-4 py-3"><Badge variant={anomaly.repair ? 'info' : 'warning'}>{t(anomaly.repair ? `integrity.repair.${anomaly.repair}` : 'integrity.manual')}</Badge></td>
                                    <td className="px-4 py-3 text-end">
                                        {anomaly.warehouse_id !== null && <Button variant="ghost" size="sm" onClick={() => setTarget(anomaly)}>{t('integrity.inspect')}</Button>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </TableShell>
            </div>

            {history && <History history={history} />}
            {can.apply && <ScheduleForm schedule={schedule} />}

            <CorrectionDialog
                keys={previewing}
                canApplyCorrections={can.apply}
                onClose={() => setPreviewing(null)}
                onApplied={() => {
                    setSelected([]);
                    router.reload({ only: ['anomalies', 'summary', 'history'] });
                }}
                onInspect={setTarget}
            />
            {/* Rendered after the preview so it stacks above it. */}
            <RecordsDialog target={target} onClose={() => setTarget(null)} />
        </ApplicationShell>
    );
}

function History({ history }: { history: Paginated<HistoryRow> }) {
    const { t } = useI18n();
    return (
        <section className="mt-8" aria-labelledby="integrity-history">
            <h2 id="integrity-history" className="mb-3 text-base font-semibold text-ink">{t('integrity.history')}</h2>
            <TableShell
                label={t('integrity.history')}
                state={history.total === 0 ? 'empty' : 'ready'}
                emptyTitle={t('integrity.historyEmpty')}
                footer={<TablePager links={history.links} from={history.from} to={history.to} total={history.total} />}
            >
                <table className="erp-table w-full">
                    <thead>
                        <tr>
                            {[t('integrity.date'), t('integrity.actor'), t('integrity.product'), t('inventory.warehouse'), t('integrity.anomaly'), t('integrity.stock.reserved'), t('integrity.stock.available'), t('integrity.reason')].map((header) => (
                                <th className="px-4 py-2.5" key={header} scope="col">{header}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {history.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3 whitespace-nowrap">{formatDateTime(row.created_at)}<span className="block text-[12px] text-ink-faint"><bdi>#{row.id}</bdi></span></td>
                                <td className="px-4 py-3">{row.actor ?? '—'}</td>
                                <td className="px-4 py-3"><bdi>{row.sku ?? '—'}</bdi></td>
                                <td className="px-4 py-3">{row.warehouse ?? '—'}</td>
                                <td className="px-4 py-3">{t(typeKey(row.anomaly_type))}</td>
                                <td className="px-4 py-3 whitespace-nowrap tabular-nums" dir="ltr">{row.before && row.after ? `${formatQuantity(row.before.reserved)} → ${formatQuantity(row.after.reserved)}` : '—'}</td>
                                <td className="px-4 py-3 whitespace-nowrap tabular-nums" dir="ltr">{row.before && row.after ? `${formatQuantity(row.before.available)} → ${formatQuantity(row.after.available)}` : '—'}</td>
                                <td className="px-4 py-3 min-w-48">{row.reason ?? '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </section>
    );
}

function ScheduleForm({ schedule }: { schedule: Props['schedule'] }) {
    const { t } = useI18n();
    const form = useForm({ enabled: schedule.enabled, frequency: schedule.frequency });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(`${BASE}/schedule`, { preserveScroll: true });
    };
    return (
        <form onSubmit={submit} className="surface-card mt-8 max-w-2xl space-y-3 p-5" aria-labelledby="integrity-schedule">
            <h2 id="integrity-schedule" className="text-base font-semibold text-ink">{t('integrity.schedule')}</h2>
            <p className="text-sm text-ink-muted">{t('integrity.scheduleHelp')}</p>
            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={form.data.enabled} onChange={(event) => form.setData('enabled', event.target.checked)} />
                {t('integrity.scheduleEnabled')}
            </label>
            <label className="block text-sm font-medium">
                {t('integrity.frequency')}
                <select className="control-select mt-1 w-full" disabled={!form.data.enabled} value={form.data.frequency} onChange={(event) => form.setData('frequency', event.target.value as 'daily' | 'weekly')}>
                    <option value="daily">{t('integrity.daily')}</option>
                    <option value="weekly">{t('integrity.weekly')}</option>
                </select>
            </label>
            {Object.values(form.errors).map((error) => error && <p key={error} className="text-sm text-danger">{error}</p>)}
            <Button type="submit" variant="secondary" loading={form.processing}>{t('common.save')}</Button>
        </form>
    );
}
