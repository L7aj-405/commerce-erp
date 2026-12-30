import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatBusinessDate } from '@/utils/format';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import HistoryTable from '../HistoryTable';
import { Money, Qty, type Column, type Shared } from '../shared';

export type Closure = {
    id: number;
    period_start: string | null;
    period_end: string;
    status: 'closed' | 'reopened';
    notes: string | null;
    total_quantity: string;
    snapshot_rows: number;
    closed_by: string | null;
    reopened_by: string | null;
    reopen_reason: string | null;
    valued_quantity?: string;
    unvalued_quantity?: string;
    untracked_quantity?: string;
    total_value?: string | null;
    is_last?: boolean;
};
type Props = Shared & { rows: Paginated<Closure>; closed_through: string | null; yesterday: string };

export default function InventoryClosures({ rows, closed_through, yesterday, base_currency, can }: Props) {
    const { t } = useI18n();
    const [reopening, setReopening] = useState<Closure | null>(null);
    const close = useForm({ period_end: yesterday, notes: '' });
    const reopen = useForm({ reason: '' });
    const reopenErrors = reopen.errors as Record<string, string | undefined>;

    const columns: Column<Closure>[] = [
        {
            label: t('invHist.period'),
            render: (row) => (
                <Link href={`/inventory/history/closures/${row.id}`} className="font-semibold text-ink underline hover:text-accent">
                    {row.period_start ? `${formatBusinessDate(row.period_start)} – ` : '… – '}
                    {formatBusinessDate(row.period_end)}
                </Link>
            ),
        },
        { label: t('invHist.statusLabel'), render: (row) => <Badge variant={row.status === 'closed' ? 'success' : 'warning'}>{t(row.status === 'closed' ? 'invHist.closure.closed' : 'invHist.closure.reopened')}</Badge> },
        { label: t('invHist.quantity'), numeric: true, render: (row) => <Qty value={row.total_quantity} /> },
        ...(can.values
            ? ([
                  { label: t('invHist.unvaluedQuantity'), numeric: true, render: (row) => <Qty value={row.unvalued_quantity} /> },
                  { label: t('invHist.untrackedQuantity'), numeric: true, render: (row) => <Qty value={row.untracked_quantity} /> },
                  { label: t('invHist.value'), numeric: true, render: (row) => <Money value={row.total_value} currency={base_currency} /> },
              ] as Column<Closure>[])
            : []),
        {
            label: t('invHist.actors'),
            render: (row) => (
                <div className="text-[13px]">
                    <span className="block">{t('invHist.closedBy')} : {row.closed_by ?? '—'}</span>
                    {row.status === 'reopened' && (
                        <>
                            <span className="block">{t('invHist.reopenedBy')} : {row.reopened_by ?? '—'}</span>
                            <span className="block text-ink-muted">{row.reopen_reason}</span>
                        </>
                    )}
                </div>
            ),
        },
        {
            label: t('invHist.actions'),
            render: (row) =>
                can.reopen && row.is_last ? (
                    <Button type="button" size="sm" variant="danger" onClick={() => setReopening(row)}>
                        {t('invHist.reopen')}
                    </Button>
                ) : (
                    '—'
                ),
        },
    ];

    return (
        <InventoryLayout wide>
            <Head title={t('invHist.closures.title')} />
            <PageHeader title={t('invHist.closures.title')} description={t('invHist.closures.description')} />
            <p className="mb-4 text-sm text-ink" role="status">
                {closed_through ? `${t('invHist.closedThrough')} ${formatBusinessDate(closed_through)}` : t('invHist.neverClosed')}
            </p>

            {can.close && (
                <form
                    className="surface-card mb-4 space-y-3 p-4"
                    aria-label={t('invHist.close')}
                    onSubmit={(event) => {
                        event.preventDefault();
                        close.post('/inventory/history/closures', { preserveScroll: true });
                    }}
                >
                    <p className="text-sm text-ink-muted">{t('invHist.closeHelp')}</p>
                    <div className="grid gap-3 sm:grid-cols-[14rem_1fr]">
                        <TextField type="date" required max={yesterday} label={t('invHist.periodEnd')} value={close.data.period_end} error={close.errors.period_end} onChange={(e) => close.setData('period_end', e.target.value)} />
                        <TextAreaField label={t('invHist.notes')} maxLength={1000} value={close.data.notes} error={close.errors.notes} onChange={(e) => close.setData('notes', e.target.value)} />
                    </div>
                    <Button type="submit" loading={close.processing}>
                        {t('invHist.close')}
                    </Button>
                </form>
            )}

            <HistoryTable label={t('invHist.closures.title')} rows={rows} columns={columns} rowKey={(row) => String(row.id)} busy={false} emptyTitle={t('invHist.closures.empty')} />

            <Dialog
                open={reopening !== null}
                onClose={() => setReopening(null)}
                title={t('invHist.reopen')}
                description={t('invHist.reopenHelp')}
                size="sm"
                danger
                footer={
                    <>
                        <Button type="button" variant="secondary" onClick={() => setReopening(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="danger-solid"
                            loading={reopen.processing}
                            onClick={() => reopening && reopen.post(`/inventory/history/closures/${reopening.id}/reopen`, { preserveScroll: true, onSuccess: () => { setReopening(null); reopen.reset(); } })}
                        >
                            {t('invHist.reopen')}
                        </Button>
                    </>
                }
            >
                {reopenErrors.closure && <Alert tone="danger">{reopenErrors.closure}</Alert>}
                <TextAreaField required label={t('invHist.reason')} maxLength={1000} value={reopen.data.reason} error={reopen.errors.reason} onChange={(e) => reopen.setData('reason', e.target.value)} />
            </Dialog>
        </InventoryLayout>
    );
}
