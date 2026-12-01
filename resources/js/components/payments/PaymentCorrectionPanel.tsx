import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import { formatDateTime } from '@/utils/format';
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import CorrectPaymentDialog, { type CorrectablePayment } from './CorrectPaymentDialog';
import { canCorrect, type PaymentCorrectionData } from './correction';

/** On the payment page: the correction action (or why it is unavailable), related invoices and history. */
export default function PaymentCorrectionPanel({ payment, data }: { payment: CorrectablePayment; data: PaymentCorrectionData }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const methodLabel = (method: string) => t(`payments.method.${method}` as Parameters<typeof t>[0]);

    if (!data.permitted && data.history.length === 0 && data.invoices.length === 0) return null;

    return (
        <section className="surface-card mb-6 space-y-4 p-5 text-sm">
            {canCorrect(data) && (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="max-w-xl text-ink-muted">{t('payfix.explain')}</p>
                    <Button variant="outline" onClick={() => setOpen(true)}>
                        {t('payfix.action')}
                    </Button>
                </div>
            )}
            {data.permitted && data.blockers.length > 0 && (
                <Alert tone="warning" className="px-3 py-2" title={t('payfix.unavailable')}>
                    <ul className="space-y-1">
                        {data.blockers.map((message) => (
                            <li key={message}>{message}</li>
                        ))}
                    </ul>
                </Alert>
            )}
            {data.invoices.length > 0 && (
                <div>
                    <h3 className="font-semibold text-ink">{t('payfix.documents')}</h3>
                    <ul className="mt-1 space-y-1">
                        {data.invoices.map((invoice) => (
                            <li key={invoice.id} className="flex flex-wrap items-baseline gap-x-3">
                                <Link href={`/invoices/${invoice.id}`} className="font-medium underline">
                                    <bdi>{invoice.invoice_number ?? t('invoices.draft')}</bdi> · V{invoice.version}
                                </Link>
                                <span className="text-ink-muted">{invoice.payment_method_summary ?? '—'}</span>
                                <span className={invoice.differs ? 'font-medium text-warning' : 'text-ink-muted'}>
                                    {invoice.differs ? t('payfix.invoiceDiffers') : t('payfix.invoiceMatches')}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {data.history.length > 0 && (
                <div>
                    <h3 className="font-semibold text-ink">{t('payfix.history')}</h3>
                    <ol className="mt-1 space-y-2">
                        {data.history.map((entry) => (
                            <li key={entry.id} className="rounded-field border border-line p-3">
                                <p className="font-medium text-ink">
                                    {t('payfix.replacedBy')
                                        .replace('{from}', entry.original.payment_number)
                                        .replace('{to}', entry.replacement.payment_number)}
                                </p>
                                <p className="text-ink-muted">
                                    {methodLabel(entry.original.method)} · <bdi>{entry.original.account}</bdi> → {methodLabel(entry.replacement.method)} · <bdi>{entry.replacement.account}</bdi>
                                </p>
                                <p className="text-ink-muted">
                                    {entry.reason} — {entry.corrected_by ?? t('payments.unknown')}
                                    {entry.corrected_at ? ` · ${formatDateTime(entry.corrected_at)}` : ''}
                                </p>
                                <p className="mt-1 flex gap-3">
                                    <Link href={`/payments/${entry.original.id}`} className="underline">
                                        <bdi>{entry.original.payment_number}</bdi>
                                    </Link>
                                    <Link href={`/payments/${entry.replacement.id}`} className="underline">
                                        <bdi>{entry.replacement.payment_number}</bdi>
                                    </Link>
                                </p>
                            </li>
                        ))}
                    </ol>
                </div>
            )}
            {open && <CorrectPaymentDialog payment={payment} data={data} onClose={() => setOpen(false)} />}
        </section>
    );
}
