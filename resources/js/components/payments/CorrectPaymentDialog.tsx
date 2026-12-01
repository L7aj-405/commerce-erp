import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useI18n } from '@/i18n';
import { formatDate, formatMoney } from '@/utils/format';
import { newOperationId } from '@/utils/uuid';
import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { correctionProblem, type CorrectionDraft, type PaymentCorrectionData } from './correction';
import { accountsFor, PAYMENT_METHODS, withMethod } from './paymentChoice';

export type CorrectablePayment = {
    payment_number: string;
    method: string;
    amount: string;
    currency_code: string;
    payment_date: string;
    reference: string | null;
    financial_account_id: number;
    financial_account: { name: string; code: string };
};

/**
 * Correction of a keying error: choose the right method, account and reference, review the
 * consequences, confirm. Amount, currency and date are shown and cannot be changed. Mount it only
 * while open: each mounting is one operation (its id makes a retry harmless).
 */
export default function CorrectPaymentDialog({ payment, data, onClose }: { payment: CorrectablePayment; data: PaymentCorrectionData; onClose: () => void }) {
    const { t } = useI18n();
    const [operationId] = useState(newOperationId);
    const [draft, setDraft] = useState<CorrectionDraft>({
        method: payment.method,
        financial_account_id: String(payment.financial_account_id),
        reference: payment.reference ?? '',
        reason: '',
    });
    const [reviewing, setReviewing] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [submitting, setSubmitting] = useState(false);
    const inFlight = useRef(false);

    const methodLabel = (method: string) => t(`payments.method.${method}` as Parameters<typeof t>[0]);
    const amount = formatMoney(payment.amount, payment.currency_code);
    const target = data.accounts.find((account) => String(account.id) === draft.financial_account_id);
    const from = `${payment.financial_account.code} · ${payment.financial_account.name}`;
    const to = target ? `${target.code} · ${target.name}` : '';
    const accountChanges = draft.financial_account_id !== String(payment.financial_account_id);

    function review() {
        const problem = correctionProblem(draft, payment, data.accounts);
        if (problem) {
            setErrors([t(`payfix.${problem}`)]);
            return;
        }
        setErrors([]);
        setReviewing(true);
    }

    function confirm() {
        if (inFlight.current) return;
        inFlight.current = true;
        setSubmitting(true);
        router.post(
            data.submit_url,
            {
                operation_id: operationId,
                method: draft.method,
                financial_account_id: draft.financial_account_id,
                reference: draft.reference.trim() || null,
                reason: draft.reason.trim(),
            },
            {
                preserveScroll: true,
                onError: (failures) => {
                    const messages = Object.values(failures).filter(Boolean) as string[];
                    setErrors(messages.length > 0 ? [...new Set(messages)] : [t('payfix.failed')]);
                    setSubmitting(false);
                    inFlight.current = false;
                },
                // Success redirects to the replacement payment, which unmounts this dialog.
                onSuccess: onClose,
            },
        );
    }

    const facts: Array<[string, string]> = [
        [t('payments.businessDate'), formatDate(payment.payment_date)],
        [t('common.amount'), amount],
        [t('payfix.method'), methodLabel(payment.method)],
        [t('payfix.account'), from],
        [t('payfix.reference'), payment.reference ?? '—'],
    ];

    return (
        <Dialog
            open
            onClose={() => !submitting && onClose()}
            dismissible={!submitting}
            size="md"
            title={`${t('payfix.title')} ${payment.payment_number}`}
            description={t('payfix.explain')}
            footer={
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:justify-end">
                    <Button variant="secondary" disabled={submitting} onClick={onClose}>
                        {t('pos.cancel')}
                    </Button>
                    {reviewing ? (
                        <>
                            <Button
                                variant="outline"
                                disabled={submitting}
                                onClick={() => {
                                    setReviewing(false);
                                    setErrors([]);
                                }}
                            >
                                {t('payfix.back')}
                            </Button>
                            <Button loading={submitting} loadingText={t('pos.saving')} onClick={confirm}>
                                {t('payfix.confirm')}
                            </Button>
                        </>
                    ) : (
                        <Button onClick={review}>{t('payfix.preview')}</Button>
                    )}
                </div>
            }
        >
            <div className="space-y-4 px-4 py-4 text-sm sm:px-6">
                <section className="rounded-field border border-line bg-raised p-3">
                    <h3 className="text-[13px] font-semibold text-ink-muted">{t('payfix.current')}</h3>
                    <dl className="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-2">
                        {facts.map(([term, value]) => (
                            <div key={term} className="flex flex-wrap justify-between gap-x-3">
                                <dt className="text-ink-muted">{term}</dt>
                                <dd className="text-ink">
                                    <bdi>{value}</bdi>
                                </dd>
                            </div>
                        ))}
                    </dl>
                </section>

                {reviewing ? (
                    <section>
                        <dl className="grid gap-2 sm:grid-cols-3">
                            <div>
                                <dt className="text-ink-muted">{t('payfix.method')}</dt>
                                <dd className="font-semibold text-ink">{methodLabel(draft.method)}</dd>
                            </div>
                            <div>
                                <dt className="text-ink-muted">{t('payfix.account')}</dt>
                                <dd className="font-semibold text-ink">
                                    <bdi>{to}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-ink-muted">{t('payfix.reference')}</dt>
                                <dd className="font-semibold text-ink">
                                    <bdi>{draft.reference.trim() || '—'}</bdi>
                                </dd>
                            </div>
                        </dl>
                        <p className="mt-2 text-ink-muted">
                            {t('payfix.reason')} : {draft.reason.trim()}
                        </p>
                        <h3 className="mt-3 font-semibold text-ink">{t('payfix.consequences')}</h3>
                        <ul className="mt-1 list-disc space-y-1 ps-5 text-ink">
                            <li>{t('payfix.effectReverse').replace('{number}', payment.payment_number)}</li>
                            <li>{t('payfix.effectReplace').replace('{amount}', amount).replace('{date}', formatDate(payment.payment_date))}</li>
                            <li>
                                {(accountChanges ? t('payfix.effectAccounts') : t('payfix.effectSameAccount'))
                                    .replace('{from}', from)
                                    .replace('{to}', to)
                                    .replaceAll('{amount}', amount)}
                            </li>
                            <li>{t('payfix.effectUnchanged')}</li>
                            {data.invoices.map((invoice) => (
                                <li key={invoice.id} className={invoice.status === 'issued' && draft.method !== payment.method ? 'font-medium text-warning' : undefined}>
                                    {invoice.status === 'draft'
                                        ? t('payfix.effectDraft').replace('{version}', String(invoice.version))
                                        : t('payfix.effectIssued').replace('{number}', invoice.invoice_number ?? '')}
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : (
                    <fieldset className="space-y-3">
                        <legend className="mb-1 font-semibold text-ink">{t('payfix.corrected')}</legend>
                        <label className="block">
                            <span className="mb-1 block text-ink-muted">{t('payfix.method')}</span>
                            <select
                                data-autofocus
                                value={draft.method}
                                onChange={(event) => setDraft((current) => withMethod(current, event.target.value, data.accounts))}
                                className="control-select w-full"
                            >
                                <option value="">{t('payfix.method')}</option>
                                {PAYMENT_METHODS.map((method) => (
                                    <option key={method} value={method}>
                                        {methodLabel(method)}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="block">
                            <span className="mb-1 block text-ink-muted">{t('payfix.account')}</span>
                            <select
                                value={draft.financial_account_id}
                                onChange={(event) => setDraft((current) => ({ ...current, financial_account_id: event.target.value }))}
                                className="control-select w-full"
                            >
                                <option value="">{t('payfix.chooseAccount')}</option>
                                {accountsFor(draft.method, data.accounts).map((account) => (
                                    <option key={account.id} value={account.id}>
                                        {account.code} · {account.name}
                                    </option>
                                ))}
                            </select>
                            {draft.method && accountsFor(draft.method, data.accounts).length === 0 && <span className="mt-1 block text-warning">{t('payfix.noAccount')}</span>}
                        </label>
                        <label className="block">
                            <span className="mb-1 block text-ink-muted">{t('payfix.reference')}</span>
                            <input
                                value={draft.reference}
                                maxLength={255}
                                onChange={(event) => setDraft((current) => ({ ...current, reference: event.target.value }))}
                                className="control-input w-full"
                            />
                        </label>
                        <label className="block">
                            <span className="mb-1 block text-ink-muted">{t('payfix.reason')} *</span>
                            <textarea
                                value={draft.reason}
                                rows={2}
                                maxLength={2000}
                                placeholder={t('payfix.reasonPlaceholder')}
                                onChange={(event) => setDraft((current) => ({ ...current, reason: event.target.value }))}
                                className="control-base w-full px-3 py-2"
                            />
                        </label>
                    </fieldset>
                )}

                <div aria-live="assertive">
                    {errors.length > 0 && (
                        <Alert tone="danger" className="px-3 py-2">
                            <ul className="space-y-1">
                                {errors.map((message) => (
                                    <li key={message}>{message}</li>
                                ))}
                            </ul>
                        </Alert>
                    )}
                </div>
            </div>
        </Dialog>
    );
}
