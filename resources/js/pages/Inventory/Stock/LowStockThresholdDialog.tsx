import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField, TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

/** Organization-wide "low stock" threshold: an empty value restores the default, and the reason is audited. */
export default function LowStockThresholdDialog({ current, onClose }: { current: string; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({ inventory_low_stock_threshold: current.replace(/\.?0+$/, ''), reason: '' });
    const canSubmit = form.data.reason.trim().length >= 5;

    function submit(event: FormEvent) {
        event.preventDefault();
        if (!canSubmit) return;
        form.transform((data) => ({ ...data, inventory_low_stock_threshold: data.inventory_low_stock_threshold.trim().replace(',', '.') }));
        form.post('/inventory/stock/low-stock-threshold', { preserveScroll: true, onSuccess: onClose });
    }

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t('inventory.stock.thresholdTitle')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose} disabled={form.processing}>{t('common.cancel')}</Button>
                    <Button type="submit" form="low-stock-threshold-form" disabled={!canSubmit} loading={form.processing}>{t('inventory.stock.saveThreshold')}</Button>
                </div>
            }
        >
            <form id="low-stock-threshold-form" onSubmit={submit} className="space-y-4 px-4 py-4 sm:px-6">
                <TextField
                    label={t('inventory.stock.threshold')}
                    hint={t('inventory.stock.thresholdHint')}
                    inputMode="decimal"
                    autoFocus
                    value={form.data.inventory_low_stock_threshold}
                    onChange={(event) => form.setData('inventory_low_stock_threshold', event.target.value)}
                    error={form.errors.inventory_low_stock_threshold}
                />
                <TextAreaField
                    label={t('inventory.stock.reason')}
                    required
                    minLength={5}
                    maxLength={500}
                    value={form.data.reason}
                    onChange={(event) => form.setData('reason', event.target.value)}
                    error={form.errors.reason}
                />
            </form>
        </Dialog>
    );
}
