import SendDocumentEmailModal from '@/components/documents/SendDocumentEmailModal';
import { formatScaled, interpolate, parseScaled } from '@/components/finance/supplier-invoices/math';
import { ErrorsAlert, ReasonDialog } from '@/components/procurement/SupplierDocumentDialogs';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import { Dialog } from '@/components/ui/Dialog';
import { TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatDate, formatDateTime, formatMoney, formatQuantity } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

const BASE = '/finance/supplier-credit-notes';

type Ref = { id: number; number: string } | null;
type Obligation = { id: number; number: string; due_date: string | null; open: string };
type Allocation = { id: number; obligation_number: string | null; due_date: string | null; amount: string; allocated_on: string | null; reversed_at: string | null; reversal_reason: string | null };
type Note = {
    id: number;
    internal_number: string;
    credit_note_number: string;
    status: 'draft' | 'approved' | 'void';
    credit_note_date: string | null;
    supplier: string | null;
    store: string | null;
    currency_code: string;
    base_currency: string;
    exchange_rate: string | null;
    subtotal_ht: string;
    total_tva: string;
    total_ttc: string;
    notes: string | null;
    row_version: number;
    created_by: string | null;
    approved_by: string | null;
    approved_at: string | null;
    voided_at: string | null;
    void_reason: string | null;
    purchase_order: Ref;
    supplier_return: Ref;
    supplier_invoice: Ref;
    lines: { id: number; position: number; kind: 'return' | 'price' | 'other'; description: string; sku: string | null; quantity: string; unit_price_ht: string; tax_rate_percent: string; line_ht: string; line_ttc: string }[];
    allocations: Allocation[];
    allocated: string;
    available: string;
};
type Props = {
    creditNote: Note;
    obligations: Obligation[];
    email: { to: string | null; mail_configured: boolean };
    can: { edit: boolean; approve: boolean; approve_blocked_four_eyes: boolean; void: boolean; allocate: boolean; send: boolean };
};

export default function SupplierCreditNoteShow({ creditNote: note, obligations, email, can }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const errors = usePage().props.errors as Record<string, string>;
    const [allocating, setAllocating] = useState(false);
    const [voiding, setVoiding] = useState(false);
    const [reversing, setReversing] = useState<Allocation | null>(null);
    const [approving, setApproving] = useState(false);
    const [sending, setSending] = useState(false);
    const c = note.currency_code;
    const hasCredit = (parseScaled(note.available) ?? 0n) > 0n;

    const approve = async () => {
        if (!(await confirm({ title: t('supplierCreditNotes.approve'), description: t('supplierCreditNotes.approveConfirm'), confirmLabel: t('supplierCreditNotes.approve') }))) return;
        router.post(`${BASE}/${note.id}/approve`, { row_version: note.row_version }, { preserveScroll: true, onStart: () => setApproving(true), onFinish: () => setApproving(false) });
    };
    const fact = (label: string, value: React.ReactNode) => (
        <div className="min-w-0">
            <dt className="text-xs text-ink-faint">{label}</dt>
            <dd className="text-sm text-ink">{value || '—'}</dd>
        </div>
    );
    const link = (label: string, ref: Ref, base: string) =>
        ref &&
        fact(
            label,
            <Link href={`${base}/${ref.id}`} className="underline">
                <bdi>{ref.number}</bdi>
            </Link>,
        );
    const th = 'px-4 py-3';

    return (
        <ApplicationShell wide>
            <Head title={note.internal_number} />
            <div className="mb-3 text-sm">
                <Link href={BASE} className="text-ink-muted hover:text-ink">
                    ← {t('supplierCreditNotes.title')}
                </Link>
            </div>
            <PageHeader
                title={note.internal_number}
                description={[note.supplier, note.credit_note_number].filter(Boolean).join(' · ')}
                actions={
                    <>
                        <Badge variant={note.status === 'approved' ? 'success' : note.status === 'void' ? 'danger' : 'neutral'}>{t(`supplierCreditNotes.status.${note.status}`)}</Badge>
                        {can.edit && (
                            <ButtonLink href={`${BASE}/${note.id}/edit`} size="sm" variant="secondary">
                                {t('common.edit')}
                            </ButtonLink>
                        )}
                        {can.approve && (
                            <Button type="button" size="sm" loading={approving} onClick={approve}>
                                {t('supplierCreditNotes.approve')}
                            </Button>
                        )}
                        {can.allocate && hasCredit && (
                            <Button type="button" size="sm" onClick={() => setAllocating(true)}>
                                {t('supplierCreditNotes.allocate')}
                            </Button>
                        )}
                        {can.void && (
                            <Button type="button" size="sm" variant="danger" onClick={() => setVoiding(true)}>
                                {t('supplierCreditNotes.void')}
                            </Button>
                        )}
                        <a href={`${BASE}/${note.id}/pdf`} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-9 items-center justify-center rounded-field border border-line-strong bg-surface px-3 text-[13px] font-semibold text-ink shadow-xs transition-soft hover:bg-sage focus-visible:outline-2 focus-visible:outline-offset-2">
                            {t('supplierDocs.pdf')}
                        </a>
                        {can.send && (
                            <Button type="button" size="sm" variant="secondary" onClick={() => setSending(true)}>
                                {t('supplierDocs.send')}
                            </Button>
                        )}
                    </>
                }
            />
            <ErrorsAlert errors={errors} />
            {can.approve_blocked_four_eyes && (
                <Alert tone="info" className="mb-4">
                    <p>{t('supplierCreditNotes.fourEyes')}</p>
                </Alert>
            )}

            <section className="surface-card mb-6 p-5">
                <dl className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                    {fact(t('supplierCreditNotes.col.date'), note.credit_note_date ? formatDate(note.credit_note_date) : null)}
                    {fact(t('supplierCreditNotes.col.store'), note.store)}
                    {link(t('supplierCreditNotes.linkedReturn'), note.supplier_return, '/procurement/supplier-returns')}
                    {link(t('supplierCreditNotes.linkedOrder'), note.purchase_order, '/procurement/purchase-orders')}
                    {link(t('supplierCreditNotes.linkedInvoice'), note.supplier_invoice, '/finance/factures-fournisseurs')}
                    {note.exchange_rate && fact(`${t('supplierCreditNotes.exchangeRate')} (${note.base_currency})`, <bdi>{editablePrice(note.exchange_rate)}</bdi>)}
                    {fact(t('supplierCreditNotes.createdBy'), note.created_by)}
                    {note.approved_at && fact(t('supplierCreditNotes.approvedBy'), [note.approved_by, formatDateTime(note.approved_at)].filter(Boolean).join(' · '))}
                    {note.voided_at && fact(t('supplierCreditNotes.voidedAt'), formatDateTime(note.voided_at))}
                </dl>
                {note.notes && <p className="mt-4 whitespace-pre-line text-sm text-ink-muted">{note.notes}</p>}
                {note.void_reason && <p className="mt-4 whitespace-pre-line rounded-field bg-danger-soft px-3 py-2 text-sm text-danger">{note.void_reason}</p>}
            </section>

            <section className="surface-card mb-6 overflow-hidden">
                <h2 className="border-b border-line px-4 py-3 text-base font-semibold">{t('supplierCreditNotes.lines')}</h2>
                <div className="overflow-x-auto">
                    <table className="erp-table min-w-[760px] text-sm">
                        <thead>
                            <tr>
                                <th className={th}>#</th>
                                <th className={th}>{t('supplierCreditNotes.lineDescription')}</th>
                                <th className={th}>{t('supplierCreditNotes.kind')}</th>
                                <th className={`${th} text-end`}>{t('supplierCreditNotes.quantity')}</th>
                                <th className={`${th} text-end`}>{t('supplierCreditNotes.unitPrice')}</th>
                                <th className={`${th} text-end`}>{t('supplierCreditNotes.taxRate')}</th>
                                <th className={`${th} text-end`}>{t('supplierCreditNotes.col.total')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {note.lines.map((line) => (
                                <tr key={line.id}>
                                    <td className={th}>{line.position}</td>
                                    <td className={th}>
                                        {line.description}
                                        {line.sku && <span className="block text-xs text-ink-muted"><bdi>{line.sku}</bdi></span>}
                                    </td>
                                    <td className={th}>{t(`supplierCreditNotes.kind.${line.kind}`)}</td>
                                    <td className={`${th} text-end tabular-nums`}>{formatQuantity(line.quantity)}</td>
                                    <td className={`${th} text-end tabular-nums`}>{formatMoney(line.unit_price_ht, c)}</td>
                                    <td className={`${th} text-end tabular-nums`}>{formatQuantity(line.tax_rate_percent)} %</td>
                                    <td className={`${th} text-end font-medium tabular-nums`}>{formatMoney(line.line_ttc, c)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <dl className="grid gap-3 border-t border-line p-4 text-sm sm:grid-cols-5">
                    {fact(t('supplierCreditNotes.subtotalHt'), formatMoney(note.subtotal_ht, c))}
                    {fact(t('supplierCreditNotes.totalTva'), formatMoney(note.total_tva, c))}
                    {fact(t('supplierCreditNotes.col.total'), <strong>{formatMoney(note.total_ttc, c)}</strong>)}
                    {fact(t('supplierCreditNotes.col.allocated'), formatMoney(note.allocated, c))}
                    {fact(t('supplierCreditNotes.available'), note.status === 'approved' ? <strong>{formatMoney(note.available, c)}</strong> : '—')}
                </dl>
            </section>

            <section className="surface-card overflow-hidden">
                <h2 className="border-b border-line px-4 py-3 text-base font-semibold">{t('supplierCreditNotes.allocations')}</h2>
                {note.allocations.length === 0 ? (
                    <p className="p-4 text-sm text-ink-muted">{t('supplierCreditNotes.noAllocations')}</p>
                ) : (
                    <ul className="divide-y divide-line">
                        {note.allocations.map((row) => (
                            <li key={row.id} className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm">
                                <bdi className="font-medium">{row.obligation_number}</bdi>
                                {row.due_date && <span className="text-ink-muted">{t('supplierCreditNotes.dueDate')} {formatDate(row.due_date)}</span>}
                                {row.allocated_on && <span className="text-ink-muted">{formatDate(row.allocated_on)}</span>}
                                <span className={`ms-auto tabular-nums ${row.reversed_at ? 'text-ink-faint line-through' : 'font-medium'}`}>{formatMoney(row.amount, c)}</span>
                                {row.reversed_at ? (
                                    <>
                                        <Badge size="sm" variant="danger">{t('supplierCreditNotes.reversed')}</Badge>
                                        <span className="w-full text-xs text-ink-muted">{row.reversal_reason}</span>
                                    </>
                                ) : (
                                    can.allocate && (
                                        <Button type="button" size="sm" variant="secondary" onClick={() => setReversing(row)}>
                                            {t('supplierCreditNotes.reverse')}
                                        </Button>
                                    )
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {sending && can.send && (
                <SendDocumentEmailModal
                    open
                    onClose={() => setSending(false)}
                    postUrl={`${BASE}/${note.id}/send`}
                    title={t('supplierDocs.emailTitle')}
                    defaultTo={email.to ?? ''}
                    defaultSubject={t('supplierDocs.creditSubject').replace('{number}', note.internal_number)}
                    defaultMessage={t('supplierDocs.creditMessage').replace('{number}', note.internal_number)}
                    attachmentName={`${note.internal_number}.pdf`}
                    canSend={can.send}
                    mailConfigured={email.mail_configured}
                    canConfigureMail={false}
                />
            )}
            {allocating && can.allocate && <AllocationDialog note={note} obligations={obligations} onClose={() => setAllocating(false)} />}
            {voiding && <ReasonDialog url={`${BASE}/${note.id}/void`} title={t('supplierCreditNotes.void')} description={note.internal_number} confirmLabel={t('supplierCreditNotes.void')} onClose={() => setVoiding(false)} />}
            {reversing && <ReasonDialog url={`${BASE}/${note.id}/allocations/${reversing.id}/reverse`} title={t('supplierCreditNotes.reverse')} description={reversing.obligation_number ?? undefined} confirmLabel={t('supplierCreditNotes.reverse')} onClose={() => setReversing(null)} />}
        </ApplicationShell>
    );
}

function AllocationDialog({ note, obligations, onClose }: { note: Note; obligations: Obligation[]; onClose: () => void }) {
    const { t } = useI18n();
    const [amounts, setAmounts] = useState<Record<number, string>>({});
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const available = parseScaled(note.available) ?? 0n;
    const parsed = (id: number) => parseScaled(normalizePriceInput(amounts[id] ?? ''));
    const total = obligations.reduce((sum, row) => sum + (parsed(row.id) ?? 0n), 0n);
    const entered = obligations.filter((row) => (amounts[row.id] ?? '').trim() !== '');
    const invalid = (row: Obligation) => {
        if ((amounts[row.id] ?? '').trim() === '') return false;
        const value = parsed(row.id);
        return value === null || value <= 0n || value > (parseScaled(row.open) ?? 0n);
    };
    const ready = entered.length > 0 && !entered.some(invalid) && total <= available;

    const fill = (row: Obligation) => {
        const left = available - total + (parsed(row.id) ?? 0n);
        const open = parseScaled(row.open) ?? 0n;
        const value = left < open ? left : open;
        setAmounts({ ...amounts, [row.id]: value > 0n ? editablePrice(formatScaled(value)) : '' });
    };
    const submit = () => {
        if (!ready) return;
        router.post(
            `${BASE}/${note.id}/allocations`,
            { allocations: entered.map((row) => ({ obligation_id: row.id, amount: normalizePriceInput(amounts[row.id]!) })) },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (bag) => setErrors(bag as Record<string, string>),
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog
            open
            onClose={onClose}
            title={t('supplierCreditNotes.allocate')}
            description={interpolate(t('supplierCreditNotes.allocateSummary'), { available: formatMoney(note.available, note.currency_code), total: formatMoney(formatScaled(total), note.currency_code) })}
            dismissible={!processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" onClick={submit} disabled={!ready} loading={processing}>
                        {t('supplierCreditNotes.allocate')}
                    </Button>
                </div>
            }
        >
            <div className="space-y-3 px-4 py-4 sm:px-6">
                <ErrorsAlert errors={errors} className="" />
                {total > available && <Alert tone="danger">{t('supplierCreditNotes.overAllocated')}</Alert>}
                {obligations.length === 0 ? (
                    <p className="text-sm text-ink-muted">{t('supplierCreditNotes.noObligations')}</p>
                ) : (
                    <ul className="divide-y divide-line">
                        {obligations.map((row) => (
                            <li key={row.id} className="flex flex-wrap items-end gap-3 py-3 text-sm">
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium text-ink"><bdi>{row.number}</bdi></p>
                                    <p className="text-xs text-ink-muted">
                                        {row.due_date ? `${t('supplierCreditNotes.dueDate')} ${formatDate(row.due_date)} · ` : ''}
                                        {t('supplierCreditNotes.openAmount')} {formatMoney(row.open, note.currency_code)}
                                    </p>
                                </div>
                                <TextField
                                    className="w-36"
                                    label={t('supplierCreditNotes.amount')}
                                    inputMode="decimal"
                                    value={amounts[row.id] ?? ''}
                                    onChange={(e) => setAmounts({ ...amounts, [row.id]: e.target.value })}
                                    error={invalid(row) ? t('supplierCreditNotes.invalidAmount') : undefined}
                                />
                                <Button type="button" size="sm" variant="secondary" onClick={() => fill(row)}>
                                    {t('supplierCreditNotes.fill')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Dialog>
    );
}
