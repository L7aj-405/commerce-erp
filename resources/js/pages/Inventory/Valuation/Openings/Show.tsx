import { sumDecimals } from '@/components/finance/supplier-invoices/math';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import { formatBusinessDate, formatDateTime, formatMoney, formatQuantity } from '@/utils/format';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { formatUnitCost, OpeningStatusBadge } from '../shared';
import OpeningEditor from './OpeningEditor';

type Line = {
    id: number;
    product_variant_id: number;
    sku: string | null;
    product: string | null;
    variant: string | null;
    quantity: string;
    unit_cost: string;
    zero_declared: boolean;
    value: string;
    note: string | null;
    unvalued_quantity: string;
};
type Props = {
    valuation: {
        id: number;
        valuation_number: string;
        status: string;
        cut_off_date: string;
        effective_date: string | null;
        prepared_by: string | null;
        approved_by: string | null;
        approved_at: string | null;
        reason: string;
        reversal_reason: string | null;
        reversed_at: string | null;
        reversed_by: string | null;
        row_version: number;
    };
    lines: Line[];
    base_currency: string;
    today: string;
    can: { edit: boolean; approve: boolean; cancel: boolean; reverse: boolean };
};

export default function OpeningValuationShow({ valuation, lines, base_currency, today, can }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [editing, setEditing] = useState(false);
    const [reversing, setReversing] = useState(false);
    const [busy, setBusy] = useState(false);
    const reversal = useForm({ reason: '' });
    const reversalErrors = reversal.errors as Record<string, string>;
    const base = `/inventory/valuation/openings/${valuation.id}`;

    const decide = async (action: 'approve' | 'cancel') => {
        const approving = action === 'approve';
        const accepted = await confirm({
            title: t(approving ? 'valuation.show.approveTitle' : 'valuation.show.cancelTitle'),
            description: t(approving ? 'valuation.show.approveHelp' : 'valuation.show.cancelHelp'),
            confirmLabel: t(approving ? 'valuation.show.approve' : 'valuation.show.abandon'),
            danger: !approving,
        });
        if (!accepted) return;
        router.post(`${base}/${action}`, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    };
    const reverse = (event: FormEvent) => {
        event.preventDefault();
        reversal.post(`${base}/reverse`, { preserveScroll: true, onSuccess: () => setReversing(false) });
    };

    const fact = (label: string, content: ReactNode) => (
        <div>
            <dt className="text-[13px] font-medium text-ink-muted">{label}</dt>
            <dd className="mt-0.5 text-sm text-ink">{content}</dd>
        </div>
    );
    const total = sumDecimals(lines.map((line) => line.value)).sum;

    return (
        <InventoryLayout wide>
            <Head title={valuation.valuation_number} />
            <PageHeader
                title={<bdi>{valuation.valuation_number}</bdi>}
                description={t('valuation.openings.title')}
                actions={
                    <>
                        <ButtonLink href="/inventory/valuation/openings" variant="ghost">
                            {t('common.back')}
                        </ButtonLink>
                        {!editing && can.edit && (
                            <Button variant="secondary" onClick={() => setEditing(true)}>
                                {t('common.edit')}
                            </Button>
                        )}
                        {!editing && can.cancel && (
                            <Button variant="danger" disabled={busy} onClick={() => void decide('cancel')}>
                                {t('valuation.show.abandon')}
                            </Button>
                        )}
                        {!editing && can.reverse && (
                            <Button
                                variant="danger"
                                onClick={() => {
                                    reversal.reset();
                                    reversal.clearErrors();
                                    setReversing(true);
                                }}
                            >
                                {t('valuation.show.reverse')}
                            </Button>
                        )}
                        {!editing && can.approve && (
                            <Button loading={busy} onClick={() => void decide('approve')}>
                                {t('valuation.show.approve')}
                            </Button>
                        )}
                    </>
                }
            />

            {!editing && (errors.valuation || errors.reason) && !reversing && (
                <Alert tone="danger" className="mb-4">
                    {[errors.valuation, errors.reason].filter(Boolean).join(' ')}
                </Alert>
            )}

            {editing ? (
                <OpeningEditor
                    valuation={valuation}
                    lines={lines}
                    baseCurrency={base_currency}
                    today={today}
                    onCancel={() => setEditing(false)}
                    onSaved={() => setEditing(false)}
                />
            ) : (
                <div className="space-y-4">
                    {valuation.status === 'draft' && <Alert tone="info">{t('valuation.show.fourEyes')}</Alert>}
                    <section className="surface-card p-5">
                        <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {fact(t('valuation.opening.status'), <OpeningStatusBadge status={valuation.status} />)}
                            {fact(t('valuation.opening.cutOff'), formatBusinessDate(valuation.cut_off_date))}
                            {fact(t('valuation.opening.effective'), formatBusinessDate(valuation.effective_date))}
                            {fact(t('valuation.totalValue'), <span className="font-semibold tabular-nums">{formatMoney(total, base_currency)}</span>)}
                            {fact(t('valuation.opening.preparedBy'), valuation.prepared_by ?? '—')}
                            {fact(
                                t('valuation.opening.approvedBy'),
                                valuation.approved_by ? `${valuation.approved_by} · ${formatDateTime(valuation.approved_at)}` : '—',
                            )}
                            {fact(t('valuation.opening.reason'), <span className="whitespace-pre-line">{valuation.reason}</span>)}
                            {valuation.status === 'reversed' && (
                                <>
                                    {fact(t('valuation.opening.reversedBy'), `${valuation.reversed_by ?? '—'} · ${formatDateTime(valuation.reversed_at)}`)}
                                    {fact(t('valuation.opening.reversalReason'), <span className="whitespace-pre-line">{valuation.reversal_reason ?? '—'}</span>)}
                                </>
                            )}
                        </dl>
                    </section>

                    <TableShell label={t('valuation.opening.lines')} state={lines.length === 0 ? 'empty' : 'ready'}>
                        <table className="erp-table min-w-[900px] text-sm">
                            <thead>
                                <tr>
                                    <th className="px-4 py-2.5">{t('inventory.product')}</th>
                                    <th className="num px-4 py-2.5">{t('valuation.opening.quantity')}</th>
                                    <th className="num px-4 py-2.5">{t('valuation.opening.currentUnvalued')}</th>
                                    <th className="num px-4 py-2.5">{t('valuation.unitCost')}</th>
                                    <th className="num px-4 py-2.5">{t('valuation.value')}</th>
                                    <th className="px-4 py-2.5">{t('valuation.opening.note')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {lines.map((line) => (
                                    <tr key={line.id}>
                                        <td className="max-w-72 px-4 py-3">
                                            <span className="block truncate font-semibold text-ink">{line.product ?? '—'}</span>
                                            <span className="block truncate text-xs text-ink-muted">
                                                {line.variant ?? t('inventory.mainVariant')} · <bdi dir="ltr">{line.sku || '—'}</bdi>
                                            </span>
                                        </td>
                                        <td className="num px-4 py-3 tabular-nums">{formatQuantity(line.quantity)}</td>
                                        <td className="num px-4 py-3 tabular-nums">{formatQuantity(line.unvalued_quantity)}</td>
                                        <td className="num px-4 py-3 whitespace-nowrap">
                                            {formatUnitCost(line.unit_cost, base_currency)}
                                            {line.zero_declared && (
                                                <span className="ms-2">
                                                    <Badge size="sm">{t('valuation.opening.zeroDeclared')}</Badge>
                                                </span>
                                            )}
                                        </td>
                                        <td className="num px-4 py-3 font-semibold whitespace-nowrap">{formatMoney(line.value, base_currency)}</td>
                                        <td className="px-4 py-3 text-ink-muted">{line.note ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </TableShell>
                </div>
            )}

            <Dialog
                open={reversing}
                onClose={() => setReversing(false)}
                title={t('valuation.show.reverseTitle')}
                description={t('valuation.show.reverseHelp')}
                danger
                size="sm"
                dismissible={!reversal.processing}
                footer={
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" disabled={reversal.processing} onClick={() => setReversing(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" form="opening-reversal" variant="danger-solid" loading={reversal.processing}>
                            {t('valuation.show.reverse')}
                        </Button>
                    </div>
                }
            >
                <form id="opening-reversal" onSubmit={reverse} className="space-y-3">
                    {reversalErrors.valuation && <Alert tone="danger">{reversalErrors.valuation}</Alert>}
                    <TextAreaField
                        label={t('valuation.opening.reversalReason')}
                        required
                        minLength={3}
                        maxLength={1000}
                        value={reversal.data.reason}
                        onChange={(event) => reversal.setData('reason', event.target.value)}
                        error={reversalErrors.reason}
                    />
                </form>
            </Dialog>
        </InventoryLayout>
    );
}
