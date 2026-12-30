import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { SelectField, TextField } from '@/components/ui/form';
import { useI18n } from '@/i18n';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

/** The variant as the product page receives it (purchase_price only when the user may see costs). */
export type EditableVariant = {
    id: number;
    label: string | null;
    sku: string | null;
    reference: string | null;
    barcode: string | null;
    image_url: string | null;
    public_price_ttc: string | null;
    regular_sale_price: string | null;
    promotional_sale_price: string | null;
    unit_price_ht: string | null;
    tax_rate_id: number | null;
    purchase_price?: string | null;
    status: string;
};
export type TaxRateOption = { id: number; name: string; rate: string };

const plain = (value: string | null | undefined) => (value === null || value === undefined ? '' : String(value).replace(/(\.\d*?)0+$/u, '$1').replace(/\.$/u, ''));

/**
 * PUR-UAT-FIX-01: edits one existing variant through the catalogue's own endpoint (PATCH /catalog/variants/{id}), with its
 * validation, permissions and audit. Fields the dialog does not show (image, promotional price, purchase price without
 * the cost right) are sent back unchanged, so saving never clears them.
 */
export default function VariantEditDialog({
    variant,
    productName,
    taxRates,
    canManageCost,
    onClose,
    onSaved,
}: {
    variant: EditableVariant;
    productName: string;
    taxRates: TaxRateOption[];
    canManageCost: boolean;
    onClose: () => void;
    onSaved?: () => void;
}) {
    const { t } = useI18n();
    const initialPublic = plain(variant.public_price_ttc ?? variant.regular_sale_price);
    const form = useForm({
        label: variant.label ?? '',
        sku: variant.sku ?? '',
        reference: variant.reference ?? '',
        barcode: variant.barcode ?? '',
        public_price_ttc: initialPublic,
        unit_price_ht: plain(variant.unit_price_ht),
        tax_rate_id: variant.tax_rate_id === null ? '' : String(variant.tax_rate_id),
        purchase_price: plain(variant.purchase_price),
        status: variant.status === 'active' ? 'active' : 'inactive',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const shown = ['label', 'sku', 'reference', 'barcode', 'public_price_ttc', 'unit_price_ht', 'tax_rate_id', 'purchase_price', 'status'];
    const otherErrors = Object.entries(errors).filter(([key, message]) => message && !shown.includes(key)).map(([, message]) => message);
    const formId = `variant-edit-${variant.id}`;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => {
            const publicChanged = data.public_price_ttc.trim() !== initialPublic;
            return {
                label: data.label.trim() === '' ? null : data.label,
                sku: data.sku,
                reference: data.reference.trim() === '' ? null : data.reference,
                barcode: data.barcode.trim() === '' ? null : data.barcode,
                image_url: variant.image_url,
                public_price_ttc: data.public_price_ttc.trim() === '' ? null : data.public_price_ttc.trim(),
                // The regular price follows a changed public price; otherwise both stay as they were.
                regular_sale_price: publicChanged ? (data.public_price_ttc.trim() === '' ? null : data.public_price_ttc.trim()) : plain(variant.regular_sale_price) || null,
                promotional_sale_price: plain(variant.promotional_sale_price) || null,
                unit_price_ht: data.unit_price_ht.trim() === '' ? null : data.unit_price_ht.trim(),
                tax_rate_id: data.tax_rate_id === '' ? null : Number(data.tax_rate_id),
                status: data.status,
                ...(canManageCost ? { purchase_price: data.purchase_price.trim() === '' ? null : data.purchase_price.trim() } : {}),
            };
        });
        form.patch(`/catalog/variants/${variant.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                onSaved?.();
                onClose();
            },
        });
    };

    return (
        <Dialog
            open
            onClose={onClose}
            size="lg"
            title={t('variants.edit.title')}
            description={`${productName}${variant.label ? ` — ${variant.label}` : ''}`}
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
                <SelectField
                    label={t('common.status')}
                    value={form.data.status}
                    onChange={(event) => form.setData('status', event.target.value)}
                    error={errors.status}
                    hint={t('variants.edit.statusHint')}
                    className="sm:col-span-2"
                >
                    <option value="active">{t('status.active')}</option>
                    <option value="inactive">{t('status.inactive')}</option>
                </SelectField>
                <TextField label={t('products.variant')} maxLength={255} value={form.data.label} onChange={(e) => form.setData('label', e.target.value)} error={errors.label} />
                <TextField label="SKU" required maxLength={255} value={form.data.sku} onChange={(e) => form.setData('sku', e.target.value)} error={errors.sku} />
                <TextField label={t('common.reference')} maxLength={255} value={form.data.reference} onChange={(e) => form.setData('reference', e.target.value)} error={errors.reference} />
                <TextField label={t('products.form.barcode')} maxLength={255} value={form.data.barcode} onChange={(e) => form.setData('barcode', e.target.value)} error={errors.barcode} />
                <TextField
                    label={t('products.show.publicPrice')}
                    required
                    inputMode="decimal"
                    value={form.data.public_price_ttc}
                    onChange={(e) => form.setData('public_price_ttc', e.target.value)}
                    error={errors.public_price_ttc ?? errors.regular_sale_price ?? errors.promotional_sale_price}
                />
                <TextField
                    label={t('products.show.netPrice')}
                    inputMode="decimal"
                    value={form.data.unit_price_ht}
                    onChange={(e) => form.setData('unit_price_ht', e.target.value)}
                    error={errors.unit_price_ht}
                    hint={t('variants.edit.netPriceHint')}
                />
                <SelectField label="TVA" value={form.data.tax_rate_id} onChange={(e) => form.setData('tax_rate_id', e.target.value)} error={errors.tax_rate_id}>
                    <option value="">{t('variants.edit.defaultTax')}</option>
                    {taxRates.map((rate) => (
                        <option key={rate.id} value={String(rate.id)}>
                            {rate.name} ({Number(rate.rate)}%)
                        </option>
                    ))}
                </SelectField>
                {canManageCost && (
                    <TextField
                        label={t('variants.edit.purchasePrice')}
                        inputMode="decimal"
                        value={form.data.purchase_price}
                        onChange={(e) => form.setData('purchase_price', e.target.value)}
                        error={errors.purchase_price}
                        hint={t('variants.edit.purchasePriceHint')}
                    />
                )}
            </form>
        </Dialog>
    );
}
