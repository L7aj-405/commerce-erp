import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Spinner } from '@/components/ui/Spinner';
import { useI18n } from '@/i18n';
import axios from 'axios';
import { useCallback, useEffect, useState } from 'react';
import CorrectionPreview from './CorrectionPreview';
import CorrectionResults from './CorrectionResults';
import { applyPayload, canApply, type Anomaly, type CorrectionResult, type PreviewItem } from './types';

const BASE = '/settings/maintenance/inventory-integrity';

type Props = {
    /** Keys selected in the list; null keeps the dialog closed. */
    keys: string[] | null;
    canApplyCorrections: boolean;
    onClose: () => void;
    onApplied: () => void;
    onInspect: (anomaly: Anomaly) => void;
};

/** Preview -> reason and confirmation -> per-record report. Nothing is written before "Apply". */
export default function CorrectionDialog({ keys, canApplyCorrections, onClose, onApplied, onInspect }: Props) {
    const { t } = useI18n();
    const [items, setItems] = useState<PreviewItem[] | null>(null);
    const [results, setResults] = useState<CorrectionResult[] | null>(null);
    const [reason, setReason] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const preview = useCallback(() => {
        if (!keys) return;
        setItems(null);
        setResults(null);
        setError(null);
        setConfirmed(false);
        axios
            .post(`${BASE}/preview`, { keys })
            .then((response) => setItems(response.data.data as PreviewItem[]))
            .catch(() => setError(t('integrity.previewError')));
    }, [keys, t]);
    useEffect(() => {
        setReason('');
        preview();
        // A new selection restarts the workflow; a language change must not.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [keys]);

    const apply = async () => {
        if (!items || !canApply(items, reason, confirmed)) return;
        setProcessing(true);
        setError(null);
        try {
            const response = await axios.post(`${BASE}/apply`, { items: applyPayload(items), reason: reason.trim(), confirmed: true });
            setResults(response.data.data as CorrectionResult[]);
            onApplied();
        } catch (exception) {
            const errors = axios.isAxiosError(exception) ? (exception.response?.data as { errors?: Record<string, string[]> } | undefined)?.errors : undefined;
            // Without an answer the outcome is unknown: say so, never claim success or failure.
            setError(errors ? Object.values(errors).flat().join(' ') : t('integrity.applyError'));
        } finally {
            setProcessing(false);
        }
    };

    return (
        <Dialog
            open={keys !== null}
            onClose={onClose}
            dismissible={!processing}
            size="lg"
            title={results ? t('integrity.resultsTitle') : t('integrity.previewTitle')}
            description={results ? undefined : t('integrity.previewHelp')}
            footer={
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" onClick={onClose} disabled={processing}>{t(results ? 'common.close' : 'common.cancel')}</Button>
                    {!results && (
                        <Button variant="secondary" onClick={preview} disabled={processing}>{t('integrity.refreshPreview')}</Button>
                    )}
                    {!results && canApplyCorrections && (
                        <Button onClick={apply} loading={processing} disabled={!items || !canApply(items, reason, confirmed)}>{t('integrity.apply')}</Button>
                    )}
                </div>
            }
        >
            <div className="space-y-4 px-4 py-4 sm:px-6">
                {error && <Alert tone="danger">{error}</Alert>}
                {results ? (
                    <CorrectionResults results={results} />
                ) : !items ? (
                    !error && <div className="flex justify-center py-8" role="status" aria-label={t('common.loading')}><Spinner /></div>
                ) : (
                    <>
                        <CorrectionPreview items={items} onInspect={onInspect} />
                        {canApplyCorrections ? (
                            <>
                                <label className="block text-sm font-medium text-ink">
                                    {t('integrity.reason')}
                                    <textarea
                                        required
                                        rows={3}
                                        maxLength={1000}
                                        value={reason}
                                        onChange={(event) => setReason(event.target.value)}
                                        aria-describedby="integrity-reason-help"
                                        className="control-input mt-1 w-full py-2"
                                    />
                                    <span id="integrity-reason-help" className="mt-1 block text-[12.5px] font-normal text-ink-muted">{t('integrity.reasonHelp')}</span>
                                </label>
                                <label className="flex items-start gap-2 text-sm text-ink">
                                    <input type="checkbox" className="mt-1" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)} />
                                    {t('integrity.confirm')}
                                </label>
                            </>
                        ) : (
                            <Alert tone="neutral">{t('integrity.cannotApply')}</Alert>
                        )}
                    </>
                )}
            </div>
        </Dialog>
    );
}
