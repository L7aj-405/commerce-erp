import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField, TextField } from '@/components/ui/form';
import { SearchableSelect } from '@/components/ui/SearchableSelect';
import type { SelectOption } from '@/components/ui/SearchableSelect';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import { formatDate, formatDateTime, formatQuantity } from '@/utils/format';
import { normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

export type GoodsReceiptSummary = {
    id: number;
    receipt_number: string;
    status: 'draft' | 'posted' | 'reversed';
    received_on: string | null;
    supplier_delivery_reference: string | null;
    posted_by: string | null;
    url: string;
};
export type PurchaseSubstitution = {
    id: number;
    purchase_order_line_id: number;
    status: 'requested' | 'approved' | 'rejected';
    substitute: { id: number; sku: string | null; label: string | null; product: string | null };
    quantity: string;
    remaining: string | null;
    reason: string;
    requested_by: string | null;
    requested_by_me: boolean;
    decided_by: string | null;
    decided_at: string | null;
    decision_note: string | null;
};

export const substituteName = (s: PurchaseSubstitution) =>
    [s.substitute.product, s.substitute.label].filter(Boolean).join(' · ') || s.substitute.sku || `#${s.substitute.id}`;

export const receiptStatusVariant = (status: string) => (status === 'posted' ? 'success' : status === 'reversed' ? 'danger' : 'neutral');

/**
 * Numbered goods receipts (Bons de réception) of the order. PUR-UAT-FIX-01: quantities received directly on a line
 * ("Réceptionner" on the line) create no numbered receipt; the card says so instead of claiming nothing was received.
 */
export function GoodsReceiptsCard({
    receipts,
    directReceiptCount = 0,
    canDeliver = false,
}: {
    receipts: GoodsReceiptSummary[];
    directReceiptCount?: number;
    canDeliver?: boolean;
}) {
    const { t } = useI18n();

    return (
        <section className="surface-card mb-6">
            <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('grn.list.title')}</h2>
            {directReceiptCount > 0 && (
                <p className="border-b border-line px-5 py-3 text-sm text-ink-muted">
                    {t(directReceiptCount === 1 ? 'grn.list.directOne' : 'grn.list.directMany').replace('{count}', String(directReceiptCount))}
                </p>
            )}
            {receipts.length === 0 ? (
                <p className="px-5 py-4 text-sm text-ink-muted">
                    {directReceiptCount > 0 ? t('grn.list.emptyNumbered') : t('grn.list.empty')}
                    {canDeliver ? ` ${t('grn.list.deliveryHint')}` : ''}
                </p>
            ) : (
                <ul className="divide-y divide-line">
                    {receipts.map((receipt) => (
                        <li key={receipt.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 text-sm">
                            <Link href={receipt.url} className="rounded-field font-medium text-ink underline underline-offset-2 focus-visible:outline-2">
                                <bdi>{receipt.receipt_number}</bdi>
                            </Link>
                            <Badge size="sm" variant={receiptStatusVariant(receipt.status)}>
                                {t(`grn.status.${receipt.status}` as const)}
                            </Badge>
                            <span className="text-xs text-ink-muted">
                                {receipt.received_on ? formatDate(receipt.received_on) : '—'}
                                {receipt.supplier_delivery_reference ? <> · <bdi>{receipt.supplier_delivery_reference}</bdi></> : null}
                                {receipt.posted_by ? ` · ${receipt.posted_by}` : ''}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export function SubstitutionsCard({
    substitutions,
    lines,
    canApprove,
}: {
    substitutions: PurchaseSubstitution[];
    lines: Array<{ id: number; article: string }>;
    canApprove: boolean;
}) {
    const { t } = useI18n();
    const approval = useForm({});
    const [approvingId, setApprovingId] = useState<number | null>(null);
    const [rejecting, setRejecting] = useState<PurchaseSubstitution | null>(null);
    const approvalErrors = Object.values(approval.errors as Record<string, string>);
    const statusVariant = { requested: 'warning', approved: 'success', rejected: 'danger' } as const;

    return (
        <section className="surface-card mb-6">
            <h2 className="border-b border-line px-5 py-3 text-sm font-semibold text-ink">{t('psub.title')}</h2>
            {approvalErrors.length > 0 && (
                <p role="alert" className="px-5 pt-3 text-sm text-danger">
                    {approvalErrors.join(' ')}
                </p>
            )}
            {substitutions.length === 0 ? (
                <p className="px-5 py-4 text-sm text-ink-muted">{t('psub.empty')}</p>
            ) : (
                <ul className="divide-y divide-line">
                    {substitutions.map((s) => (
                        <li key={s.id} className="flex flex-wrap items-start justify-between gap-3 px-5 py-3 text-sm">
                            <div className="min-w-0 flex-1">
                                <p className="flex flex-wrap items-center gap-2 font-medium text-ink">
                                    <span>{substituteName(s)}</span>
                                    <Badge size="sm" variant={statusVariant[s.status]}>
                                        {t(`psub.status.${s.status}` as const)}
                                    </Badge>
                                </p>
                                <p className="mt-0.5 text-xs text-ink-muted">
                                    {t('psub.replaces')} {lines.find((line) => line.id === s.purchase_order_line_id)?.article || '—'}
                                </p>
                                <p className="mt-0.5 text-xs text-ink-muted">
                                    {t('psub.quantity')} <bdi className="font-medium tabular-nums text-ink">{formatQuantity(s.quantity)}</bdi>
                                    {s.remaining !== null && (
                                        <>
                                            {' · '}
                                            {t('psub.remaining')} <bdi className="font-medium tabular-nums text-ink">{formatQuantity(s.remaining)}</bdi>
                                        </>
                                    )}
                                </p>
                                <p className="mt-0.5 whitespace-pre-line text-xs text-ink-muted">
                                    {t('psub.reason')} : {s.reason}
                                </p>
                                <p className="mt-0.5 text-xs text-ink-faint">
                                    {t('psub.requestedBy')} {s.requested_by ?? '—'}
                                    {s.decided_by ? ` · ${t('psub.decidedBy')} ${s.decided_by}` : ''}
                                    {s.decided_at ? ` · ${formatDateTime(s.decided_at)}` : ''}
                                    {s.decision_note ? ` — ${s.decision_note}` : ''}
                                </p>
                            </div>
                            {s.status === 'requested' && canApprove && !s.requested_by_me && (
                                <div className="flex gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        disabled={approval.processing}
                                        loading={approval.processing && approvingId === s.id}
                                        onClick={() => {
                                            setApprovingId(s.id);
                                            approval.post(`/procurement/purchase-substitutions/${s.id}/approve`, { preserveScroll: true });
                                        }}
                                    >
                                        {t('psub.approve')}
                                    </Button>
                                    <Button type="button" size="sm" variant="danger" disabled={approval.processing} onClick={() => setRejecting(s)}>
                                        {t('psub.reject')}
                                    </Button>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {rejecting && <RejectSubstitutionDialog substitution={rejecting} onClose={() => setRejecting(null)} />}
        </section>
    );
}

function RejectSubstitutionDialog({ substitution, onClose }: { substitution: PurchaseSubstitution; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ note: '' });
    const errors = form.errors as Record<string, string>;
    const other = Object.entries(errors).filter(([key]) => key !== 'note');
    const formId = `psub-reject-${substitution.id}`;
    const ready = form.data.note.trim().length >= 3;

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t('psub.rejectTitle')}
            description={substituteName(substitution)}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} variant="danger-solid" disabled={!ready} loading={form.processing}>
                        {t('psub.reject')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="space-y-3 px-4 py-4 sm:px-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!ready) return;
                    form.post(`/procurement/purchase-substitutions/${substitution.id}/reject`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <TextAreaField label={t('psub.rejectNote')} required minLength={3} maxLength={1000} autoFocus value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} error={errors.note} />
                {other.length > 0 && (
                    <p role="alert" className="text-sm text-danger">
                        {other.map(([, message]) => message).join(' ')}
                    </p>
                )}
            </form>
        </Dialog>
    );
}

type Hit = { id: number; sku: string | null; label: string | null; product_name: string | null };
const toOption = (hit: Hit): SelectOption => ({
    value: String(hit.id),
    label: [hit.product_name, hit.label].filter(Boolean).join(' · ') || `#${hit.id}`,
    description: hit.sku ?? undefined,
});

export function SubstitutionRequestDialog({
    orderId,
    line,
    onClose,
}: {
    orderId: number;
    line: { id: number; article: string; remaining_quantity: string };
    onClose: () => void;
}) {
    const { t } = useI18n();
    const form = useForm({ substitute_variant_id: '', quantity: String(Number(line.remaining_quantity)), reason: '' });
    const errors = form.errors as Record<string, string>;
    const other = Object.entries(errors).filter(([key]) => !['substitute_variant_id', 'quantity', 'reason'].includes(key));
    const formId = `psub-request-${line.id}`;
    const [query, setQuery] = useState('');
    const [hits, setHits] = useState<Hit[]>([]);
    const [selected, setSelected] = useState<SelectOption | null>(null);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const quantity = Number(normalizePriceInput(form.data.quantity));
    const ready = form.data.substitute_variant_id !== '' && quantity > 0 && quantity <= Number(line.remaining_quantity) && form.data.reason.trim().length >= 3;

    useEffect(() => {
        const term = query.trim();
        setHits([]);
        setFailed(false);
        if (term.length < 2) {
            setLoading(false);
            return;
        }
        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(`/procurement/purchase-orders/variant-search?${new URLSearchParams({ q: term })}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error(String(response.status));
                const json = (await response.json()) as { data?: Hit[] };
                setHits(json.data ?? []);
            } catch (caught) {
                if ((caught as { name?: string }).name === 'AbortError') return;
                setFailed(true);
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 250);
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [query]);

    const options = hits.map(toOption);
    if (selected && !options.some((option) => option.value === selected.value)) options.unshift(selected);

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t('psub.request')}
            description={line.article || undefined}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} disabled={!ready} loading={form.processing}>
                        {t('psub.submit')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                className="min-h-96 space-y-3 px-4 py-4 sm:px-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!ready) return;
                    form.transform((data) => ({ ...data, quantity: normalizePriceInput(data.quantity) }));
                    form.post(`/procurement/purchase-orders/${orderId}/lines/${line.id}/substitutions`, { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <SearchableSelect
                    label={t('psub.article')}
                    required
                    options={options}
                    value={form.data.substitute_variant_id || null}
                    onChange={(value, option) => {
                        setSelected(option);
                        form.setData('substitute_variant_id', value ?? '');
                    }}
                    onQueryChange={setQuery}
                    loading={loading}
                    placeholder={t('po.form.searchPlaceholder')}
                    emptyLabel={failed ? t('po.form.searchError') : query.trim().length < 2 ? t('po.form.searchMin') : t('po.form.searchEmpty')}
                    error={errors.substitute_variant_id}
                />
                <TextField
                    label={t('psub.quantity')}
                    hint={`${t('grn.delivery.remaining')} ${formatQuantity(line.remaining_quantity)}`}
                    inputMode="decimal"
                    required
                    value={form.data.quantity}
                    onChange={(e) => form.setData('quantity', e.target.value)}
                    error={errors.quantity}
                />
                <TextAreaField label={t('psub.reason')} required minLength={3} maxLength={1000} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} error={errors.reason} />
                {other.length > 0 && (
                    <p role="alert" className="text-sm text-danger">
                        {other.map(([, message]) => message).join(' ')}
                    </p>
                )}
            </form>
        </Dialog>
    );
}
