import { ProgressBar } from '@/components/ui/FinanceVisuals';
import { planSettlement } from '@/components/finance/settlementPlan';
import { label, paymentMethodLabel } from '@/utils/labels';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { SelectField, TextAreaField, TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatBusinessDate, formatMoney } from '@/utils/format';
import { useBusinessToday } from '@/utils/businessDate';
import { newOperationId } from '@/utils/uuid';
import { router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';

export type OpenOrder = { id: number; order_number: string; sale_date: string; due_date: string | null; total_incl_tax: string; currency_code: string; remaining: string; is_overdue: boolean };
type AllocationMode = 'auto' | 'manual' | 'none';
export type FinAccount = { id: number; name: string; code: string; currency_code: string; accepted_methods: string[] };
const METHODS = ['cash', 'card', 'bank_transfer', 'cheque'] as const;

/**
 * Customer-centric settlement form: one payment, allocated to the customer's open ORDERS of the active store, in the receiving
 * account's currency (automatic "oldest due first" from the server, manual, or none = advance). Live checks only prevent obvious
 * mistakes (UX-58): the server re-validates everything and is the only authority.
 */
export function SettlementForm({ customerId, accounts, orders, embedded = false, onDone, onCancel }: { customerId: number; accounts: FinAccount[]; orders: OpenOrder[]; embedded?: boolean; onDone?: () => void; onCancel?: () => void }) {
    const { t } = useI18n();
    const today = useBusinessToday();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [operationId, setOperationId] = useState(newOperationId);
    // Start on an account in the currency the customer actually owes (the user can still pick any account).
    const initial = accounts.find((a) => orders.some((o) => o.currency_code === a.currency_code)) ?? accounts[0];
    const [account, setAccount] = useState(initial?.id ? String(initial.id) : '');
    const [method, setMethod] = useState<string>(initial?.accepted_methods.includes('bank_transfer') === false ? (initial.accepted_methods[0] ?? 'bank_transfer') : 'bank_transfer');
    const [amount, setAmount] = useState('');
    const [date, setDate] = useState(today);
    const [reference, setReference] = useState('');
    const [notes, setNotes] = useState('');
    const [mode, setMode] = useState<AllocationMode>('auto');
    const [manual, setManual] = useState<Record<number, string>>({});
    const [auto, setAuto] = useState<{ key: string; entries: Record<number, string> }>({ key: '', entries: {} });
    const [previewFailed, setPreviewFailed] = useState(false);
    const [accepted, setAccepted] = useState('');
    const [busy, setBusy] = useState(false);
    const base = `/finance/clients/comptes/${customerId}`;
    const compatible = accounts.filter((a) => a.accepted_methods.includes(method));
    const chosen = compatible.find((a) => String(a.id) === account);
    const currency = chosen?.currency_code ?? accounts[0]?.currency_code ?? 'MAD';
    // FCUX-15: an account that does not accept the chosen method is never kept selected (the server still validates the pair).
    const changeMethod = (next: string) => {
        setMethod(next);
        const stillValid = accounts.find((a) => String(a.id) === account)?.accepted_methods.includes(next);
        if (!stillValid) setAccount(String(accounts.find((a) => a.accepted_methods.includes(next))?.id ?? ''));
    };

    const normalized = planSettlement(orders, currency, amount, {}).amount;
    const autoKey = mode === 'auto' && normalized ? `${currency}|${normalized}` : '';
    useEffect(() => {
        if (!autoKey) return;
        let stale = false;
        const timer = window.setTimeout(async () => {
            try {
                const { data } = await axios.post(`${base}/reglement/apercu`, { amount: normalized, currency_code: currency });
                const entries: Record<number, string> = {};
                (data.allocations as { sales_order_id: number; amount: string }[]).forEach((row) => (entries[row.sales_order_id] = row.amount));
                if (!stale) { setAuto({ key: autoKey, entries }); setPreviewFailed(false); }
            } catch {
                if (!stale) setPreviewFailed(true);
            }
        }, 300);
        return () => { stale = true; window.clearTimeout(timer); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [autoKey]);

    const waiting = autoKey !== '' && auto.key !== autoKey;
    const entries = mode === 'manual' ? manual : mode === 'auto' && !waiting ? auto.entries : {};
    const plan = planSettlement(orders, currency, amount, entries);
    const payable = orders.filter((o) => o.currency_code === currency);
    const otherCurrency = orders.length - payable.length;
    // The confirmation belongs to ONE advance amount: changing any figure asks again.
    const confirmKey = `${currency}|${plan.advance ?? ''}`;
    const confirmed = !plan.createsAdvance || accepted === confirmKey;
    const money = (value: string) => formatMoney(value, currency);
    const amountError = errors.amount ?? (amount.trim() !== '' && plan.amount === null ? t('ux07.pay.amountInvalid') : undefined);
    const ready = Boolean(chosen) && plan.problem === null && !waiting && !(mode === 'auto' && previewFailed) && confirmed;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (!ready) return;
        setBusy(true);
        router.post(
            `${base}/reglement`,
            { client_operation_id: operationId, financial_account_id: account, method, amount: plan.amount, payment_date: date, reference, notes, allocations: plan.allocations },
            { preserveScroll: true, onSuccess: () => { setOperationId(newOperationId()); setAmount(''); setManual({}); setAccepted(''); onDone?.(); }, onFinish: () => setBusy(false) },
        );
    };

    return (
        <form onSubmit={submit} className={embedded ? 'p-4' : 'surface-card mb-6 p-4'} aria-label={t('fc2.settle.title')}>
            {!embedded && <h3 className="mb-3 text-base font-semibold text-ink">{t('fc2.settle.title')}</h3>}
            <div className={embedded ? 'grid gap-3 sm:grid-cols-2' : 'grid gap-3 md:grid-cols-4'}>
                <TextField label={`${t('common.amount')} (${currency})`} inputMode="decimal" dir="ltr" value={amount} onChange={(e) => setAmount(e.target.value)} error={amountError} required />
                <TextField type="date" label={t('common.date')} value={date} onChange={(e) => setDate(e.target.value)} error={errors.payment_date} required />
                <SelectField label={t('fc2.settle.method')} value={method} onChange={(e) => changeMethod(e.target.value)}>
                    {METHODS.map((m) => <option key={m} value={m}>{label(paymentMethodLabel, m)}</option>)}
                </SelectField>
                <SelectField label={t('fc2.settle.account')} value={account} onChange={(e) => setAccount(e.target.value)} error={errors.financial_account_id ?? (compatible.length === 0 ? t('p3.settle.noCompatibleAccount') : undefined)}>
                    {compatible.length === 0 && <option value="">—</option>}
                    {compatible.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.currency_code})</option>)}
                </SelectField>
            </div>

            <fieldset className="mt-4">
                <legend className="mb-2 text-[13px] font-medium text-ink">{t('ux07.pay.allocation')}</legend>
                <div className="flex flex-wrap gap-2">
                    {(['auto', 'manual', 'none'] as const).map((value) => (
                        <label key={value} className={`cursor-pointer rounded-full border px-3 py-1.5 text-[13px] focus-within:ring-2 focus-within:ring-ink ${mode === value ? 'border-ink bg-ink text-surface' : 'border-line text-ink-muted'}`}>
                            <input type="radio" name="allocation-mode" className="sr-only" checked={mode === value} onChange={() => { if (value === 'manual' && mode === 'auto') setManual(entries); setMode(value); }} />
                            {t(`ux07.pay.mode.${value}`)}
                        </label>
                    ))}
                </div>
            </fieldset>

            {errors.allocations && <div className="mt-3"><Alert tone="danger">{errors.allocations}</Alert></div>}
            {errors.client_operation_id && <div className="mt-3"><Alert tone="danger">{errors.client_operation_id}</Alert></div>}
            {mode === 'auto' && previewFailed && <div className="mt-3"><Alert tone="danger">{t('ux07.pay.previewFailed')}</Alert></div>}

            {mode !== 'none' && (
                payable.length === 0 ? <p className="mt-3 text-[13px] text-ink-muted">{t('fc2.settle.noOrders')}</p> : (
                    <ul className="mt-3 divide-y divide-line rounded-field border border-line">
                        {payable.map((o) => (
                            <li key={o.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-3 py-2">
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-ink"><bdi dir="ltr">{o.order_number}</bdi></p>
                                    <p className={`text-[12px] ${o.is_overdue ? 'text-danger' : 'text-ink-muted'}`}>{o.due_date ? formatBusinessDate(o.due_date) : t('fc2.band.undated')} · {t('fc2.settle.remaining')} <span dir="ltr">{money(o.remaining)}</span></p>
                                </div>
                                <div className="text-end">
                                    <input aria-label={`${t('fc2.settle.allocate')} ${o.order_number}`} aria-invalid={Boolean(plan.rows[o.id])} className="control-input h-9 w-32 px-2 text-end" inputMode="decimal" dir="ltr"
                                        readOnly={mode === 'auto'} value={(mode === 'manual' ? manual[o.id] : entries[o.id]) ?? ''} onChange={(e) => setManual({ ...manual, [o.id]: e.target.value })} />
                                    {plan.rows[o.id] && <p role="alert" className="mt-1 text-[12px] text-danger">{t(plan.rows[o.id] === 'exceeds' ? 'ux07.pay.rowExceeds' : 'ux07.pay.amountInvalid')}</p>}
                                </div>
                            </li>
                        ))}
                    </ul>
                )
            )}
            {otherCurrency > 0 && <p className="mt-2 text-[12px] text-ink-muted">{t('ux07.pay.otherCurrency').replace('{count}', String(otherCurrency))}</p>}

            <div className="mt-4 rounded-field border border-line p-3" aria-live="polite">
                <dl className="grid gap-3 text-sm sm:grid-cols-3">
                    <div><dt className="text-[12px] text-ink-muted">{t('ux07.pay.before')}</dt><dd className="font-semibold text-ink" dir="ltr">{money(plan.before)}</dd></div>
                    <div><dt className="text-[12px] text-ink-muted">{t('ux07.pay.after')}</dt><dd className="font-semibold text-ink" dir="ltr">{plan.after === null || waiting ? '—' : money(plan.after)}</dd></div>
                    <div><dt className="text-[12px] text-ink-muted">{t('fc2.settle.advanceLeft')}</dt><dd className="font-semibold text-ink" dir="ltr">{plan.createsAdvance && !waiting ? money(plan.advance!) : '—'}</dd></div>
                </dl>
                {plan.after !== null && !waiting && Number(plan.before) > 0 && (
                    <div className="mt-2"><ProgressBar value={plan.allocated} max={plan.before} label={t('ux07.pay.settles')} tone="positive" /></div>
                )}
                <p className="mt-2 text-[12px] text-ink-muted">{t('ux07.pay.scope')}</p>
                {plan.problem === 'overAllocated' && <p role="alert" className="mt-2 text-[13px] font-medium text-danger">{t('ux07.pay.overAllocated').replace('{amount}', money(plan.advance!.replace('-', '')))}</p>}
            </div>

            {plan.createsAdvance && !waiting && (
                <label className="mt-3 flex items-start gap-2 text-[13px] text-ink">
                    <input type="checkbox" className="mt-0.5" checked={accepted === confirmKey} onChange={(e) => setAccepted(e.target.checked ? confirmKey : '')} />
                    <span>{t('ux07.pay.confirmAdvance').replace('{amount}', money(plan.advance!))}</span>
                </label>
            )}

            <details className="mt-3">
                <summary className="cursor-pointer text-[13px] text-ink-muted">{t('ux07.pay.more')}</summary>
                <div className="mt-2 grid gap-3 sm:grid-cols-2">
                    <TextField label={t('fc2.settle.reference')} value={reference} onChange={(e) => setReference(e.target.value)} />
                    <TextAreaField label={t('fc2.settle.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} rows={1} />
                </div>
            </details>

            <div className="mt-4 flex flex-wrap justify-end gap-2">
                {onCancel && <Button type="button" variant="ghost" size="sm" onClick={onCancel}>{t('common.cancel')}</Button>}
                <Button type="submit" loading={busy} disabled={!ready}>{t('fc2.settle.submit')}</Button>
            </div>
        </form>
    );
}

/** Allocate what is left of one advance to open orders (the server enforces every limit). */
export type OpeningTarget = { id: number; reference: string; currency_code: string; outstanding: string };

export function AdvanceAllocator({ customerId, paymentId, left, orders, currency, openings = [] }: { customerId: number; paymentId: number; left: string; orders: OpenOrder[]; currency: string; openings?: OpeningTarget[] }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [alloc, setAlloc] = useState<Record<number, string>>({});
    const [effective, setEffective] = useState('');
    const [openingAmounts, setOpeningAmounts] = useState<Record<number, string>>({});
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const rows = Object.entries(alloc).filter(([, v]) => v && Number(v) > 0).map(([id, v]) => ({ sales_order_id: Number(id), amount: v }));
        const openingRows = Object.entries(openingAmounts).filter(([, v]) => v && Number(v) > 0);
        const done = { preserveScroll: true, onSuccess: () => { setOpen(false); setAlloc({}); setOpeningAmounts({}); } };
        // Opening-balance applications are separate requests (one per opening line); order allocations go in one.
        openingRows.forEach(([id, amount], index) => router.post(`/finance/clients/comptes/${customerId}/avances/${paymentId}/solde-ouverture/${id}`, { amount, effective_date: effective || undefined }, index === openingRows.length - 1 && rows.length === 0 ? done : { preserveScroll: true }));
        if (rows.length > 0) router.post(`/finance/clients/comptes/${customerId}/avances/${paymentId}/affecter`, { allocations: rows, effective_date: effective || undefined }, done);
    };
    if (!open) return <Button size="sm" variant="outline" onClick={() => setOpen(true)}>{t('fc2.advance.allocate')} ({formatMoney(left, currency)})</Button>;
    return (
        <form onSubmit={submit} className="mt-2 space-y-2 rounded-card border border-line p-3">
            {(errors.allocations || errors.effective_date || errors.amount || errors.opening_balance) && <Alert tone="danger">{errors.allocations ?? errors.effective_date ?? errors.amount ?? errors.opening_balance}</Alert>}
            <label className="flex items-center justify-between gap-3 text-sm">
                <span>{t('fc6.alloc.effectiveDate')}<span className="block text-[12px] text-ink-muted">{t('fc6.alloc.effectiveHelp')}</span></span>
                <input type="date" className="control-input h-9 px-2" value={effective} onChange={(e) => setEffective(e.target.value)} />
            </label>
            {openings.map((o) => (
                <label key={`o${o.id}`} className="flex items-center justify-between gap-3 text-sm">
                    <span>{t('fc6.alloc.opening')} {o.reference} <span className="text-ink-muted">({formatMoney(o.outstanding, o.currency_code)})</span></span>
                    <input className="control-input h-9 w-32 px-2 text-end" inputMode="decimal" dir="ltr" value={openingAmounts[o.id] ?? ''} onChange={(e) => setOpeningAmounts({ ...openingAmounts, [o.id]: e.target.value })} />
                </label>
            ))}
            {orders.map((o) => (
                <label key={o.id} className="flex items-center justify-between gap-3 text-sm">
                    <span>{o.order_number} <span className="text-ink-muted">({formatMoney(o.remaining, currency)})</span></span>
                    <input className="control-input h-9 w-32 px-2 text-end" inputMode="decimal" dir="ltr" value={alloc[o.id] ?? ''} onChange={(e) => setAlloc({ ...alloc, [o.id]: e.target.value })} />
                </label>
            ))}
            <div className="flex gap-2"><Button type="submit" size="sm">{t('fc2.advance.confirm')}</Button><Button type="button" size="sm" variant="secondary" onClick={() => setOpen(false)}>{t('common.cancel')}</Button></div>
        </form>
    );
}

export type CommercialConditions = {
    requirement: string; requirement_source: string; deposit_percent: string | null; deposit_source: string | null; timing: string; timing_source: string;
    partial_delivery_notes?: boolean; partial_delivery_source?: string; partial_invoices?: boolean; consolidated_invoices?: boolean; invoicing_modes_source?: string;
};

/** Tri-state override: '' inherits the organization rule, '1' allows, '0' refuses. */
const triState = (value: unknown): string => (value === null || value === undefined || value === '' ? '' : value === true || value === 1 || value === '1' ? '1' : '0');

export function TermsForm({ customerId, terms, invoicingPolicy, conditions }: { customerId: number; terms: Record<string, string | number | boolean | null> | null; invoicingPolicy?: { effective: string; default: string }; conditions?: CommercialConditions }) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [v, setV] = useState({
        credit_enabled: Boolean(terms?.credit_enabled), credit_limit: String(terms?.credit_limit ?? ''), payment_term_days: String(terms?.payment_term_days ?? ''),
        min_deposit_percent: String(terms?.min_deposit_percent ?? ''), overdue_tolerance_days: String(terms?.overdue_tolerance_days ?? '0'),
        policy: String(terms?.policy ?? 'warn'), invoicing_policy: String(terms?.invoicing_policy ?? ''), invoice_timing: String(terms?.invoice_timing ?? ''), financial_status: String(terms?.financial_status ?? 'normal'),
        partial_delivery_notes: triState(terms?.partial_delivery_notes), partial_invoicing: triState(terms?.partial_invoicing),
    });
    const submit = (event: FormEvent) => { event.preventDefault(); router.post(`/finance/clients/comptes/${customerId}/conditions`, v, { preserveScroll: true }); };
    return (
        <form onSubmit={submit} className="surface-card p-4" aria-label={t('fc2.terms.title')}>
            <h3 className="mb-3 text-base font-semibold text-ink">{t('fc2.terms.title')}</h3>
            <div className="grid gap-3 md:grid-cols-3">
                <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={v.credit_enabled} onChange={(e) => setV({ ...v, credit_enabled: e.target.checked })} />{t('fc2.terms.creditEnabled')}</label>
                <TextField label={t('fc2.terms.limit')} inputMode="decimal" value={v.credit_limit} onChange={(e) => setV({ ...v, credit_limit: e.target.value })} error={errors.credit_limit} />
                <TextField label={t('fc2.terms.termDays')} inputMode="numeric" value={v.payment_term_days} onChange={(e) => setV({ ...v, payment_term_days: e.target.value })} error={errors.payment_term_days} />
                <TextField label={t('fc2.terms.deposit')} inputMode="decimal" value={v.min_deposit_percent} onChange={(e) => setV({ ...v, min_deposit_percent: e.target.value })} error={errors.min_deposit_percent} />
                <TextField label={t('fc2.terms.tolerance')} inputMode="numeric" value={v.overdue_tolerance_days} onChange={(e) => setV({ ...v, overdue_tolerance_days: e.target.value })} hint={t('cp.customer.toleranceInfo')} />
                <SelectField label={t('fc2.terms.policy')} value={v.policy} onChange={(e) => setV({ ...v, policy: e.target.value })}>
                    <option value="warn">{t('fc2.terms.policy.warn')}</option><option value="block">{t('fc2.terms.policy.block')}</option>
                </SelectField>
                <SelectField label={t('fc2.terms.invoicing')} value={v.invoicing_policy} onChange={(e) => setV({ ...v, invoicing_policy: e.target.value })} error={errors.invoicing_policy}>
                    <option value="">{t('fc2.terms.invoicing.default')}{invoicingPolicy ? ` — ${t(`fc2.terms.invoicing.${invoicingPolicy.default}` as TranslationKey)}` : ''}</option>
                    <option value="after_full_payment">{t('fc2.terms.invoicing.after_full_payment')}</option><option value="before_payment_allowed">{t('fc2.terms.invoicing.before_payment_allowed')}</option>
                    <option value="after_deposit">{t('fc2.terms.invoicing.after_deposit')}</option>
                </SelectField>
                <SelectField label={t('cp.timing')} value={v.invoice_timing} onChange={(e) => setV({ ...v, invoice_timing: e.target.value })} error={errors.invoice_timing}>
                    <option value="">{t('cp.inherit')}</option>
                    <option value="on_confirmation">{t('cp.timing.on_confirmation')}</option><option value="after_delivery">{t('cp.timing.after_delivery')}</option><option value="after_complete_delivery">{t('cp.timing.after_complete_delivery')}</option>
                </SelectField>
                <SelectField label={t('cp.customer.partialDelivery')} value={v.partial_delivery_notes} onChange={(e) => setV({ ...v, partial_delivery_notes: e.target.value })} error={errors.partial_delivery_notes}>
                    <option value="">{t('cp.inheritOrganization')}</option><option value="1">{t('cp.allowed')}</option><option value="0">{t('cp.refused')}</option>
                </SelectField>
                <SelectField label={t('cp.customer.partialInvoicing')} value={v.partial_invoicing} onChange={(e) => setV({ ...v, partial_invoicing: e.target.value })} error={errors.partial_invoicing}>
                    <option value="">{t('cp.inheritOrganization')}</option><option value="1">{t('cp.allowed')}</option><option value="0">{t('cp.refused')}</option>
                </SelectField>
                <SelectField label={t('fc2.col.financialStatus')} value={v.financial_status} onChange={(e) => setV({ ...v, financial_status: e.target.value })}>
                    <option value="normal">{t('fc2.status.normal')}</option><option value="watch">{t('fc2.status.watch')}</option><option value="blocked">{t('fc2.status.blocked')}</option>
                </SelectField>
            </div>
            <p className="mt-2 text-[13px] text-ink-muted">{t('fc2.terms.help')}</p>
            <p className="mt-1 text-[13px] text-ink-muted">{t('fc2.terms.invoicing.help')}</p>
            <p className="mt-1 text-[13px] text-ink-muted">{t('cp.customer.depositInfo')}</p>
            {conditions && (
                <dl className="mt-3 grid gap-1 rounded-field border border-line p-3 text-[13px] md:grid-cols-2" aria-label={t('cp.customer.effective')}>
                    <dt className="text-ink-muted">{t('cp.req.short')}</dt>
                    <dd>{t(`fc2.terms.invoicing.${conditions.requirement}` as TranslationKey)}{conditions.deposit_percent ? ` (${conditions.deposit_percent} %)` : ''} · {t(`cp.source.${conditions.requirement_source}` as TranslationKey)}</dd>
                    <dt className="text-ink-muted">{t('cp.timing')}</dt>
                    <dd>{t(`cp.timing.${conditions.timing}` as TranslationKey)} · {t(`cp.source.${conditions.timing_source}` as TranslationKey)}</dd>
                    {conditions.partial_delivery_source && (
                        <>
                            <dt className="text-ink-muted">{t('cp.customer.partialDelivery')}</dt>
                            <dd>{t(conditions.partial_delivery_notes ? 'cp.allowed' : 'cp.refused')} · {t(`cp.source.${conditions.partial_delivery_source}` as TranslationKey)}</dd>
                        </>
                    )}
                    {conditions.invoicing_modes_source && (
                        <>
                            <dt className="text-ink-muted">{t('cp.customer.partialInvoicing')}</dt>
                            <dd>{t(conditions.partial_invoices ? 'cp.allowed' : 'cp.refused')}{conditions.partial_invoices ? ` (${t(conditions.consolidated_invoices ? 'cp.modes.withConsolidated' : 'cp.modes.partialOnly')})` : ''} · {t(`cp.source.${conditions.invoicing_modes_source}` as TranslationKey)}</dd>
                        </>
                    )}
                </dl>
            )}
            <div className="mt-3"><Button type="submit">{t('common.save')}</Button></div>
        </form>
    );
}

export function OpeningBalanceForm({ customerId, currency }: { customerId: number; currency: string }) {
    const { t } = useI18n();
    const today = useBusinessToday();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [v, setV] = useState({ effective_date: today, amount: '', currency_code: currency, reference: '', reason: '' });
    const submit = (event: FormEvent) => { event.preventDefault(); router.post(`/finance/clients/comptes/${customerId}/solde-ouverture`, v, { preserveScroll: true, onSuccess: () => setV({ ...v, amount: '', reference: '', reason: '' }) }); };
    return (
        <form onSubmit={submit} className="surface-card p-4" aria-label={t('fc2.opening.title')}>
            <h3 className="mb-1 text-base font-semibold text-ink">{t('fc2.opening.title')}</h3>
            <p className="mb-3 text-[13px] text-ink-muted">{t('fc2.opening.help')}</p>
            <div className="grid gap-3 md:grid-cols-4">
                <TextField type="date" label={t('fc2.opening.date')} value={v.effective_date} onChange={(e) => setV({ ...v, effective_date: e.target.value })} error={errors.effective_date} required />
                <TextField label={t('fc2.opening.amount')} inputMode="decimal" value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value })} error={errors.amount} required />
                <TextField label={t('fc2.opening.currency')} value={v.currency_code} maxLength={3} onChange={(e) => setV({ ...v, currency_code: e.target.value.toUpperCase() })} error={errors.currency_code} required />
                <TextField label={t('fc2.settle.reference')} value={v.reference} onChange={(e) => setV({ ...v, reference: e.target.value })} error={errors.reference} required />
                <TextAreaField label={t('fc2.opening.reason')} value={v.reason} onChange={(e) => setV({ ...v, reason: e.target.value })} error={errors.reason} rows={2} className="md:col-span-4" required />
            </div>
            <div className="mt-3"><Button type="submit">{t('fc2.opening.submit')}</Button></div>
        </form>
    );
}
