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
    consultation_number: string;
    status: string;
    currency_code: string;
    reply_by: string | null;
    store: { id: number; name: string } | null;
    created_by: string | null;
    line_count: number;
    supplier_count: number;
    answer_count: number;
    created_at: string | null;
};
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    consultations: { data: Row[]; links: LinkData[]; from?: number | null; to?: number | null; total?: number };
    filters: { status?: string };
    can: { create: boolean };
};

const STATUSES = ['draft', 'sent', 'closed', 'cancelled'] as const;
const statusVariant = (status: string) => (status === 'sent' ? 'warning' : status === 'closed' ? 'success' : status === 'cancelled' ? 'danger' : 'neutral');

export default function ConsultationsIndex({ consultations, filters, can }: Props) {
    const { t } = useI18n();
    const statusLabel = (status: string) => t(`cons.status.${status}` as TranslationKey);
    const f = useQueryFilters('/procurement/consultations', { status: filters.status }, { keys: ['status'] });
    const chips: FilterChip[] = filters.status ? [{ key: 'status', label: t('common.status'), value: statusLabel(filters.status), onRemove: () => f.remove('status') }] : [];
    const empty = consultations.data.length === 0;

    return (
        <ProcurementLayout>
            <Head title={t('cons.title')} />
            <PageHeader
                title={t('cons.title')}
                description={t('cons.description')}
                actions={can.create ? <ButtonLink href="/procurement/consultations/create">{t('cons.new')}</ButtonLink> : undefined}
            />

            <div className="mb-4">
                <AdvancedFilterBar label={t('cons.title')} chips={chips} activeCount={f.activeCount} loading={f.loading} onReset={f.reset}>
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
                label={t('cons.title')}
                state={empty ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={f.activeCount > 0 ? t('filters.noMatch') : t('cons.empty')}
                emptyDescription={f.activeCount > 0 ? t('filters.noMatchHelp') : t('cons.emptyHelp')}
                emptyAction={
                    f.activeCount > 0 ? (
                        <Button variant="secondary" onClick={f.reset}>
                            {t('filters.reset')}
                        </Button>
                    ) : undefined
                }
                footer={empty ? undefined : <TablePager links={consultations.links} from={consultations.from} to={consultations.to} total={consultations.total} />}
            >
                <table className="erp-table min-w-[920px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-3">{t('common.reference')}</th>
                            <th className="px-4 py-3">{t('purchaseOrders.store')}</th>
                            <th className="px-4 py-3">{t('cons.replyBy')}</th>
                            <th className="num px-4 py-3">{t('cons.articles')}</th>
                            <th className="num px-4 py-3">{t('cons.suppliers')}</th>
                            <th className="num px-4 py-3">{t('cons.answers')}</th>
                            <th className="px-4 py-3">{t('cons.createdBy')}</th>
                            <th className="px-4 py-3">{t('cons.createdAt')}</th>
                            <th className="px-4 py-3">{t('common.status')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {consultations.data.map((row) => {
                            const href = `/procurement/consultations/${row.id}`;
                            const link = rowLink(href);
                            return (
                                <tr key={row.id} onClick={link.onClick} className={link.className}>
                                    <td className="px-4 py-3 font-semibold">
                                        <Link href={href} className="text-ink hover:text-accent hover:underline">
                                            <bdi>{row.consultation_number}</bdi>
                                        </Link>
                                    </td>
                                    <td className="px-4 py-3 text-ink-muted">{row.store?.name ?? '—'}</td>
                                    <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{row.reply_by ? formatDate(row.reply_by) : '—'}</td>
                                    <td className="num px-4 py-3">{formatInteger(row.line_count)}</td>
                                    <td className="num px-4 py-3">{formatInteger(row.supplier_count)}</td>
                                    <td className="num px-4 py-3">{formatInteger(row.answer_count)}</td>
                                    <td className="px-4 py-3 text-ink-muted">{row.created_by ?? '—'}</td>
                                    <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{row.created_at ? formatDate(row.created_at) : '—'}</td>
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
