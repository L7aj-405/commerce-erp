import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import StockChange from './StockChange';
import { blockerText, typeKey, type CorrectionResult } from './types';

const variants = { applied: 'success', resolved: 'neutral', refused: 'warning', failed: 'danger' } as const;

/** One line per selected record: a refusal is never hidden behind another record's success. */
export default function CorrectionResults({ results }: { results: CorrectionResult[] }) {
    const { t } = useI18n();
    const count = (status: CorrectionResult['status']) => results.filter((result) => result.status === status).length;
    const allDone = results.every((result) => result.status === 'applied' || result.status === 'resolved');
    return (
        <div className="space-y-3">
            <Alert tone={allDone ? 'success' : 'warning'} title={t(allDone ? 'integrity.allDone' : 'integrity.partlyDone')}>
                {(['applied', 'refused', 'resolved', 'failed'] as const).map((status) => `${t(`integrity.status.${status}`)} : ${count(status)}`).join(' · ')}
            </Alert>
            <ul className="space-y-3">
                {results.map((result) => (
                    <li key={result.key} className="rounded-card border border-line bg-raised p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="min-w-0 text-sm font-semibold text-ink">
                                <bdi>{result.sku ?? result.key}</bdi>{result.warehouse ? ` · ${result.warehouse}` : ''}
                            </p>
                            <Badge variant={variants[result.status]}>{t(`integrity.status.${result.status}`)}</Badge>
                        </div>
                        {result.type && <p className="mt-1 text-[13px] text-ink-muted">{t(typeKey(result.type))}</p>}
                        <p className="mt-1 text-sm text-ink">
                            {/* `refused` carries a server-worded reason; other codes are translated here. */}
                            {result.code === 'refused' ? result.message : t(`integrity.result.${result.code}` as TranslationKey)}
                        </p>
                        {result.blockers.length > 0 && (
                            <ul className="mt-1 list-disc ps-5 text-sm text-danger">
                                {result.blockers.map((blocker) => <li key={blocker.code}>{blockerText(t, blocker)}</li>)}
                            </ul>
                        )}
                        {result.before && <div className="mt-2"><StockChange before={result.before} after={result.after} /></div>}
                        {result.audit_id && <p className="mt-2 text-[12.5px] text-ink-muted">{t('integrity.auditEntry')} <bdi>#{result.audit_id}</bdi></p>}
                    </li>
                ))}
            </ul>
        </div>
    );
}
