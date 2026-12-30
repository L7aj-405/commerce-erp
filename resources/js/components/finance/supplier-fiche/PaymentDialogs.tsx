import { useFreshAuth } from '@/components/auth/FreshAuthProvider';
import { formatScaled, interpolate, parseScaled } from '@/components/finance/supplier-invoices/math';
import { ErrorsAlert } from '@/components/procurement/SupplierDocumentDialogs';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { DateField, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { formatDate, formatMoney } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { newOperationId } from '@/utils/uuid';
import { useState, type ReactNode } from 'react';
import type { Advance, AdvanceAllocation, DirectMethod, Payable, Payables } from './types';

type Amounts = Record<number, string>;

const scaled = (value: string) => parseScaled(normalizePriceInput(value));

/** The amounts typed against open debts: the rows to post, their total, and whether each fits its debt. */
function allocationState(obligations: Payable[], amounts: Amounts) {
    const entered = obligations.filter((row) => (amounts[row.id] ?? '').trim() !== '');
    const isInvalid = (row: Payable) => {
        if ((amounts[row.id] ?? '').trim() === '') return false;
        const value = scaled(amounts[row.id]!);
        return value === null || value <= 0n || value > (parseScaled(row.open) ?? 0n);
    };
    const total = entered.reduce((sum, row) => sum + (scaled(amounts[row.id]!) ?? 0n), 0n);

    return {
        entered,
        isInvalid,
        total,
        valid: !entered.some(isInvalid),
        rows: () => entered.map((row) => ({ obligation_id: row.id, amount: normalizePriceInput(amounts[row.id]!) })),
    };
}

/** Posts through the fresh authentication flow, as every outgoing payment does. */
function useProtectedPost(onDone: () => void) {
    const { submit } = useFreshAuth();
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const post = (url: string, data: unknown) => {
        setErrors({});
        void submit({
            method: 'post',
            url,
            data,
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onSuccess: onDone,
            onError: setErrors,
            onFinish: () => setProcessing(false),
        });
    };

    return { post, processing, errors };
}

function FormDialog({
    title,
    description,
    confirmLabel,
    ready,
    processing,
    errors,
    danger = false,
    onSubmit,
    onClose,
    children,
}: {
    title: string;
    description?: string;
    confirmLabel: string;
    ready: boolean;
    processing: boolean;
    errors: Record<string, string>;
    danger?: boolean;
    onSubmit: () => void;
    onClose: () => void;
    children: ReactNode;
}) {
    const { t } = useI18n();

    return (
        <Dialog
            open
            danger={danger}
            size={danger ? 'md' : 'lg'}
            onClose={onClose}
            title={title}
            description={description}
            dismissible={!processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" variant={danger ? 'danger-solid' : 'primary'} onClick={onSubmit} disabled={!ready} loading={processing}>
                        {confirmLabel}
                    </Button>
                </div>
            }
        >
            <div className="space-y-4 px-4 py-4 sm:px-6">
                <ErrorsAlert errors={errors} className="" />
                {children}
            </div>
        </Dialog>
    );
}

function ObligationList({
    obligations,
    amounts,
    onChange,
    isInvalid,
    isLocked,
}: {
    obligations: Payable[];
    amounts: Amounts;
    onChange: (amounts: Amounts) => void;
    isInvalid: (row: Payable) => boolean;
    isLocked?: (row: Payable) => boolean;
}) {
    const { t } = useI18n();
    if (obligations.length === 0) return <p className="text-sm text-ink-muted">{t('supplierFiche.noPayables')}</p>;

    return (
        <ul className="divide-y divide-line">
            {obligations.map((row) => (
                <li key={row.id} className="flex flex-wrap items-end gap-3 py-3 text-sm">
                    <div className="min-w-0 flex-1">
                        <p className="font-medium text-ink">
                            <bdi>{row.number}</bdi> · <bdi>{row.label}</bdi>
                        </p>
                        <p className="text-xs text-ink-muted">
                            {row.due_date ? `${t('supplierFiche.dueDate')} ${formatDate(row.due_date)} · ` : ''}
                            {t('supplierFiche.open')} {formatMoney(row.open, row.currency_code)}
                            {row.store ? ` · ${row.store}` : ''}
                        </p>
                    </div>
                    <TextField
                        className="w-36"
                        label={t('supplierFiche.amount')}
                        inputMode="decimal"
                        disabled={isLocked?.(row)}
                        value={amounts[row.id] ?? ''}
                        onChange={(e) => onChange({ ...amounts, [row.id]: e.target.value })}
                        error={isInvalid(row) ? t('supplierFiche.invalidAmount') : undefined}
                    />
                    <Button type="button" size="sm" variant="secondary" disabled={isLocked?.(row)} onClick={() => onChange({ ...amounts, [row.id]: editablePrice(row.open) })}>
                        {t('supplierFiche.fill')}
                    </Button>
                </li>
            ))}
        </ul>
    );
}

/** Method, account (same currency, accepting the method), date, reference and notes of money that leaves. */
function useCashFields(payables: Payables, currency: string) {
    const [method, setMethod] = useState<DirectMethod>('bank_transfer');
    const [accountId, setAccountId] = useState('');
    const [date, setDate] = useState(payables.today);
    const [reference, setReference] = useState('');
    const [notes, setNotes] = useState('');
    const [key] = useState(() => newOperationId());
    const accounts = payables.accounts.filter((account) => account.currency_code === currency && (account.accepted_methods ?? []).includes(method));
    const selected = accounts.some((account) => String(account.id) === accountId) ? accountId : '';

    return {
        ready: selected !== '' && date !== '',
        data: () => ({
            financial_account_id: selected,
            payment_method: method,
            currency_code: currency,
            payment_date: date,
            reference,
            notes,
            idempotency_key: key,
        }),
        fields: <CashFields {...{ payables, method, setMethod, accounts, selected, setAccountId, date, setDate, reference, setReference, notes, setNotes }} />,
    };
}

function CashFields({
    payables,
    method,
    setMethod,
    accounts,
    selected,
    setAccountId,
    date,
    setDate,
    reference,
    setReference,
    notes,
    setNotes,
}: {
    payables: Payables;
    method: DirectMethod;
    setMethod: (method: DirectMethod) => void;
    accounts: Payables['accounts'];
    selected: string;
    setAccountId: (id: string) => void;
    date: string;
    setDate: (date: string) => void;
    reference: string;
    setReference: (value: string) => void;
    notes: string;
    setNotes: (value: string) => void;
}) {
    const { t } = useI18n();

    return (
        <>
            <div className="grid gap-4 sm:grid-cols-3">
                <SelectField label={t('supplierFiche.methodLabel')} value={method} onChange={(e) => setMethod(e.target.value as DirectMethod)}>
                    {payables.methods.map((value) => (
                        <option key={value} value={value}>
                            {t(`supplierFiche.method.${value}`)}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('supplierFiche.account')} required value={selected} onChange={(e) => setAccountId(e.target.value)}>
                    <option value="">{t('supplierFiche.choose')}</option>
                    {accounts.map((account) => (
                        <option key={account.id} value={account.id}>
                            {account.name} · {account.code}
                        </option>
                    ))}
                </SelectField>
                <DateField label={t('supplierFiche.paymentDate')} required max={payables.today} value={date} onChange={setDate} />
            </div>
            <TextField label={t('supplierFiche.reference')} maxLength={255} value={reference} onChange={(e) => setReference(e.target.value)} />
            <TextAreaField label={t('supplierFiche.notes')} maxLength={5000} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </>
    );
}

/** One payment settling several open debts of the supplier (same currency and store), through the existing endpoint. */
export function PayDialog({ supplierId, payables, onClose }: { supplierId: number; payables: Payables; onClose: () => void }) {
    const { t } = useI18n();
    const currencies = [...new Set(payables.obligations.map((row) => row.currency_code))];
    const [currency, setCurrency] = useState(currencies[0] ?? '');
    const [amounts, setAmounts] = useState<Amounts>({});
    const cash = useCashFields(payables, currency);
    const { post, processing, errors } = useProtectedPost(onClose);
    const obligations = payables.obligations.filter((row) => row.currency_code === currency);
    const state = allocationState(obligations, amounts);
    const storeId = state.entered.find((row) => row.store_id !== null)?.store_id ?? null;
    const total = formatScaled(state.total);

    return (
        <FormDialog
            title={t('supplierFiche.payTitle')}
            description={interpolate(t('supplierFiche.payTotal'), { total: formatMoney(total, currency || undefined) })}
            confirmLabel={t('supplierFiche.pay')}
            ready={cash.ready && state.valid && state.total > 0n}
            processing={processing}
            errors={errors}
            onClose={onClose}
            onSubmit={() =>
                post('/finance/situation-fin-de-mois/outgoing-payments', {
                    ...cash.data(),
                    supplier_id: supplierId,
                    store_id: storeId,
                    beneficiary_name: null,
                    amount: total,
                    allocations: state.rows(),
                })
            }
        >
            {currencies.length > 1 && (
                <SelectField
                    className="w-32"
                    label={t('supplierFiche.currency')}
                    value={currency}
                    onChange={(e) => {
                        setCurrency(e.target.value);
                        setAmounts({});
                    }}
                >
                    {currencies.map((code) => (
                        <option key={code} value={code}>
                            {code}
                        </option>
                    ))}
                </SelectField>
            )}
            <ObligationList
                obligations={obligations}
                amounts={amounts}
                onChange={setAmounts}
                isInvalid={state.isInvalid}
                isLocked={(row) => storeId !== null && row.store_id !== null && row.store_id !== storeId}
            />
            {cash.fields}
        </FormDialog>
    );
}

export function AdvanceDialog({ supplierId, payables, onClose }: { supplierId: number; payables: Payables; onClose: () => void }) {
    const { t } = useI18n();
    const currencies = [...new Set(payables.accounts.map((account) => account.currency_code))];
    const [currency, setCurrency] = useState(currencies[0] ?? '');
    const [storeId, setStoreId] = useState(payables.stores.length === 1 ? String(payables.stores[0]!.id) : '');
    const [amount, setAmount] = useState('');
    const [amounts, setAmounts] = useState<Amounts>({});
    const cash = useCashFields(payables, currency);
    const { post, processing, errors } = useProtectedPost(onClose);
    const obligations = payables.obligations.filter((row) => row.currency_code === currency && (row.store_id === null || String(row.store_id) === storeId));
    const state = allocationState(obligations, amounts);
    const value = scaled(amount) ?? 0n;
    const exceeds = value > 0n && state.total > value;

    return (
        <FormDialog
            title={t('supplierFiche.advanceTitle')}
            description={t('supplierFiche.advanceHint')}
            confirmLabel={t('supplierFiche.recordAdvance')}
            ready={cash.ready && storeId !== '' && value > 0n && state.valid && !exceeds}
            processing={processing}
            errors={errors}
            onClose={onClose}
            onSubmit={() =>
                post('/finance/supplier-advances', {
                    ...cash.data(),
                    supplier_id: supplierId,
                    store_id: storeId,
                    amount: normalizePriceInput(amount),
                    allocations: state.rows(),
                })
            }
        >
            <div className="grid gap-4 sm:grid-cols-3">
                <SelectField
                    label={t('supplierFiche.store')}
                    required
                    value={storeId}
                    onChange={(e) => {
                        setStoreId(e.target.value);
                        setAmounts({});
                    }}
                >
                    <option value="">{t('supplierFiche.choose')}</option>
                    {payables.stores.map((store) => (
                        <option key={store.id} value={store.id}>
                            {store.name}
                        </option>
                    ))}
                </SelectField>
                <SelectField
                    label={t('supplierFiche.currency')}
                    value={currency}
                    onChange={(e) => {
                        setCurrency(e.target.value);
                        setAmounts({});
                    }}
                >
                    {currencies.map((code) => (
                        <option key={code} value={code}>
                            {code}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('supplierFiche.amount')} required inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
            </div>
            {cash.fields}
            <h3 className="text-sm font-semibold">{t('supplierFiche.immediateAllocations')}</h3>
            {exceeds && <Alert tone="danger">{t('supplierFiche.overAllocated')}</Alert>}
            <ObligationList obligations={obligations} amounts={amounts} onChange={setAmounts} isInvalid={state.isInvalid} />
        </FormDialog>
    );
}

export function AllocateAdvanceDialog({ advance, payables, onClose }: { advance: Advance; payables: Payables; onClose: () => void }) {
    const { t } = useI18n();
    const [effectiveDate, setEffectiveDate] = useState(payables.today);
    const [amounts, setAmounts] = useState<Amounts>({});
    const { post, processing, errors } = useProtectedPost(onClose);
    const obligations = payables.obligations.filter(
        (row) =>
            row.currency_code === advance.currency_code &&
            (advance.store_id === null || row.store_id === null || row.store_id === advance.store_id) &&
            !advance.allocations.some((allocation) => allocation.obligation_id === row.id),
    );
    const state = allocationState(obligations, amounts);
    const exceeds = state.total > (parseScaled(advance.available) ?? 0n);

    return (
        <FormDialog
            title={t('supplierFiche.allocateTitle')}
            description={interpolate(t('supplierFiche.allocateSummary'), {
                number: advance.number,
                available: formatMoney(advance.available, advance.currency_code),
            })}
            confirmLabel={t('supplierFiche.allocate')}
            ready={effectiveDate !== '' && state.entered.length > 0 && state.valid && !exceeds}
            processing={processing}
            errors={errors}
            onClose={onClose}
            onSubmit={() => post(`/finance/supplier-advances/${advance.id}/allocations`, { effective_date: effectiveDate, allocations: state.rows() })}
        >
            <DateField label={t('supplierFiche.effectiveDate')} required min={advance.date} max={payables.today} value={effectiveDate} onChange={setEffectiveDate} />
            {exceeds && <Alert tone="danger">{t('supplierFiche.overAllocated')}</Alert>}
            <ObligationList obligations={obligations} amounts={amounts} onChange={setAmounts} isInvalid={state.isInvalid} />
        </FormDialog>
    );
}

export function DeallocateDialog({ advance, allocation, onClose }: { advance: Advance; allocation: AdvanceAllocation; onClose: () => void }) {
    const { t } = useI18n();
    const [reason, setReason] = useState('');
    const { post, processing, errors } = useProtectedPost(onClose);

    return (
        <FormDialog
            danger
            title={t('supplierFiche.deallocateTitle')}
            description={`${advance.number} · ${allocation.obligation_number ?? ''} · ${formatMoney(allocation.amount, advance.currency_code)}`}
            confirmLabel={t('supplierFiche.deallocate')}
            ready={reason.trim().length >= 3}
            processing={processing}
            errors={errors}
            onClose={onClose}
            onSubmit={() => post(`/finance/supplier-advances/${advance.id}/allocations/${allocation.id}/deallocate`, { reason: reason.trim() })}
        >
            <TextAreaField label={t('supplierFiche.reason')} required maxLength={1000} autoFocus value={reason} onChange={(e) => setReason(e.target.value)} />
        </FormDialog>
    );
}
