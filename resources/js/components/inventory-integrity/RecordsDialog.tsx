import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Spinner } from '@/components/ui/Spinner';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatDateTime, formatQuantity, formatSignedQuantity } from '@/utils/format';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import { useCallback, useEffect, useState, type ReactNode } from 'react';
import type { Records } from './types';

export type RecordsTarget = { warehouse_id: number | null; product_variant_id: number; sku: string | null; warehouse: string | null };

/** Business records around one product in one warehouse. Read only. */
export default function RecordsDialog({ target, onClose }: { target: RecordsTarget | null; onClose: () => void }) {
    const { t } = useI18n();
    const [records, setRecords] = useState<Records | null>(null);
    const [failed, setFailed] = useState(false);

    const load = useCallback(() => {
        if (!target) return;
        setRecords(null);
        setFailed(false);
        axios
            .get('/settings/maintenance/inventory-integrity/records', {
                params: { warehouse_id: target.warehouse_id, product_variant_id: target.product_variant_id },
            })
            .then((response) => setRecords(response.data.data as Records))
            .catch(() => setFailed(true));
    }, [target]);
    useEffect(load, [load]);
    // Stored codes shown in the interface language; an unknown code stays readable as is.
    const label = (prefix: string, code: string) => t(`${prefix}.${code}` as TranslationKey) ?? code;
    const state = (code: string) => label('integrity.state', code);

    return (
        <Dialog
            open={target !== null}
            onClose={onClose}
            size="xl"
            title={t('integrity.records.title')}
            description={target ? `${target.sku ?? '—'} · ${target.warehouse ?? '—'}` : undefined}
        >
            <div className="space-y-6 px-4 py-4 sm:px-6">
                {failed ? (
                    <Alert tone="danger" actions={<Button variant="secondary" size="sm" onClick={load}>{t('ui.retry')}</Button>}>{t('ui.loadError')}</Alert>
                ) : !records ? (
                    <div className="flex justify-center py-8" role="status" aria-label={t('common.loading')}><Spinner /></div>
                ) : (
                    <>
                        {records.data_resets.some((reset) => reset.defective_version) && <Alert tone="warning">{t('integrity.records.defectiveReset')}</Alert>}
                        <Section
                            title={t('integrity.records.reservations')}
                            headers={['#', t('integrity.quantity'), t('integrity.status'), t('integrity.records.reference'), t('integrity.date')]}
                            rows={records.reservations.map((r) => [r.id, formatQuantity(r.quantity), state(r.status), `${r.reference_type || t('integrity.records.manual')} ${r.reference_id ?? ''}`, formatDateTime(r.created_at)])}
                        />
                        <Section
                            title={t('integrity.records.vanished')}
                            headers={['#', t('integrity.quantity'), t('integrity.records.lastEvent'), t('integrity.date')]}
                            rows={records.vanished_reservations.map((r) => [r.id, formatQuantity(r.quantity), state(r.last_event), formatDateTime(r.created_at)])}
                        />
                        <Section
                            title={t('integrity.records.orders')}
                            headers={[t('integrity.records.number'), t('integrity.status'), t('integrity.quantity'), t('integrity.records.hold')]}
                            rows={records.orders.map((o) => [
                                <Link key={o.id} href={`/sales/orders/${o.id}`} className="font-semibold underline">{o.order_number}</Link>,
                                `${state(o.status)} · ${state(o.fulfillment_status)}`,
                                formatQuantity(o.quantity),
                                o.reservation_id ? `#${o.reservation_id} · ${state(o.reservation_status ?? '')}` : '—',
                            ])}
                        />
                        <Section
                            title={t('integrity.records.procurements')}
                            headers={[t('integrity.records.number'), t('integrity.status'), t('integrity.quantity')]}
                            rows={records.procurements.map((p) => [p.procurement_number, label('procurement.status', p.status), formatQuantity(p.quantity)])}
                        />
                        <Section
                            title={t('integrity.records.transfers')}
                            headers={[t('integrity.records.number'), t('integrity.status'), t('integrity.quantity')]}
                            rows={records.transfers.map((r) => [
                                <Link key={r.id} href={`/inventory/transfer-requests/${r.id}`} className="font-semibold underline">{r.request_number}</Link>,
                                label('transferRequests.status', r.status),
                                formatQuantity(r.quantity),
                            ])}
                        />
                        <Section
                            title={t('integrity.records.movements')}
                            headers={[t('integrity.records.type'), t('integrity.quantity'), t('integrity.records.onHandAfter'), t('integrity.records.reference'), t('integrity.date')]}
                            rows={records.movements.map((m) => [label('inventory.movementType', m.movement_type), formatSignedQuantity(m.quantity), formatQuantity(m.quantity_after), m.reference ?? '—', formatDateTime(m.created_at)])}
                        />
                        <Section
                            title={t('integrity.records.resets')}
                            headers={[t('integrity.date'), t('integrity.records.scope'), t('integrity.records.deletedHolds')]}
                            rows={records.data_resets.map((r) => [formatDateTime(r.created_at), r.scope ?? '—', r.reservations_deleted ?? '—'])}
                        />
                    </>
                )}
            </div>
        </Dialog>
    );
}

function Section({ title, headers, rows }: { title: string; headers: string[]; rows: ReactNode[][] }) {
    const { t } = useI18n();
    return (
        <section>
            <h3 className="mb-2 text-sm font-semibold text-ink">{title}</h3>
            {rows.length === 0 ? (
                <p className="text-sm text-ink-muted">{t('integrity.records.none')}</p>
            ) : (
                <div tabIndex={0} role="region" aria-label={title} className="overflow-x-auto rounded-field border border-line">
                    <table className="erp-table w-full text-sm">
                        <thead>
                            <tr>{headers.map((header) => <th key={header} scope="col" className="px-3 py-2">{header}</th>)}</tr>
                        </thead>
                        <tbody>
                            {rows.map((row, index) => (
                                <tr key={index}>{row.map((cell, column) => <td key={column} className="px-3 py-2">{cell}</td>)}</tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
