import SendDocumentEmailModal from '@/components/documents/SendDocumentEmailModal';
import ProcurementAttachmentsPanel from '@/components/procurement/ProcurementAttachmentsPanel';
import type { ProcurementAttachments } from '@/components/procurement/ProcurementAttachmentsPanel';
import PurchasingCommunicationsList from '@/components/procurement/PurchasingCommunicationsList';
import type { PurchasingCommunication } from '@/components/procurement/PurchasingCommunicationsList';
import WhatsAppLinkButton from '@/components/procurement/WhatsAppLinkButton';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import { Dialog } from '@/components/ui/Dialog';
import { Checkbox, DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatDate, formatDateTime, formatInteger, formatQuantity } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

type Named = { id: number; name: string };
type ConsultationLine = {
    id: number;
    quantity: string;
    note: string | null;
    variant: { id: number; sku: string | null; label: string | null; product_name: string | null; active: boolean };
};
type Invited = { id: number; name: string | null; email: string | null; phone: string | null; currency_code: string | null; sent_at: string | null };
type QuotationLine = {
    id: number;
    supplier_consultation_line_id: number;
    available: boolean;
    offered_quantity: string | null;
    unit_price: string | null;
    discount_rate: string;
    tax_rate: string | null;
    supplier_sku: string | null;
    awarded: boolean;
    net_amount: string | null;
    purchase_order: { id: number; purchase_order_number: string } | null;
};
type Quotation = {
    id: number;
    status: string;
    live: boolean;
    supplier: Named | null;
    supplier_reference: string | null;
    received_on: string | null;
    valid_until: string | null;
    currency_code: string;
    lead_time_days: number | null;
    freight_ht: string | null;
    notes: string | null;
    supersedes_quotation_id: number | null;
    recorded_by: string | null;
    rejection_reason: string | null;
    lines: QuotationLine[];
};
type Consultation = {
    id: number;
    consultation_number: string;
    status: string;
    currency_code: string;
    reply_by: string | null;
    notes: string | null;
    store: Named | null;
    created_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    lines: ConsultationLine[];
    suppliers: Invited[];
    quotations: Quotation[];
};
type Can = {
    edit: boolean;
    send: boolean;
    record: boolean;
    award: boolean;
    convert: boolean;
    close: boolean;
    cancel: boolean;
    send_documents: boolean;
};
type Supplier = { id: number; name: string; default_currency_code: string | null };
type Props = {
    consultation: Consultation;
    suppliers: Supplier[];
    today: string;
    can: Can;
    attachments: ProcurementAttachments;
    communications: PurchasingCommunication[];
};
/** `post` of the page-level actions (no form of their own): errors are shown at the top of the page. */
type PagePost = (url: string, data: Record<string, unknown>, done?: () => void) => void;

const statusVariant = (status: string) => (status === 'sent' ? 'warning' : status === 'closed' ? 'success' : status === 'cancelled' ? 'danger' : 'neutral');
const quotationVariant = (status: string) => (status === 'accepted' ? 'success' : status === 'rejected' || status === 'expired' ? 'danger' : status === 'recorded' ? 'info' : 'neutral');

const lineName = (line: ConsultationLine) => [line.variant.product_name, line.variant.label].filter(Boolean).join(' · ') || `#${line.variant.id}`;
const isExpired = (quotation: Quotation, today: string) => quotation.valid_until !== null && quotation.valid_until < today;
const amount = (value: string, currency: string) => `${editablePrice(value)} ${currency}`;

/* Exact sum of the server's decimal strings (scale 4), without floating point. */
const toUnits = (value: string): bigint => {
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole + fraction.slice(0, 4).padEnd(4, '0'));
};
const fromUnits = (value: bigint) => `${value / 10000n}.${String(value % 10000n).padStart(4, '0')}`;

export default function ConsultationShow({ consultation, suppliers, today, can, attachments, communications }: Props) {
    const [emailing, setEmailing] = useState<Invited | null>(null);
    const { t } = useI18n();
    const confirm = useConfirm();
    const [dialog, setDialog] = useState<'cancel' | 'record' | null>(null);
    const [rejecting, setRejecting] = useState<Quotation | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const base = `/procurement/consultations/${consultation.id}`;

    const post: PagePost = (url, data, done) => {
        setErrors([]);
        router.post(url, data as never, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (bag) => setErrors([...new Set(Object.values(bag))]),
            onSuccess: () => done?.(),
        });
    };

    const send = async () => {
        if (await confirm({ title: t('cons.send'), description: t('cons.sendHint') })) post(`${base}/send`, {});
    };
    const close = async () => {
        if (await confirm({ title: t('cons.close'), description: t('cons.closeHint') })) post(`${base}/close`, {});
    };

    return (
        <ProcurementLayout>
            <Head title={consultation.consultation_number} />
            <div className="mb-3 text-sm">
                <Link href="/procurement/consultations" className="text-ink-muted hover:text-ink">
                    ← {t('cons.title')}
                </Link>
            </div>
            <PageHeader
                title={consultation.consultation_number}
                description={t('cons.single')}
                actions={
                    <>
                        <Badge variant={statusVariant(consultation.status)}>{t(`cons.status.${consultation.status}` as TranslationKey)}</Badge>
                        {can.edit && (
                            <ButtonLink href={`${base}/edit`} variant="secondary">
                                {t('common.edit')}
                            </ButtonLink>
                        )}
                        {can.send && (
                            <Button type="button" onClick={send} disabled={busy}>
                                {t('cons.send')}
                            </Button>
                        )}
                        {can.close && (
                            <Button type="button" variant="secondary" onClick={close} disabled={busy}>
                                {t('cons.close')}
                            </Button>
                        )}
                        {can.cancel && (
                            <Button type="button" variant="danger" onClick={() => setDialog('cancel')} disabled={busy}>
                                {t('cons.cancel')}
                            </Button>
                        )}
                    </>
                }
            />

            {consultation.status === 'cancelled' && (
                <Alert tone="danger" title={t('cons.status.cancelled')} className="mb-4">
                    {consultation.cancelled_at && <span className="block">{formatDateTime(consultation.cancelled_at)}</span>}
                    {consultation.cancellation_reason && <span className="whitespace-pre-line">{consultation.cancellation_reason}</span>}
                </Alert>
            )}
            {errors.length > 0 && (
                <Alert tone="danger" className="mb-4">
                    {errors.join(' ')}
                </Alert>
            )}

            <section className="surface-card mb-6 p-5">
                <dl className="grid gap-4 text-sm sm:grid-cols-4">
                    {(
                        [
                            ['purchaseOrders.store', consultation.store?.name],
                            ['po.form.currency', consultation.currency_code],
                            ['cons.replyBy', consultation.reply_by ? formatDate(consultation.reply_by) : null],
                            ['cons.createdBy', consultation.created_by],
                        ] as const
                    ).map(([label, value]) => (
                        <div key={label}>
                            <dt className="text-ink-faint">{t(label)}</dt>
                            <dd className="text-ink">{value ?? '—'}</dd>
                        </div>
                    ))}
                    {consultation.notes && (
                        <div className="sm:col-span-4">
                            <dt className="text-ink-faint">{t('purchaseOrders.notes')}</dt>
                            <dd className="whitespace-pre-line text-ink">{consultation.notes}</dd>
                        </div>
                    )}
                </dl>
            </section>

            <section className="surface-card mb-6">
                <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('cons.invited')}</h2>
                {consultation.suppliers.length === 0 ? (
                    <p className="px-5 py-6 text-center text-sm text-ink-muted">{t('cons.noInvited')}</p>
                ) : (
                    <ul className="divide-y divide-line">
                        {consultation.suppliers.map((supplier) => (
                            <li key={supplier.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
                                <div>
                                    <p className="font-medium text-ink">
                                        {supplier.name ?? `#${supplier.id}`} <bdi className="text-xs font-normal text-ink-muted">{supplier.currency_code}</bdi>
                                    </p>
                                    <p className="text-xs text-ink-muted">
                                        <bdi>{[supplier.email, supplier.phone].filter(Boolean).join(' · ')}</bdi>
                                    </p>
                                    <p className="text-xs text-ink-faint">{supplier.sent_at ? `${t('cons.sentAt')} ${formatDateTime(supplier.sent_at)}` : t('cons.notSent')}</p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <a
                                        href={`${base}/pdf?supplier_id=${supplier.id}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        aria-label={`${t('cons.pdf')} ${supplier.name ?? ''}`}
                                        className="font-semibold text-ink underline hover:text-accent"
                                    >
                                        {t('cons.pdf')}
                                    </a>
                                    {can.send_documents && (
                                        <>
                                            <Button type="button" size="sm" variant="secondary" onClick={() => setEmailing(supplier)} aria-label={`${t('pcomm.send')} ${supplier.name ?? ''}`}>
                                                {t('pcomm.send')}
                                            </Button>
                                            <WhatsAppLinkButton
                                                url={`${base}/whatsapp-link`}
                                                data={{ supplier_id: supplier.id }}
                                                label={t('pcomm.channel.whatsapp_short')}
                                                ariaLabel={`${t('pcomm.channel.whatsapp_short')} ${supplier.name ?? ''}`}
                                            />
                                        </>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="mb-6">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-sm font-semibold text-ink">{t('cons.answers')}</h2>
                    {can.record && (
                        <Button type="button" variant="secondary" onClick={() => setDialog('record')}>
                            {t('cons.record')}
                        </Button>
                    )}
                </div>
                {consultation.quotations.length === 0 ? (
                    <p className="surface-card px-5 py-6 text-center text-sm text-ink-muted">{t('cons.noAnswers')}</p>
                ) : (
                    <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {consultation.quotations.map((quotation) => {
                            const status = quotation.live && isExpired(quotation, today) ? 'expired' : quotation.status;
                            const converted = quotation.lines.some((line) => line.purchase_order);
                            const replaced = consultation.quotations.find((other) => other.id === quotation.supersedes_quotation_id);

                            return (
                                <li key={quotation.id} className="surface-card space-y-2 p-4 text-sm">
                                    <div className="flex items-start justify-between gap-2">
                                        <p className="font-semibold text-ink">{quotation.supplier?.name ?? '—'}</p>
                                        <Badge variant={quotationVariant(status)}>{t(`cons.quote.${status}` as TranslationKey)}</Badge>
                                    </div>
                                    <p className="text-ink-muted">
                                        {quotation.supplier_reference && <bdi className="block">{quotation.supplier_reference}</bdi>}
                                        {quotation.received_on && (
                                            <span className="block">
                                                {t('cons.receivedOn')} {formatDate(quotation.received_on)}
                                                {quotation.recorded_by ? ` · ${quotation.recorded_by}` : ''}
                                            </span>
                                        )}
                                        {quotation.valid_until && (
                                            <span className="block">
                                                {t('cons.validUntil')} {formatDate(quotation.valid_until)}
                                            </span>
                                        )}
                                    </p>
                                    {replaced && (
                                        <p className="text-xs text-ink-faint">
                                            {t('cons.supersedes')} {replaced.received_on ? formatDate(replaced.received_on) : `#${replaced.id}`}
                                        </p>
                                    )}
                                    {quotation.notes && <p className="whitespace-pre-line text-ink-muted">{quotation.notes}</p>}
                                    {quotation.rejection_reason && <p className="whitespace-pre-line text-danger">{quotation.rejection_reason}</p>}
                                    {can.record && quotation.live && !converted && (
                                        <Button type="button" size="sm" variant="ghost" onClick={() => setRejecting(quotation)}>
                                            {t('cons.reject')}
                                        </Button>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </section>

            <ComparisonGrid consultation={consultation} today={today} can={can} busy={busy} post={post} />

            <PurchasingCommunicationsList communications={communications} />
            <ProcurementAttachmentsPanel attachments={attachments} />

            {emailing && can.send_documents && (
                <SendDocumentEmailModal
                    open
                    onClose={() => setEmailing(null)}
                    postUrl={`${base}/email`}
                    extraData={{ supplier_id: emailing.id }}
                    title={`${t('pcomm.consultationEmailTitle')} — ${emailing.name ?? `#${emailing.id}`}`}
                    defaultTo={emailing.email ?? ''}
                    defaultSubject={t('pcomm.consultationSubject').replace('{number}', consultation.consultation_number)}
                    defaultMessage={t('pcomm.consultationMessage').replace('{number}', consultation.consultation_number)}
                    attachmentName={`${consultation.consultation_number}.pdf`}
                    canSend={can.send_documents}
                    mailConfigured
                    canConfigureMail={false}
                />
            )}
            {dialog === 'cancel' && can.cancel && (
                <ReasonDialog title={t('cons.cancel')} label={t('cons.cancelReason')} url={`${base}/cancel`} onClose={() => setDialog(null)} />
            )}
            {rejecting && (
                <ReasonDialog
                    title={t('cons.reject')}
                    description={rejecting.supplier?.name}
                    label={t('cons.rejectReason')}
                    url={`/procurement/supplier-quotations/${rejecting.id}/reject`}
                    onClose={() => setRejecting(null)}
                />
            )}
            {dialog === 'record' && can.record && <RecordDialog consultation={consultation} suppliers={suppliers} today={today} onClose={() => setDialog(null)} />}
        </ProcurementLayout>
    );
}

/** Rows = requested articles, columns = live answers; one award (or none) per row. */
function ComparisonGrid({ consultation, today, can, busy, post }: { consultation: Consultation; today: string; can: Can; busy: boolean; post: PagePost }) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const [choices, setChoices] = useState<Record<number, number | null>>({});
    const columns = consultation.quotations.filter((quotation) => quotation.live);
    const currency = consultation.currency_code;
    const base = `/procurement/consultations/${consultation.id}`;

    const rows = consultation.lines.map((line) => {
        const cells = columns.map((quotation) => {
            const cell = quotation.lines.find((answer) => answer.supplier_consultation_line_id === line.id) ?? null;
            const selectable = cell !== null && cell.available && cell.unit_price !== null && !isExpired(quotation, today);

            return { quotation, cell, selectable };
        });
        const locked = cells.find(({ cell }) => cell?.awarded && cell.purchase_order)?.cell ?? null;
        const saved = cells.find(({ cell }) => cell?.awarded)?.cell?.id ?? null;
        const chosen = choices[line.id];
        let effective: number | null;
        if (locked) effective = locked.id;
        else if (chosen !== undefined && (chosen === null || cells.some(({ cell, selectable }) => selectable && cell?.id === chosen))) effective = chosen;
        else effective = cells.find(({ cell, selectable }) => selectable && cell?.awarded)?.cell?.id ?? null;
        const nets = cells.filter(({ cell, selectable }) => selectable && cell?.net_amount != null).map(({ cell }) => Number(cell!.net_amount));

        return { line, cells, locked, saved, effective, lowest: nets.length > 0 ? Math.min(...nets) : null };
    });

    const dirty = rows.some((row) => row.effective !== row.saved);
    const editable = rows.filter((row) => !row.locked);
    const hasPending = rows.some((row) => row.saved !== null && !row.locked);

    const save = () =>
        post(
            `${base}/award`,
            { awards: editable.map((row) => ({ supplier_consultation_line_id: row.line.id, supplier_quotation_line_id: row.effective })) },
            () => setChoices({}),
        );
    const convert = async () => {
        if (await confirm({ title: t('cons.convert'), description: t('cons.convertHint'), confirmLabel: t('cons.convert') })) post(`${base}/convert`, {});
    };

    if (columns.length === 0) return null;

    return (
        <>
            <h2 className="mb-3 text-sm font-semibold text-ink">{t('cons.comparison')}</h2>
            <TableShell label={t('cons.comparison')}>
                <table className="erp-table min-w-[720px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-3">{t('purchaseOrders.article')}</th>
                            {columns.map((quotation) => (
                                <th key={quotation.id} className="px-4 py-3">
                                    {quotation.supplier?.name ?? '—'}
                                </th>
                            ))}
                            {can.award && <th className="px-4 py-3">{t('cons.noAward')}</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map(({ line, cells, locked, effective, lowest }) => (
                            <tr key={line.id}>
                                <th scope="row" className="px-4 py-3 text-start align-top font-normal">
                                    <span className="block font-medium text-ink">{lineName(line)}</span>
                                    {line.variant.sku && <bdi className="block text-xs text-ink-muted">{line.variant.sku}</bdi>}
                                    <span className="block text-xs text-ink-muted">
                                        {t('purchaseOrders.quantity')} <bdi className="tabular-nums">{formatQuantity(line.quantity)}</bdi>
                                    </span>
                                    {line.note && <span className="block text-xs whitespace-pre-line text-ink-faint">{line.note}</span>}
                                </th>
                                {cells.map(({ quotation, cell, selectable }) => {
                                    const best = selectable && lowest !== null && cell?.net_amount != null && Number(cell.net_amount) === lowest;
                                    const content =
                                        cell === null ? (
                                            <span className="text-ink-faint">—</span>
                                        ) : !cell.available ? (
                                            <span className="text-ink-muted">{t('cons.unavailable')}</span>
                                        ) : (
                                            <span className="block tabular-nums">
                                                {cell.unit_price !== null && (
                                                    <bdi dir="ltr" className="block text-ink">
                                                        {amount(cell.unit_price, currency)}
                                                    </bdi>
                                                )}
                                                {Number(cell.discount_rate) > 0 && (
                                                    <span className="block text-xs text-ink-muted">
                                                        {t('po.form.discount')} <bdi>{editablePrice(cell.discount_rate)}</bdi>
                                                    </span>
                                                )}
                                                {cell.net_amount !== null && (
                                                    <span className="block font-semibold text-ink">
                                                        {t('cons.net')} <bdi dir="ltr">{amount(cell.net_amount, currency)}</bdi>
                                                    </span>
                                                )}
                                                {cell.offered_quantity !== null && Number(cell.offered_quantity) !== Number(line.quantity) && (
                                                    <span className="block text-xs text-warning">
                                                        {t('cons.offeredQuantity')} <bdi>{formatQuantity(cell.offered_quantity)}</bdi>
                                                    </span>
                                                )}
                                                {best && <span className="block text-xs font-semibold text-success">{t('cons.lowest')}</span>}
                                            </span>
                                        );

                                    return (
                                        <td key={quotation.id} className={`px-4 py-3 align-top ${best ? 'bg-success-soft' : ''}`}>
                                            {can.award && cell !== null && !locked ? (
                                                <label className={`flex items-start gap-2 ${selectable ? 'cursor-pointer' : 'opacity-60'}`}>
                                                    <input
                                                        type="radio"
                                                        name={`award-${line.id}`}
                                                        className="mt-1 size-4 shrink-0 accent-primary"
                                                        aria-label={`${t('cons.awardTo')} ${quotation.supplier?.name ?? ''} — ${lineName(line)}`}
                                                        checked={effective === cell.id}
                                                        disabled={!selectable || busy}
                                                        onChange={() => setChoices((current) => ({ ...current, [line.id]: cell.id }))}
                                                    />
                                                    {content}
                                                </label>
                                            ) : (
                                                <>
                                                    {content}
                                                    {cell?.awarded && <Badge variant="success">{t('cons.awarded')}</Badge>}
                                                    {cell?.purchase_order && (
                                                        <Link href={`/procurement/purchase-orders/${cell.purchase_order.id}`} className="mt-1 block font-semibold text-ink underline hover:text-accent">
                                                            <bdi>{cell.purchase_order.purchase_order_number}</bdi>
                                                        </Link>
                                                    )}
                                                </>
                                            )}
                                        </td>
                                    );
                                })}
                                {can.award && (
                                    <td className="px-4 py-3 align-top">
                                        {!locked && (
                                            <input
                                                type="radio"
                                                name={`award-${line.id}`}
                                                className="size-4 cursor-pointer accent-primary"
                                                aria-label={`${t('cons.noAward')} — ${lineName(line)}`}
                                                checked={effective === null}
                                                disabled={busy}
                                                onChange={() => setChoices((current) => ({ ...current, [line.id]: null }))}
                                            />
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                    <tfoot>
                        <tr className="border-t border-line">
                            <th scope="row" className="px-4 py-3 text-start align-top font-medium text-ink-muted">
                                {t('cons.conditions')}
                            </th>
                            {columns.map((quotation) => {
                                const total = rows.reduce((sum, row) => {
                                    const cell = row.cells.find((candidate) => candidate.quotation.id === quotation.id)?.cell;
                                    return cell && cell.id === row.effective && cell.net_amount !== null ? sum + toUnits(cell.net_amount) : sum;
                                }, 0n);

                                return (
                                    <td key={quotation.id} className="px-4 py-3 align-top text-xs text-ink-muted tabular-nums">
                                        <span className="block">
                                            {t('po.form.freight')} <bdi dir="ltr">{quotation.freight_ht === null ? '—' : amount(quotation.freight_ht, currency)}</bdi>
                                        </span>
                                        <span className="block">
                                            {t('cons.leadTime')} <bdi>{quotation.lead_time_days === null ? '—' : formatInteger(quotation.lead_time_days)}</bdi>
                                        </span>
                                        <span className="block">
                                            {t('cons.validUntil')} {quotation.valid_until ? formatDate(quotation.valid_until) : '—'}
                                        </span>
                                        <span className="mt-1 block text-sm font-semibold text-ink">
                                            {t('cons.awardedTotal')} <bdi dir="ltr">{amount(fromUnits(total), currency)}</bdi>
                                        </span>
                                    </td>
                                );
                            })}
                            {can.award && <td />}
                        </tr>
                    </tfoot>
                </table>
            </TableShell>

            {(can.award || can.convert) && (
                <div className="mt-4 flex flex-wrap items-center justify-end gap-3">
                    {dirty && <p className="text-xs text-warning">{t('cons.unsaved')}</p>}
                    {can.award && (
                        <Button type="button" variant="secondary" onClick={save} disabled={busy || !dirty || editable.length === 0}>
                            {t('cons.saveAward')}
                        </Button>
                    )}
                    {can.convert && (
                        <Button type="button" onClick={convert} disabled={busy || dirty || !hasPending}>
                            {t('cons.convert')}
                        </Button>
                    )}
                </div>
            )}
        </>
    );
}

function ReasonDialog({ title, description, label, url, onClose }: { title: string; description?: string; label: string; url: string; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;
    const formId = 'cons-reason-form';

    return (
        <Dialog
            open
            danger
            onClose={onClose}
            size="sm"
            title={title}
            description={description}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.close')}
                    </Button>
                    <Button type="submit" form={formId} variant="danger-solid" loading={form.processing} disabled={!form.data.reason.trim()}>
                        {title}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="px-4 py-4 sm:px-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(url, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <TextAreaField label={label} required maxLength={1000} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} error={errors.reason} />
                {errors.status && (
                    <p role="alert" className="mt-2 text-sm text-danger">
                        {errors.status}
                    </p>
                )}
            </form>
        </Dialog>
    );
}

type Answer = {
    supplier_consultation_line_id: number;
    available: boolean;
    unit_price: string;
    offered_quantity: string;
    discount_rate: string;
    tax_rate: string;
    supplier_sku: string;
};

function RecordDialog({ consultation, suppliers, today, onClose }: { consultation: Consultation; suppliers: Supplier[]; today: string; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({
        supplier_id: '',
        supplier_reference: '',
        received_on: today,
        valid_until: '',
        lead_time_days: '',
        freight_ht: '',
        notes: '',
        lines: consultation.lines.map(
            (line): Answer => ({
                supplier_consultation_line_id: line.id,
                available: true,
                unit_price: '',
                offered_quantity: '',
                discount_rate: '',
                tax_rate: '',
                supplier_sku: '',
            }),
        ),
    });
    const errors = form.errors as Record<string, string>;
    const lines: Answer[] = form.data.lines;
    const formId = 'cons-record-form';
    const invitedIds = consultation.suppliers.map((s) => s.id);
    const invited = suppliers.filter((s) => invitedIds.includes(s.id));
    const others = suppliers.filter((s) => !invitedIds.includes(s.id));

    const patch = (index: number, values: Partial<Answer>) =>
        form.setData((data) => ({ ...data, lines: data.lines.map((row: Answer, i: number) => (i === index ? { ...row, ...values } : row)) }));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const decimal = (value: string) => (value.trim() ? normalizePriceInput(value) : null);
        form.transform((data) => ({
            supplier_id: data.supplier_id,
            supplier_reference: data.supplier_reference || null,
            received_on: data.received_on || null,
            valid_until: data.valid_until || null,
            lead_time_days: data.lead_time_days.trim() || null,
            freight_ht: decimal(data.freight_ht),
            notes: data.notes || null,
            lines: data.lines.map((row: Answer) => ({
                supplier_consultation_line_id: row.supplier_consultation_line_id,
                available: row.available,
                unit_price: row.available ? decimal(row.unit_price) : null,
                offered_quantity: row.available ? decimal(row.offered_quantity) : null,
                discount_rate: row.available ? decimal(row.discount_rate) : null,
                tax_rate: row.available ? decimal(row.tax_rate) : null,
                supplier_sku: row.supplier_sku || null,
            })),
        }));
        form.post(`/procurement/consultations/${consultation.id}/quotations`, { preserveScroll: true, onSuccess: onClose });
    };

    const option = (supplier: Supplier) => (
        <option key={supplier.id} value={supplier.id}>
            {supplier.name}
        </option>
    );

    return (
        <Dialog
            open
            onClose={onClose}
            size="xl"
            title={t('cons.record')}
            description={`${consultation.consultation_number} · ${consultation.currency_code}`}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} loading={form.processing}>
                        {t('common.save')}
                    </Button>
                </div>
            }
        >
            <form id={formId} onSubmit={submit} className="space-y-4 px-4 py-4 sm:px-6">
                {(errors.status || errors.lines) && <Alert tone="danger">{[errors.status, errors.lines].filter(Boolean).join(' ')}</Alert>}
                <div className="grid gap-4 sm:grid-cols-3">
                    <SelectField
                        label={t('purchaseOrders.supplier')}
                        required
                        value={form.data.supplier_id}
                        onChange={(e) => form.setData('supplier_id', e.target.value)}
                        error={errors.supplier_id}
                    >
                        <option value="">{t('po.form.chooseSupplier')}</option>
                        {invited.length > 0 && <optgroup label={t('cons.invited')}>{invited.map(option)}</optgroup>}
                        {others.length > 0 && <optgroup label={t('cons.otherSuppliers')}>{others.map(option)}</optgroup>}
                    </SelectField>
                    <TextField
                        label={t('cons.supplierReference')}
                        maxLength={100}
                        value={form.data.supplier_reference}
                        onChange={(e) => form.setData('supplier_reference', e.target.value)}
                        error={errors.supplier_reference}
                    />
                    <DateField label={t('cons.receivedOn')} max={today} value={form.data.received_on} onChange={(value) => form.setData('received_on', value)} error={errors.received_on} />
                    <DateField
                        label={t('cons.validUntil')}
                        min={form.data.received_on || undefined}
                        value={form.data.valid_until}
                        onChange={(value) => form.setData('valid_until', value)}
                        error={errors.valid_until}
                    />
                    <TextField
                        label={t('cons.leadTime')}
                        inputMode="numeric"
                        value={form.data.lead_time_days}
                        onChange={(e) => form.setData('lead_time_days', e.target.value)}
                        error={errors.lead_time_days}
                    />
                    <TextField
                        label={t('po.form.freight')}
                        inputMode="decimal"
                        value={form.data.freight_ht}
                        onChange={(e) => form.setData('freight_ht', e.target.value)}
                        error={errors.freight_ht}
                    />
                    <TextAreaField
                        label={t('purchaseOrders.notes')}
                        maxLength={2000}
                        className="sm:col-span-3"
                        value={form.data.notes}
                        onChange={(e) => form.setData('notes', e.target.value)}
                        error={errors.notes}
                    />
                </div>

                {consultation.lines.map((line, index) => {
                    const answer = lines[index]!;
                    const error = (field: string) => errors[`lines.${index}.${field}`];
                    const field = (key: 'unit_price' | 'offered_quantity' | 'discount_rate' | 'tax_rate') => ({
                        inputMode: 'decimal' as const,
                        value: answer[key],
                        disabled: !answer.available,
                        onChange: (e: { target: { value: string } }) => patch(index, { [key]: e.target.value }),
                        error: error(key),
                    });

                    return (
                        <fieldset key={line.id} className="rounded-field border border-line p-3">
                            <legend className="px-1 text-sm font-medium text-ink">
                                {lineName(line)} · <bdi className="tabular-nums">{formatQuantity(line.quantity)}</bdi>
                            </legend>
                            <Checkbox label={t('cons.available')} checked={answer.available} onChange={(e) => patch(index, { available: e.target.checked })} />
                            <div className="mt-2 grid gap-3 sm:grid-cols-5">
                                <TextField label={t('purchaseOrders.unitPrice')} required={answer.available} {...field('unit_price')} />
                                <TextField label={t('cons.offeredQuantity')} {...field('offered_quantity')} />
                                <TextField label={t('po.form.discount')} {...field('discount_rate')} />
                                <TextField label={t('po.form.vat')} {...field('tax_rate')} />
                                <TextField
                                    label={t('po.form.supplierSku')}
                                    maxLength={100}
                                    value={answer.supplier_sku}
                                    onChange={(e) => patch(index, { supplier_sku: e.target.value })}
                                    error={error('supplier_sku')}
                                />
                            </div>
                        </fieldset>
                    );
                })}
            </form>
        </Dialog>
    );
}
