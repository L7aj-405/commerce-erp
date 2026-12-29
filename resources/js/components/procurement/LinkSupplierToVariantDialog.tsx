import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

const plain = (value: string | null | undefined) => (value === null || value === undefined ? '' : String(value).replace(/(\.\d*?)0+$/u, '$1').replace(/\.$/u, ''));

/**
 * PUR-UAT-FIX-01: records the order's supplier as a known supplier of the line's variant through the supplier catalogue's
 * single writer (POST /procurement/supplier-catalog: duplicates refused, preferred supplier untouched). A relation that
 * exists but is inactive is only reactivated: its stored terms are kept, nothing is overwritten.
 */
export default function LinkSupplierToVariantDialog({
    supplier,
    variantId,
    article,
    reactivate,
    supplierSku,
    unitPrice,
    currency,
    onClose,
}: {
    supplier: { id: number; name: string };
    variantId: number;
    article: string;
    reactivate: boolean;
    supplierSku: string | null;
    unitPrice: string | null;
    currency: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const form = useForm({ supplier_sku: supplierSku ?? '', purchase_price: plain(unitPrice), currency_code: currency });
    const errors = form.errors as Record<string, string | undefined>;
    const otherErrors = Object.entries(errors)
        .filter(([key, message]) => message && !['supplier_sku', 'purchase_price', 'currency_code'].includes(key))
        .map(([, message]) => message);
    const formId = `link-supplier-${variantId}`;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) =>
            reactivate
                ? { supplier_id: supplier.id, product_variant_id: variantId, status: 'active' }
                : {
                      supplier_id: supplier.id,
                      product_variant_id: variantId,
                      status: 'active',
                      is_preferred: false,
                      supplier_sku: data.supplier_sku.trim() === '' ? null : data.supplier_sku.trim(),
                      purchase_price: data.purchase_price.trim() === '' ? null : data.purchase_price.trim(),
                      currency_code: data.currency_code.trim() === '' ? null : data.currency_code.trim().toUpperCase(),
                  },
        );
        form.post('/procurement/supplier-catalog', { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={reactivate ? t('po.supplierLink.reactivate') : t('po.supplierLink.action')}
            description={`${supplier.name} — ${article}`}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} loading={form.processing}>
                        {t('common.save')}
                    </Button>
                </div>
            }
        >
            <form id={formId} onSubmit={submit} className="grid gap-4 px-4 py-4 sm:grid-cols-2 sm:px-6">
                {otherErrors.length > 0 && (
                    <div className="sm:col-span-2">
                        <Alert tone="danger">{otherErrors.join(' ')}</Alert>
                    </div>
                )}
                <p className="text-sm text-ink-muted sm:col-span-2">{reactivate ? t('po.supplierLink.reactivateHint') : t('po.supplierLink.hint')}</p>
                {!reactivate && (
                    <>
                        <TextField label={t('po.form.supplierSku')} maxLength={255} value={form.data.supplier_sku} onChange={(e) => form.setData('supplier_sku', e.target.value)} error={errors.supplier_sku} />
                        <TextField
                            label={t('po.supplierLink.price')}
                            inputMode="decimal"
                            value={form.data.purchase_price}
                            onChange={(e) => form.setData('purchase_price', e.target.value)}
                            error={errors.purchase_price}
                        />
                        <TextField
                            label={t('po.supplierLink.currency')}
                            maxLength={3}
                            value={form.data.currency_code}
                            onChange={(e) => form.setData('currency_code', e.target.value)}
                            error={errors.currency_code}
                        />
                    </>
                )}
            </form>
        </Dialog>
    );
}
