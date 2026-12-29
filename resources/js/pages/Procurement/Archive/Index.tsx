import { CommunicationChannel, CommunicationStatus, communicationRecipients } from '@/components/procurement/PurchasingCommunicationsList';
import type { PurchasingCommunication } from '@/components/procurement/PurchasingCommunicationsList';
import { AdvancedFilterBar, ChoiceFilter, DateRangeFilter } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { Button } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate, formatDateTime } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';

type RevisionRow = {
    id: number;
    purchase_order_id: number;
    purchase_order_number: string | null;
    revision_number: number;
    issued_at: string | null;
    issued_by: string | null;
    supplier: string | null;
    store: string | null;
    pdf_url: string;
};
type CommunicationRow = PurchasingCommunication & {
    document_type: 'purchase_order' | 'supplier_consultation';
    document_id: number;
    document_number: string | null;
    store: string | null;
    pdf_url: string | null;
};
type Kind = 'revisions' | 'communications';
type Page<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[]; from?: number | null; to?: number | null; total?: number };
type Props = {
    rows: Page<RevisionRow | CommunicationRow>;
    kind: Kind;
    filters: { kind?: Kind; supplier_id?: number | string | null; from?: string | null; to?: string | null };
    suppliers: { id: number; name: string }[];
};

const link = 'font-semibold text-ink underline hover:text-accent';

export default function PurchasingArchiveIndex({ rows, kind, filters, suppliers }: Props) {
    const { t } = useI18n();
    const supplierId = filters.supplier_id ? String(filters.supplier_id) : undefined;
    const from = filters.from ?? undefined;
    const to = filters.to ?? undefined;
    const f = useQueryFilters('/procurement/archive', { kind, supplier_id: supplierId, from, to }, { keys: ['kind', 'supplier_id', 'from', 'to'] });
    const reset = () => f.patch({ supplier_id: undefined, from: undefined, to: undefined });

    const chips: FilterChip[] = [];
    if (supplierId) {
        chips.push({ key: 'supplier_id', label: t('parch.supplier'), value: suppliers.find((s) => String(s.id) === supplierId)?.name ?? supplierId, onRemove: () => f.remove('supplier_id') });
    }
    if (from || to) {
        chips.push({ key: 'period', label: t('parch.period'), value: `${from ? formatDate(from) : '…'} – ${to ? formatDate(to) : '…'}`, onRemove: () => f.patch({ from: undefined, to: undefined }) });
    }
    const empty = rows.data.length === 0;
    const pdf = (url: string | null, number: string) =>
        url ? (
            <a href={url} target="_blank" rel="noopener noreferrer" className={link} aria-label={`${t('po.docs.pdf')} ${number}`}>
                {t('po.docs.pdf')}
            </a>
        ) : (
            <span className="text-ink-faint">—</span>
        );

    return (
        <ProcurementLayout>
            <Head title={t('parch.title')} />
            <PageHeader title={t('parch.title')} description={t('parch.description')} />

            <div role="group" aria-label={t('parch.tabs')} className="mb-4 flex flex-wrap gap-2">
                {(['revisions', 'communications'] as const).map((value) => (
                    <Button key={value} type="button" size="sm" variant={kind === value ? 'primary' : 'secondary'} aria-pressed={kind === value} onClick={() => f.set('kind', value)}>
                        {t(`parch.${value}`)}
                    </Button>
                ))}
            </div>

            <div className="mb-4">
                <AdvancedFilterBar label={t('parch.title')} chips={chips} activeCount={chips.length} loading={f.loading} onReset={reset}>
                    <ChoiceFilter
                        label={t('parch.supplier')}
                        allLabel={t('parch.allSuppliers')}
                        options={suppliers.map((s) => ({ value: String(s.id), label: s.name }))}
                        value={supplierId}
                        onChange={(value) => f.set('supplier_id', value)}
                    />
                    <DateRangeFilter label={t('parch.period')} from={from} to={to} onChange={(range) => f.patch({ from: range.from, to: range.to })} />
                </AdvancedFilterBar>
            </div>

            <TableShell
                label={t(`parch.${kind}`)}
                state={empty ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={chips.length > 0 ? t('filters.noMatch') : t(kind === 'revisions' ? 'parch.emptyRevisions' : 'parch.emptyCommunications')}
                emptyDescription={chips.length > 0 ? t('filters.noMatchHelp') : undefined}
                emptyAction={
                    chips.length > 0 ? (
                        <Button variant="secondary" onClick={reset}>
                            {t('filters.reset')}
                        </Button>
                    ) : undefined
                }
                footer={empty ? undefined : <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />}
            >
                {kind === 'revisions' ? (
                    <table className="erp-table min-w-[820px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-4 py-3">{t('parch.document')}</th>
                                <th className="num px-4 py-3">{t('po.docs.number')}</th>
                                <th className="px-4 py-3">{t('parch.supplier')}</th>
                                <th className="px-4 py-3">{t('purchaseOrders.store')}</th>
                                <th className="px-4 py-3">{t('po.docs.issuedAt')}</th>
                                <th className="px-4 py-3">{t('po.docs.issuedBy')}</th>
                                <th className="px-4 py-3">{t('po.docs.pdf')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {(rows.data as RevisionRow[]).map((row) => {
                                const number = row.purchase_order_number ?? `#${row.purchase_order_id}`;
                                return (
                                    <tr key={row.id}>
                                        <td className="px-4 py-3">
                                            <Link href={`/procurement/purchase-orders/${row.purchase_order_id}`} className={link}>
                                                <bdi>{number}</bdi>
                                            </Link>
                                        </td>
                                        <td className="num px-4 py-3">{row.revision_number}</td>
                                        <td className="px-4 py-3">{row.supplier ?? '—'}</td>
                                        <td className="px-4 py-3 text-ink-muted">{row.store ?? '—'}</td>
                                        <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{row.issued_at ? formatDateTime(row.issued_at) : '—'}</td>
                                        <td className="px-4 py-3 text-ink-muted">{row.issued_by ?? '—'}</td>
                                        <td className="px-4 py-3">{pdf(row.pdf_url, number)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                ) : (
                    <table className="erp-table min-w-[960px] text-sm">
                        <thead>
                            <tr>
                                <th className="px-4 py-3">{t('parch.date')}</th>
                                <th className="px-4 py-3">{t('parch.document')}</th>
                                <th className="px-4 py-3">{t('parch.supplier')}</th>
                                <th className="px-4 py-3">{t('parch.channel')}</th>
                                <th className="px-4 py-3">{t('common.status')}</th>
                                <th className="px-4 py-3">{t('parch.details')}</th>
                                <th className="px-4 py-3">{t('parch.user')}</th>
                                <th className="px-4 py-3">{t('po.docs.pdf')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {(rows.data as CommunicationRow[]).map((row) => {
                                const number = row.document_number ?? `#${row.document_id}`;
                                const base = row.document_type === 'purchase_order' ? '/procurement/purchase-orders' : '/procurement/consultations';
                                return (
                                    <tr key={row.id}>
                                        <td className="px-4 py-3 whitespace-nowrap text-ink-muted tabular-nums">{row.occurred_at ? formatDateTime(row.occurred_at) : '—'}</td>
                                        <td className="px-4 py-3">
                                            <Link href={`${base}/${row.document_id}`} className={link}>
                                                <bdi>{number}</bdi>
                                            </Link>
                                            {row.revision_number !== null && <span className="block text-xs text-ink-muted">{t('pcomm.revision').replace('{number}', String(row.revision_number))}</span>}
                                            {row.store && <span className="block text-xs text-ink-faint">{row.store}</span>}
                                        </td>
                                        <td className="px-4 py-3">{row.supplier ?? '—'}</td>
                                        <td className="px-4 py-3">
                                            <CommunicationChannel channel={row.channel} />
                                        </td>
                                        <td className="px-4 py-3">
                                            <CommunicationStatus status={row.status} />
                                        </td>
                                        <td className="max-w-xs px-4 py-3">
                                            {row.subject && <span className="block text-ink">{row.subject}</span>}
                                            {communicationRecipients(row.recipients) && (
                                                <bdi dir="ltr" className="block text-xs break-all text-ink-muted">
                                                    {communicationRecipients(row.recipients)}
                                                </bdi>
                                            )}
                                            {row.failure_message && <span className="block text-xs text-danger">{row.failure_message}</span>}
                                        </td>
                                        <td className="px-4 py-3 text-ink-muted">{row.sent_by ?? '—'}</td>
                                        <td className="px-4 py-3">{pdf(row.pdf_url, number)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </TableShell>
        </ProcurementLayout>
    );
}
