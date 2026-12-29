import WhatsAppLinkButton from '@/components/procurement/WhatsAppLinkButton';
import SendDocumentEmailModal from '@/components/documents/SendDocumentEmailModal';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField } from '@/components/ui/form';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import { formatDateTime } from '@/utils/format';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';

export type PurchaseOrderRevision = { number: number; issued_at: string | null; issued_by: string | null; reason: string | null; content_sha256: string };

type Props = {
    order: { id: number; number: string; supplierEmail: string | null };
    currentRevision: number;
    revisions: PurchaseOrderRevision[];
    hasUnissuedChanges: boolean;
    can: { issue_revision: boolean; send_email: boolean };
};

const pdfLink = 'font-semibold text-ink underline hover:text-accent';

/** Documents of one purchase order (live only): current PDF, issued revisions and sending to the supplier. */
export default function PurchaseOrderDocuments({ order, currentRevision, revisions, hasUnissuedChanges, can }: Props) {
    const { t } = useI18n();
    const [dialog, setDialog] = useState<'issue' | 'email' | null>(null);
    const base = `/procurement/purchase-orders/${order.id}`;
    const blockedId = 'po-docs-blocked';
    const blocked = can.send_email && hasUnissuedChanges;

    return (
        <section aria-labelledby="po-docs" className="surface-card mb-6 p-5">
            <div className="flex flex-wrap items-center gap-2">
                <h2 id="po-docs" className="text-sm font-semibold text-ink">
                    {t('po.docs.title')}
                </h2>
                <Badge variant={currentRevision > 0 ? 'info' : 'neutral'}>
                    {currentRevision > 0 ? t('po.docs.revision').replace('{number}', String(currentRevision)) : t('po.docs.notIssued')}
                </Badge>
            </div>

            {hasUnissuedChanges && (
                <Alert tone="warning" className="mt-3" title={t('po.docs.unissuedTitle')}>
                    {t('po.docs.unissuedHint')}
                </Alert>
            )}

            <div className="mt-3 flex flex-wrap items-center gap-2">
                <a href={`${base}/pdf`} target="_blank" rel="noopener noreferrer" className={pdfLink} aria-label={t('po.docs.currentPdf')}>
                    {t('po.docs.pdf')}
                </a>
                {can.issue_revision && (
                    <Button type="button" size="sm" onClick={() => setDialog('issue')}>
                        {t('po.docs.issue')}
                    </Button>
                )}
                {can.send_email && (
                    <>
                        <Button type="button" size="sm" variant="secondary" disabled={blocked} aria-describedby={blocked ? blockedId : undefined} onClick={() => setDialog('email')}>
                            {t('po.docs.email')}
                        </Button>
                        <WhatsAppLinkButton url={`${base}/whatsapp-link`} label={t('po.docs.whatsapp')} disabled={blocked} describedBy={blocked ? blockedId : undefined} />
                    </>
                )}
            </div>
            {blocked && (
                <p id={blockedId} className="mt-2 text-xs text-ink-muted">
                    {t('po.docs.sendBlocked')}
                </p>
            )}

            <h3 className="mt-5 mb-2 text-xs font-semibold text-ink-muted">{t('po.docs.revisions')}</h3>
            {revisions.length === 0 ? (
                <p className="text-sm text-ink-muted">{t('po.docs.noRevision')}</p>
            ) : (
                <div tabIndex={0} role="region" aria-label={t('po.docs.revisions')} className="overflow-x-auto">
                    <table className="erp-table min-w-[640px] text-sm">
                        <thead>
                            <tr>
                                <th className="num px-3 py-2">{t('po.docs.number')}</th>
                                <th className="px-3 py-2">{t('po.docs.issuedAt')}</th>
                                <th className="px-3 py-2">{t('po.docs.issuedBy')}</th>
                                <th className="px-3 py-2">{t('po.docs.reason')}</th>
                                <th className="px-3 py-2">{t('po.docs.hash')}</th>
                                <th className="px-3 py-2">{t('po.docs.pdf')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {revisions.map((revision) => (
                                <tr key={revision.number}>
                                    <td className="num px-3 py-2">{revision.number}</td>
                                    <td className="px-3 py-2 whitespace-nowrap">{revision.issued_at ? formatDateTime(revision.issued_at) : '—'}</td>
                                    <td className="px-3 py-2">{revision.issued_by ?? '—'}</td>
                                    <td className="px-3 py-2 whitespace-pre-line text-ink-muted">{revision.reason ?? '—'}</td>
                                    <td className="px-3 py-2">
                                        <bdi dir="ltr" className="font-mono text-xs text-ink-muted">
                                            {revision.content_sha256}
                                        </bdi>
                                    </td>
                                    <td className="px-3 py-2">
                                        <a
                                            href={`${base}/revisions/${revision.number}/pdf`}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className={pdfLink}
                                            aria-label={t('po.docs.revisionPdf').replace('{number}', String(revision.number))}
                                        >
                                            {t('po.docs.pdf')}
                                        </a>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {dialog === 'issue' && can.issue_revision && <IssueDialog url={`${base}/revisions`} onClose={() => setDialog(null)} />}
            {dialog === 'email' && can.send_email && (
                <SendDocumentEmailModal
                    open
                    onClose={() => setDialog(null)}
                    postUrl={`${base}/email`}
                    title={t('po.docs.emailTitle')}
                    defaultTo={order.supplierEmail ?? ''}
                    defaultSubject={t('po.docs.emailSubject').replace('{number}', order.number)}
                    defaultMessage={t('po.docs.emailMessage').replace('{number}', order.number)}
                    attachmentName={`${order.number}.pdf`}
                    canSend={can.send_email}
                    mailConfigured
                    canConfigureMail={false}
                />
            )}
        </section>
    );
}

function IssueDialog({ url, onClose }: { url: string; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ reason: '' });
    const errors = form.errors as Record<string, string>;
    const general = Object.entries(errors)
        .filter(([key]) => key !== 'reason')
        .map(([, message]) => message);
    const formId = 'po-issue-revision';

    return (
        <Dialog
            open
            size="sm"
            onClose={onClose}
            title={t('po.docs.issue')}
            description={t('po.docs.issueHint')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} loading={form.processing}>
                        {t('po.docs.issue')}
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
                <TextAreaField label={t('po.docs.reasonOptional')} maxLength={1000} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} error={errors.reason} />
                {general.length > 0 && (
                    <p role="alert" className="mt-2 text-sm text-danger">
                        {general.join(' ')}
                    </p>
                )}
            </form>
        </Dialog>
    );
}
