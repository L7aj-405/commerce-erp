import { ButtonLink } from '@/components/ui/Button';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatDate, formatMoney } from '@/utils/format';
import { Link } from '@inertiajs/react';

export type PurchaseOrderRelated = {
    /** null: the user may not see supplier invoices. */
    supplier_invoices: Array<{
        id: number;
        internal_number: string | null;
        invoice_number: string | null;
        invoice_date: string | null;
        status: 'draft' | 'approved' | 'void';
        total_ttc: string | null;
        currency_code: string | null;
        url: string;
    }> | null;
    can_create_invoice: boolean;
    supplier_returns: Array<{ id: number; return_number: string; status: string; return_date: string | null; url: string }> | null;
};

const invoiceVariant = { draft: 'warning', approved: 'success', void: 'neutral' } as const;

/**
 * PUR-UAT-FIX-01: the registered supplier invoices and supplier returns of this order. Files uploaded in the attachments
 * panel are not invoices: only a document registered in Finance appears here.
 */
export default function PurchaseOrderRelatedDocuments({ orderId, related }: { orderId: number; related: PurchaseOrderRelated }) {
    const { t } = useI18n();
    if (related.supplier_invoices === null && related.supplier_returns === null) return null;

    return (
        <section className="surface-card mb-6">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-3">
                <h2 className="text-sm font-semibold text-ink">{t('po.related.title')}</h2>
                {related.can_create_invoice && (
                    <ButtonLink href={`/finance/factures-fournisseurs/nouvelle?purchase_order=${orderId}`} size="sm" variant="secondary">
                        {t('po.related.createInvoice')}
                    </ButtonLink>
                )}
            </div>
            <div className="space-y-4 px-5 py-4 text-sm">
                {related.supplier_invoices !== null && (
                    <div>
                        <h3 className="text-xs font-medium text-ink-muted">{t('po.related.invoices')}</h3>
                        {related.supplier_invoices.length === 0 ? (
                            <p className="mt-1 text-ink-muted">{t('po.related.noInvoice')}</p>
                        ) : (
                            <ul className="mt-1 divide-y divide-line">
                                {related.supplier_invoices.map((invoice) => (
                                    <li key={invoice.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                                        <Link href={invoice.url} className="font-medium text-ink underline underline-offset-2">
                                            <bdi>{invoice.internal_number ?? invoice.invoice_number ?? `#${invoice.id}`}</bdi>
                                        </Link>
                                        <Badge size="sm" variant={invoiceVariant[invoice.status] ?? 'neutral'}>
                                            {t(`po.related.invoiceStatus.${invoice.status}` as TranslationKey)}
                                        </Badge>
                                        <span className="text-xs text-ink-muted">
                                            {invoice.invoice_number ? <bdi>{invoice.invoice_number}</bdi> : null}
                                            {invoice.invoice_date ? ` · ${formatDate(invoice.invoice_date)}` : ''}
                                            {invoice.total_ttc ? ` · ${formatMoney(invoice.total_ttc, invoice.currency_code ?? undefined)}` : ''}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="mt-1 text-xs text-ink-faint">{t('po.related.attachmentsAreNotInvoices')}</p>
                    </div>
                )}
                {related.supplier_returns !== null && related.supplier_returns.length > 0 && (
                    <div>
                        <h3 className="text-xs font-medium text-ink-muted">{t('po.related.returns')}</h3>
                        <ul className="mt-1 divide-y divide-line">
                            {related.supplier_returns.map((ret) => (
                                <li key={ret.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                                    <Link href={ret.url} className="font-medium text-ink underline underline-offset-2">
                                        <bdi>{ret.return_number}</bdi>
                                    </Link>
                                    <Badge size="sm" variant="neutral">
                                        {t(`supplierReturns.status.${ret.status}` as TranslationKey)}
                                    </Badge>
                                    {ret.return_date ? <span className="text-xs text-ink-muted">{formatDate(ret.return_date)}</span> : null}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </section>
    );
}
