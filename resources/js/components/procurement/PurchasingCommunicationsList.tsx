import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatDateTime } from '@/utils/format';
import { useId } from 'react';

export type PurchasingCommunication = {
    id: number;
    channel: string;
    status: string;
    revision_number: number | null;
    recipients: { to?: string[]; cc?: string[]; bcc?: string[] } | null;
    subject: string | null;
    failure_message: string | null;
    sent_by: string | null;
    occurred_at: string | null;
    supplier: string | null;
};

const channelIcons: Record<string, string> = {
    email: 'M3 6h18v12H3V6Zm0 0 9 7 9-7',
    whatsapp_link: 'M4 20l1.4-4A8 8 0 1 1 8 18.6L4 20Z',
    download: 'M12 4v11m0 0-4-4m4 4 4-4M5 20h14',
};

export function CommunicationChannel({ channel }: { channel: string }) {
    const { t } = useI18n();

    return (
        <span className="inline-flex items-center gap-1.5 font-medium text-ink">
            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="shrink-0 text-ink-muted">
                <path d={channelIcons[channel] ?? channelIcons.email} />
            </svg>
            {channel in channelIcons ? t(`pcomm.channel.${channel}` as TranslationKey) : channel}
        </span>
    );
}

export function CommunicationStatus({ status }: { status: string }) {
    const { t } = useI18n();
    const known = ['sent', 'failed', 'simulated', 'generated'].includes(status);
    const variant = status === 'sent' ? 'success' : status === 'failed' ? 'danger' : status === 'simulated' ? 'warning' : 'info';

    return <Badge variant={variant}>{known ? t(`pcomm.status.${status}` as TranslationKey) : status}</Badge>;
}

export const communicationRecipients = (recipients: PurchasingCommunication['recipients']) =>
    [...(recipients?.to ?? []), ...(recipients?.cc ?? []), ...(recipients?.bcc ?? [])].join(', ');

/** What was sent or generated for one purchasing document, newest first (server order). */
export default function PurchasingCommunicationsList({ communications }: { communications: PurchasingCommunication[] }) {
    const { t } = useI18n();
    const headingId = useId();

    return (
        <section aria-labelledby={headingId} className="surface-card mb-6 p-5">
            <h2 id={headingId} className="mb-3 text-sm font-semibold text-ink">
                {t('pcomm.title')}
            </h2>
            {communications.length === 0 ? (
                <p className="text-sm text-ink-muted">{t('pcomm.empty')}</p>
            ) : (
                <ul className="divide-y divide-line text-sm">
                    {communications.map((row) => (
                        <li key={row.id} className="py-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <CommunicationChannel channel={row.channel} />
                                <CommunicationStatus status={row.status} />
                                {row.revision_number !== null && (
                                    <span className="text-xs text-ink-muted">{t('pcomm.revision').replace('{number}', String(row.revision_number))}</span>
                                )}
                                {row.supplier && <span className="text-xs text-ink-muted">{row.supplier}</span>}
                            </div>
                            {row.subject && <p className="text-ink">{row.subject}</p>}
                            {communicationRecipients(row.recipients) && (
                                <p className="text-xs break-all text-ink-muted">
                                    <bdi dir="ltr">{communicationRecipients(row.recipients)}</bdi>
                                </p>
                            )}
                            {row.failure_message && <p className="text-xs text-danger">{row.failure_message}</p>}
                            <p className="text-xs text-ink-faint">
                                {row.occurred_at ? formatDateTime(row.occurred_at) : '—'}
                                {row.sent_by ? ` · ${row.sent_by}` : ''}
                            </p>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
