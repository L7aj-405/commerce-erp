import { parseScaled } from '@/components/finance/supplier-invoices/math';
import { ErrorsAlert, ReasonDialog } from '@/components/procurement/SupplierDocumentDialogs';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate, formatDateTime, formatMoney, formatQuantity } from '@/utils/format';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

const BASE = '/procurement/supplier-returns';

type Line = {
    id: number;
    position: number;
    order_line_position: number | null;
    article: string;
    sku: string | null;
    source: 'stock' | 'quarantine';
    resolution: 'credit' | 'replacement';
    reason: string | null;
    quantity: string;
    credited_quantity: string;
    receipt: { id: number; number: string } | null;
    movement_url: string | null;
};
type Props = {
    supplierReturn: {
        id: number;
        return_number: string;
        status: 'draft' | 'shipped' | 'cancelled';
        return_date: string | null;
        reason: string;
        carrier_reference: string | null;
        notes: string | null;
        supplier: string | null;
        store: string | null;
        warehouse: string | null;
        purchase_order: { id: number; number: string };
        created_by: string | null;
        shipped_by: string | null;
        shipped_at: string | null;
        cancelled_at: string | null;
        lines: Line[];
    };
    creditNotes: { id: number; internal_number: string; credit_note_number: string; status: 'draft' | 'approved' | 'void'; total_ttc: string; currency_code: string }[];
    can: { edit: boolean; ship: boolean; cancel: boolean; create_credit_note: boolean; view_movements: boolean; view_credit_notes: boolean };
};

const variant = { draft: 'neutral', shipped: 'success', cancelled: 'danger' } as const;

export default function SupplierReturnShow({ supplierReturn: r, creditNotes, can }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const errors = usePage().props.errors as Record<string, string>;
    const [cancelling, setCancelling] = useState(false);
    const [shipping, setShipping] = useState(false);

    const creditLines = r.lines.filter((line) => line.resolution === 'credit');
    const creditedState = (() => {
        const sum = (values: string[]) => values.reduce((total, value) => total + (parseScaled(value) ?? 0n), 0n);
        const credited = sum(creditLines.map((line) => line.credited_quantity));
        if (r.status !== 'shipped' || creditLines.length === 0) return null;
        if (credited === 0n) return 'none';
        return credited >= sum(creditLines.map((line) => line.quantity)) ? 'full' : 'partial';
    })();

    const ship = async () => {
        if (!(await confirm({ title: t('supplierReturns.ship'), description: t('supplierReturns.shipConfirm'), confirmLabel: t('supplierReturns.ship') }))) return;
        router.post(`${BASE}/${r.id}/ship`, {}, { preserveScroll: true, onStart: () => setShipping(true), onFinish: () => setShipping(false) });
    };
    const fact = (label: string, value: React.ReactNode) => (
        <div className="min-w-0">
            <dt className="text-xs text-ink-faint">{label}</dt>
            <dd className="text-sm text-ink">{value || '—'}</dd>
        </div>
    );
    const th = 'px-4 py-3';

    return (
        <ProcurementLayout>
            <Head title={r.return_number} />
            <div className="mb-3 text-sm">
                <Link href={BASE} className="text-ink-muted hover:text-ink">
                    ← {t('supplierReturns.title')}
                </Link>
            </div>
            <PageHeader
                title={r.return_number}
                description={r.supplier ?? undefined}
                actions={
                    <>
                        <Badge variant={variant[r.status]}>{t(`supplierReturns.status.${r.status}`)}</Badge>
                        {creditedState && <Badge variant={creditedState === 'full' ? 'success' : creditedState === 'partial' ? 'warning' : 'neutral'}>{t(`supplierReturns.credited.${creditedState}`)}</Badge>}
                        <a href={`${BASE}/${r.id}/pdf`} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-9 items-center justify-center rounded-field border border-line-strong bg-surface px-3 text-[13px] font-semibold text-ink shadow-xs transition-soft hover:bg-sage focus-visible:outline-2 focus-visible:outline-offset-2">
                            PDF
                        </a>
                        {can.edit && (
                            <ButtonLink href={`${BASE}/${r.id}/edit`} size="sm" variant="secondary">
                                {t('common.edit')}
                            </ButtonLink>
                        )}
                        {can.ship && (
                            <Button type="button" size="sm" loading={shipping} onClick={ship}>
                                {t('supplierReturns.ship')}
                            </Button>
                        )}
                        {can.cancel && (
                            <Button type="button" size="sm" variant="danger" onClick={() => setCancelling(true)}>
                                {t('supplierReturns.abandon')}
                            </Button>
                        )}
                        {can.create_credit_note && (
                            <ButtonLink href={`/finance/supplier-credit-notes/create?supplier_return=${r.id}`} size="sm">
                                {t('supplierCreditNotes.createFrom')}
                            </ButtonLink>
                        )}
                    </>
                }
            />
            <ErrorsAlert errors={errors} />
            <Alert tone="info" className="mb-4">
                <p>{t('supplierReturns.valuationExplanation')}</p>
                <p className="mt-1">{t('supplierReturns.resolutionHelp')}</p>
            </Alert>

            <section className="surface-card mb-6 p-5">
                <dl className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                    {fact(t('supplierReturns.col.order'), <Link href={`/procurement/purchase-orders/${r.purchase_order.id}`} className="underline"><bdi>{r.purchase_order.number}</bdi></Link>)}
                    {fact(t('supplierReturns.col.date'), r.return_date ? formatDate(r.return_date) : null)}
                    {fact(t('supplierReturns.store'), r.store)}
                    {fact(t('supplierReturns.col.warehouse'), r.warehouse)}
                    {fact(t('supplierReturns.carrier'), r.carrier_reference)}
                    {fact(t('supplierReturns.createdBy'), r.created_by)}
                    {r.shipped_at && fact(t('supplierReturns.shippedBy'), [r.shipped_by, formatDateTime(r.shipped_at)].filter(Boolean).join(' · '))}
                    {r.cancelled_at && fact(t('supplierReturns.cancelledAt'), formatDateTime(r.cancelled_at))}
                </dl>
                <p className="mt-4 whitespace-pre-line text-sm text-ink">
                    <span className="font-medium">{t('supplierReturns.reason')} : </span>
                    {r.reason}
                </p>
                {r.notes && <p className="mt-2 whitespace-pre-line text-sm text-ink-muted">{r.notes}</p>}
            </section>

            <section className="surface-card mb-6 overflow-hidden">
                <h2 className="border-b border-line px-4 py-3 text-base font-semibold">{t('supplierReturns.lines')}</h2>
                <div className="overflow-x-auto">
                    <table className="erp-table min-w-[820px] text-sm">
                        <thead>
                            <tr>
                                <th className={th}>#</th>
                                <th className={th}>{t('supplierReturns.col.article')}</th>
                                <th className={th}>{t('supplierReturns.col.source')}</th>
                                <th className={th}>{t('supplierReturns.col.resolution')}</th>
                                <th className={`${th} text-end`}>{t('supplierReturns.col.quantity')}</th>
                                <th className={`${th} text-end`}>{t('supplierReturns.col.credited')}</th>
                                <th className={th}>{t('supplierReturns.col.movement')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {r.lines.map((line) => (
                                <tr key={line.id}>
                                    <td className={th}>{line.position}</td>
                                    <td className={th}>
                                        {line.article}
                                        {line.sku && <span className="block text-xs text-ink-muted"><bdi>{line.sku}</bdi></span>}
                                        {line.reason && <span className="block whitespace-pre-line text-xs text-ink-muted">{line.reason}</span>}
                                    </td>
                                    <td className={th}>
                                        {t(`supplierReturns.source.${line.source}`)}
                                        {line.receipt && (
                                            <Link href={`/procurement/goods-receipts/${line.receipt.id}`} className="block text-xs underline">
                                                <bdi>{line.receipt.number}</bdi>
                                            </Link>
                                        )}
                                    </td>
                                    <td className={th}>{t(`supplierReturns.resolution.${line.resolution}`)}</td>
                                    <td className={`${th} text-end tabular-nums`}>{formatQuantity(line.quantity)}</td>
                                    <td className={`${th} text-end tabular-nums`}>{line.resolution === 'credit' ? formatQuantity(line.credited_quantity) : '—'}</td>
                                    <td className={th}>
                                        {line.movement_url && can.view_movements ? (
                                            <Link href={line.movement_url} className="underline">
                                                {t('supplierReturns.movement')}
                                            </Link>
                                        ) : (
                                            '—'
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            {can.view_credit_notes && (
                <section className="surface-card">
                    <h2 className="border-b border-line px-4 py-3 text-base font-semibold">{t('supplierReturns.creditNotes')}</h2>
                    {creditNotes.length === 0 ? (
                        <p className="p-4 text-sm text-ink-muted">{t('supplierReturns.noCreditNotes')}</p>
                    ) : (
                        <ul className="divide-y divide-line">
                            {creditNotes.map((note) => (
                                <li key={note.id} className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm">
                                    <Link href={`/finance/supplier-credit-notes/${note.id}`} className="font-medium underline">
                                        <bdi>{note.internal_number}</bdi>
                                    </Link>
                                    <bdi className="text-ink-muted">{note.credit_note_number}</bdi>
                                    <Badge size="sm" variant={note.status === 'approved' ? 'success' : note.status === 'void' ? 'danger' : 'neutral'}>{t(`supplierCreditNotes.status.${note.status}`)}</Badge>
                                    <span className="ms-auto tabular-nums">{formatMoney(note.total_ttc, note.currency_code)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}

            {cancelling && <ReasonDialog url={`${BASE}/${r.id}/cancel`} title={t('supplierReturns.abandon')} description={r.return_number} confirmLabel={t('supplierReturns.abandon')} required={false} onClose={() => setCancelling(false)} />}
        </ProcurementLayout>
    );
}
