import { AdvancedFilterBar, ChoiceFilter } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button, ButtonLink } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { rowLink, TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate, formatInteger } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';

type Row = {
    id: number;
    request_number: string;
    source: string;
    status: string;
    store: { id: number; name: string } | null;
    requested_by: string | null;
    line_count: number;
    created_at: string | null;
};
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    purchaseRequests: { data: Row[]; links: LinkData[]; from?: number | null; to?: number | null; total?: number };
    filters: { status?: string };
};

const STATUSES = ['open', 'converted', 'cancelled'] as const;
const statusVariant = (status: string) => (status === 'open' ? 'warning' : status === 'converted' ? 'success' : 'danger');

export default function PurchaseRequestsIndex({ purchaseRequests, filters }: Props) {
    const { t } = useI18n();
    const statusLabel = (status: string) => t(`preq.status.${status}` as TranslationKey);
    const f = useQueryFilters('/procurement/purchase-requests', { status: filters.status }, { keys: ['status'] });
    const chips: FilterChip[] = filters.status ? [{ key: 'status', label: t('common.status'), value: statusLabel(filters.status), onRemove: () => f.remove('status') }] : [];
    const empty = purchaseRequests.data.length === 0;

    return (
        <ProcurementLayout>
            <Head title={t('preq.title')} />
            <PageHeader title={t('preq.title')} description={t('preq.description')} actions={<ButtonLink href="/procurement/replenishment">{t('repl.title')}</ButtonLink>} />

            <div className="mb-4">
                <AdvancedFilterBar label={t('preq.title')} chips={chips} activeCount={f.activeCount} loading={f.loading} onReset={f.reset}>
                    <ChoiceFilter
                        label={t('common.status')}
                        allLabel={t('common.allStatuses')}
                        options={STATUSES.map((status) => ({ value: status, label: statusLabel(status) }))}
                        value={filters.status}
                        onChange={(value) => f.set('status', value)}
                    />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t('preq.title')}
                state={empty ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={f.activeCount > 0 ? t('filters.noMatch') : t('preq.empty')}
                emptyDescription={f.activeCount > 0 ? t('filters.noMatchHelp') : t('preq.emptyHelp')}
                emptyAction={
                    f.activeCount > 0 ? (
                        <Button variant="secondary" onClick={f.reset}>
                            {t('filters.reset')}
                        </Button>
                    ) : undefined
                }
                footer={empty ? undefined : <TablePager links={purchaseRequests.links} from={purchaseRequests.from} to={purchaseRequests.to} total={purchaseRequests.total} />}
            >
                <table className="erp-table min-w-[760px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-3">{t('common.reference')}</th>
                            <th className="px-4 py-3">{t('preq.source')}</th>
                            <th className="px-4 py-3">{t('purchaseOrders.store')}</th>
                            <th className="px-4 py-3">{t('preq.requestedBy')}</th>
                            <th className="px-4 py-3">{t('preq.createdAt')}</th>
                            <th className="num px-4 py-3">{t('purchaseOrders.lineCount')}</th>
                            <th className="px-4 py-3">{t('common.status')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {purchaseRequests.data.map((row) => {
                            const href = `/procurement/purchase-requests/${row.id}`;
                            const link = rowLink(href);
                            return (
                                <tr key={row.id} onClick={link.onClick} className={link.className}>
                                    <td className="px-4 py-3 font-semibold">
                                        <Link href={href} className="text-ink hover:text-accent hover:underline">
                                            <bdi>{row.request_number}</bdi>
                                        </Link>
                                    </td>
                                    <td className="px-4 py-3 text-ink-muted">{t(`preq.source.${row.source}` as TranslationKey)}</td>
                                    <td className="px-4 py-3 text-ink-muted">{row.store?.name ?? '—'}</td>
                                    <td className="px-4 py-3 text-ink-muted">{row.requested_by ?? '—'}</td>
                                    <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{row.created_at ? formatDate(row.created_at) : '—'}</td>
                                    <td className="num px-4 py-3">{formatInteger(row.line_count)}</td>
                                    <td className="px-4 py-3">
                                        <Badge variant={statusVariant(row.status)}>{statusLabel(row.status)}</Badge>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </TableShell>
        </ProcurementLayout>
    );
}
