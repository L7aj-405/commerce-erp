import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { useI18n } from '@/i18n';
import { formatQuantity } from '@/utils/format';
import { useState } from 'react';
import RecordsDialog, { type RecordsTarget } from './RecordsDialog';
import { typeKey, type Anomaly } from './types';

export type ProductIntegrity = {
    url: string;
    anomalies: Pick<Anomaly, 'key' | 'type' | 'sku' | 'warehouse' | 'warehouse_id' | 'product_variant_id' | 'quantity' | 'repair'>[];
};

/**
 * Product page entry to the Integrity Center. Only rendered for members who may
 * view diagnostics; it never edits a quantity itself.
 */
export default function ReservationDiagnostics({ integrity }: { integrity: ProductIntegrity }) {
    const { t } = useI18n();
    const [target, setTarget] = useState<RecordsTarget | null>(null);

    return (
        <>
            {integrity.anomalies.length === 0 ? (
                <div className="flex justify-end">
                    <ButtonLink href={integrity.url} variant="secondary" size="sm">{t('integrity.productDiagnose')}</ButtonLink>
                </div>
            ) : (
                <Alert
                    tone="warning"
                    title={t('integrity.productWarning')}
                    actions={<ButtonLink href={integrity.url} size="sm">{t('integrity.openCenter')}</ButtonLink>}
                >
                    <ul className="mt-1 space-y-1">
                        {integrity.anomalies.map((anomaly) => (
                            <li key={anomaly.key} className="flex flex-wrap items-center gap-x-2">
                                <span>
                                    <bdi>{anomaly.sku ?? '—'}</bdi> · {anomaly.warehouse ?? '—'} · {t(typeKey(anomaly.type))} · <bdi>{formatQuantity(anomaly.quantity)}</bdi>
                                </span>
                                {anomaly.warehouse_id !== null && <Button variant="ghost" size="sm" onClick={() => setTarget(anomaly)}>{t('integrity.inspect')}</Button>}
                            </li>
                        ))}
                    </ul>
                </Alert>
            )}
            <RecordsDialog target={target} onClose={() => setTarget(null)} />
        </>
    );
}
