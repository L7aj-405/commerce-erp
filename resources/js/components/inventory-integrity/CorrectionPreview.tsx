import { Button } from '@/components/ui/Button';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import StockChange from './StockChange';
import { blockerText, typeKey, type Anomaly, type PreviewItem } from './types';

/** The exact proposed correction of each selected record, or why there is none. */
export default function CorrectionPreview({ items, onInspect }: { items: PreviewItem[]; onInspect?: (anomaly: Anomaly) => void }) {
    const { t } = useI18n();
    return (
        <ul className="space-y-3">
            {items.map((item) => (
                <li key={item.key} className="rounded-card border border-line bg-raised p-3">
                    {item.type === null ? (
                        <p className="text-sm text-ink-muted">{t('integrity.result.resolved')}</p>
                    ) : (
                        <>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="min-w-0 text-sm font-semibold text-ink">
                                    <bdi>{item.sku ?? '—'}</bdi> · {item.warehouse ?? '—'}
                                </p>
                                <Badge variant={item.repair ? 'info' : 'warning'}>{t(item.repair ? `integrity.repair.${item.repair}` : 'integrity.manual')}</Badge>
                            </div>
                            <p className="mt-1 text-[13px] text-ink-muted">{t(typeKey(item.type))}</p>
                            {item.state && <div className="mt-2"><StockChange before={item.state} after={item.proposed} /></div>}
                            {item.blockers.length > 0 && (
                                <ul className="mt-2 list-disc ps-5 text-sm text-danger">
                                    {item.blockers.map((blocker) => <li key={blocker.code}>{blockerText(t, blocker)}</li>)}
                                </ul>
                            )}
                            {onInspect && item.warehouse_id !== null && (
                                <Button variant="ghost" size="sm" className="mt-1" onClick={() => onInspect(item)}>{t('integrity.inspect')}</Button>
                            )}
                        </>
                    )}
                </li>
            ))}
        </ul>
    );
}
