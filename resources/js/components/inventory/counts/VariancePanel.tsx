import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Checkbox, TextAreaField } from '@/components/ui/form';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatMoney, formatQuantity, formatRoundingDifference } from '@/utils/format';
import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import SearchForm from './SearchForm';
import { ArticleName, LineStatusBadge, type CountCan, type CountLine } from './shared';

export type VarianceSummary = {
    variance_lines: number;
    pending_approval: number;
    two_level_lines: number;
    net_quantity: string;
    known_value?: string;
    unknown_value_lines?: number;
};

type Props = {
    base: string;
    lines: Paginated<CountLine>;
    summary: VarianceSummary | null;
    can: CountCan;
    currency: string;
    rowVersion: number;
    search: string;
    varianceOnly: boolean;
    onQuery: (query: Record<string, string>) => void;
};

export default function VariancePanel({ base, lines, summary, can, currency, rowVersion, search, varianceOnly, onQuery }: Props) {
    const { t } = useI18n();
    const [selected, setSelected] = useState<number[]>([]);
    const [recounting, setRecounting] = useState(false);
    const [busy, setBusy] = useState(false);
    const recount = useForm({ reason: '' });
    const selectable = can.approve || can.recount;
    // Only lines of the current page can be acted on: a selection never outlives its page.
    const chosen = selected.filter((id) => lines.data.some((line) => line.id === id));
    const toggle = (id: number) => setSelected((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]));
    const approve = (lineIds: number[] | null) =>
        router.post(
            `${base}/approve`,
            lineIds === null ? { row_version: rowVersion } : { line_ids: lineIds, row_version: rowVersion },
            { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: () => setSelected([]) },
        );
    const submitRecount = (event: FormEvent) => {
        event.preventDefault();
        recount.transform((data) => ({ ...data, line_ids: chosen }));
        recount.post(`${base}/recount`, {
            preserveScroll: true,
            onSuccess: () => {
                setRecounting(false);
                setSelected([]);
            },
        });
    };
    const quantity = (value: string | null | undefined) => (value === null || value === undefined ? '—' : formatQuantity(value));
    const unknown = <Badge size="sm" variant="warning">{t('counts.unknown')}</Badge>;
    const fact = (label: string, value: string | number) => (
        <div>
            <dt className="text-[13px] font-medium text-ink-muted">{label}</dt>
            <dd className="mt-0.5 text-base font-semibold tabular-nums text-ink">{value}</dd>
        </div>
    );

    return (
        <div className="space-y-3">
            {summary && (
                <section className="surface-card p-4" aria-label={t('counts.summary.title')}>
                    <dl className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                        {fact(t('counts.summary.lines'), summary.variance_lines)}
                        {fact(t('counts.summary.pending'), summary.pending_approval)}
                        {fact(t('counts.summary.twoLevel'), summary.two_level_lines)}
                        {fact(t('counts.summary.net'), formatQuantity(summary.net_quantity))}
                        {summary.known_value !== undefined && fact(t('counts.summary.value'), formatMoney(summary.known_value, currency))}
                        {summary.unknown_value_lines !== undefined && fact(t('counts.summary.unknown'), summary.unknown_value_lines)}
                    </dl>
                </section>
            )}

            <SearchForm label={t('counts.search')} initial={search} onSearch={(value) => onQuery({ line_search: value })}>
                <Checkbox label={t('counts.varianceOnly')} checked={varianceOnly} onChange={(event) => onQuery({ variance: event.target.checked ? '1' : '0' })} />
            </SearchForm>

            {selectable && (
                <div className="flex flex-wrap items-center gap-2">
                    {can.approve && (
                        <>
                            <Button disabled={chosen.length === 0 || busy} onClick={() => approve(chosen)}>
                                {t('counts.approveSelected')} ({chosen.length})
                            </Button>
                            <Button variant="secondary" loading={busy} onClick={() => approve(null)}>
                                {t('counts.approveAll')}
                            </Button>
                        </>
                    )}
                    {can.recount && (
                        <Button
                            variant="secondary"
                            disabled={chosen.length === 0}
                            onClick={() => {
                                recount.reset();
                                recount.clearErrors();
                                setRecounting(true);
                            }}
                        >
                            {t('counts.recount')} ({chosen.length})
                        </Button>
                    )}
                </div>
            )}

            <TableShell
                label={t('counts.tab.variances')}
                state={lines.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={t('counts.variances.empty')}
                footer={lines.data.length === 0 ? undefined : <TablePager links={lines.links} from={lines.from} to={lines.to} total={lines.total} />}
            >
                <table className="erp-table min-w-[1000px] text-sm">
                    <thead>
                        <tr>
                            {selectable && (
                                <th className="px-4 py-2.5">
                                    <Checkbox
                                        label={<span className="sr-only">{t('counts.selectPage')}</span>}
                                        checked={lines.data.length > 0 && chosen.length === lines.data.length}
                                        onChange={(event) => setSelected(event.target.checked ? lines.data.map((line) => line.id) : [])}
                                    />
                                </th>
                            )}
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="num px-4 py-2.5">{t('counts.line.expected')}</th>
                            <th className="num px-4 py-2.5">{t('counts.line.counted')}</th>
                            <th className="num px-4 py-2.5">{t('counts.line.variance')}</th>
                            {can.costs && <th className="num px-4 py-2.5">{t('counts.line.unitCost')}</th>}
                            {can.costs && <th className="num px-4 py-2.5">{t('counts.line.value')}</th>}
                            <th className="px-4 py-2.5">{t('counts.line.status')}</th>
                            <th className="px-4 py-2.5">{t('counts.line.approvals')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {lines.data.map((line) => {
                            const computed = line.variance_quantity !== null && line.variance_quantity !== undefined;

                            return (
                                <tr key={line.id}>
                                    {selectable && (
                                        <td className="px-4 py-3">
                                            <Checkbox
                                                label={<span className="sr-only">{`${t('counts.select')} ${line.product ?? line.sku ?? line.id}`}</span>}
                                                checked={chosen.includes(line.id)}
                                                onChange={() => toggle(line.id)}
                                            />
                                        </td>
                                    )}
                                    <td className="max-w-64 px-4 py-3">
                                        <ArticleName line={line} />
                                        {(line.counters?.length ?? 0) > 0 && (
                                            <span className="block text-xs text-ink-muted">
                                                {t('counts.line.countedBy')} {line.counters?.join(', ')}
                                            </span>
                                        )}
                                    </td>
                                    <td className="num px-4 py-3 tabular-nums">{quantity(line.expected_quantity)}</td>
                                    <td className="num px-4 py-3 tabular-nums">{quantity(line.counted_quantity)}</td>
                                    <td className="num px-4 py-3 font-semibold tabular-nums">
                                        <bdi dir="ltr">{quantity(line.variance_quantity)}</bdi>
                                    </td>
                                    {can.costs && (
                                        <td className="num px-4 py-3 whitespace-nowrap">
                                            {!computed ? '—' : line.variance_unit_cost ? formatRoundingDifference(line.variance_unit_cost, currency) : unknown}
                                        </td>
                                    )}
                                    {can.costs && (
                                        <td className="num px-4 py-3 whitespace-nowrap">{!computed ? '—' : line.variance_value ? formatMoney(line.variance_value, currency) : unknown}</td>
                                    )}
                                    <td className="px-4 py-3">
                                        <LineStatusBadge status={line.status} />
                                    </td>
                                    <td className="px-4 py-3">
                                        {(line.approvals_required ?? 0) > 0 ? (
                                            <>
                                                <Badge size="sm" variant={line.approvals_required === 2 ? 'warning' : 'neutral'}>
                                                    {line.approvers?.length ?? 0}/{line.approvals_required}
                                                </Badge>
                                                {(line.approvers?.length ?? 0) > 0 && <span className="block text-xs text-ink-muted">{line.approvers?.join(', ')}</span>}
                                                {line.refusal && <span className="block text-xs text-warning">{t(`counts.refusal.${line.refusal}` as TranslationKey)}</span>}
                                                {line.can_approve && (
                                                    <Button size="sm" variant="outline" disabled={busy} onClick={() => approve([line.id])}>
                                                        {t('counts.approve')}
                                                    </Button>
                                                )}
                                            </>
                                        ) : (
                                            '—'
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </TableShell>

            <Dialog
                open={recounting}
                onClose={() => setRecounting(false)}
                title={t('counts.recountTitle')}
                description={t('counts.recountHelp')}
                size="sm"
                footer={
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" onClick={() => setRecounting(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" form="count-recount" loading={recount.processing}>
                            {t('counts.recount')}
                        </Button>
                    </div>
                }
            >
                <form id="count-recount" onSubmit={submitRecount}>
                    <TextAreaField
                        label={t('counts.reason')}
                        required
                        minLength={3}
                        maxLength={500}
                        value={recount.data.reason}
                        onChange={(event) => recount.setData('reason', event.target.value)}
                        error={(recount.errors as Record<string, string>).reason ?? (recount.errors as Record<string, string>).lines}
                    />
                </form>
            </Dialog>
        </div>
    );
}
