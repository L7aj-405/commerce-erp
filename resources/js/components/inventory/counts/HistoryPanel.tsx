import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatDateTime } from '@/utils/format';

export type HistoryEvent = { event: string; at: string; by: string | null };

export default function HistoryPanel({ events, cancelReason, sha }: { events: HistoryEvent[]; cancelReason: string | null; sha: string | null }) {
    const { t } = useI18n();

    return (
        <section className="surface-card space-y-3 p-5" aria-label={t('counts.tab.history')}>
            <ol className="space-y-3 border-s border-line ps-4">
                {events.map((item) => (
                    <li key={item.event}>
                        <p className="text-sm font-semibold text-ink">{t(`counts.event.${item.event}` as TranslationKey)}</p>
                        <p className="text-xs text-ink-muted">
                            {formatDateTime(item.at)}
                            {item.by ? ` · ${item.by}` : ''}
                        </p>
                    </li>
                ))}
            </ol>
            {cancelReason && (
                <p className="text-sm text-ink">
                    {t('counts.reason')} : {cancelReason}
                </p>
            )}
            {sha && (
                <p className="text-xs break-all text-ink-muted">
                    SHA-256 : <bdi dir="ltr">{sha}</bdi>
                </p>
            )}
        </section>
    );
}
